<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\TerritoryCountry;
use App\Models\TerritoryMunicipality;
use App\Models\User;
use App\Services\CustomerIdentity;
use App\Console\Commands\SyncItalianMunicipalities;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class CustomerProfileTest extends TestCase
{
    use RefreshDatabase;

    private function owner(string $email): User
    {
        $user = User::factory()->create(['email' => $email, 'password' => 'TestingPassword123!']);
        $shop = new Shop(['name' => $email]);
        $shop->status = 'active';
        $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $user->id, 'role_id' => Role::where('name', 'owner')->value('id')]);

        return $user;
    }

    private function login(User $user): void
    {
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function municipality(): TerritoryMunicipality
    {
        return TerritoryMunicipality::create([
            'istat_code' => '058091', 'name' => 'Roma', 'province_code' => 'RM',
            'region_name' => 'Lazio', 'cadastral_code' => 'H501', 'active' => true,
            'source_version' => 'test-fixture',
        ]);
    }

    private function customer(string $first = 'Ada', string $last = 'Lovelace'): int
    {
        return $this->postJson('/api/v1/customers', [
            'first_name' => $first, 'last_name' => $last, 'creation_key' => (string) Str::uuid(),
        ])->assertCreated()->json('data.id');
    }

    public function test_territory_identity_and_enhanced_customer_profile_are_validated_and_persisted(): void
    {
        $this->login($this->owner('profile@example.test'));
        $municipality = $this->municipality();
        $this->assertDatabaseHas('territory_countries', ['code' => 'IT']);
        $this->getJson('/api/v1/territories/countries?query=it&limit=12')
            ->assertOk()->assertJsonPath('data.0.code', 'IT');
        $this->getJson('/api/v1/territories/municipalities?country=IT&query=ro&limit=12')
            ->assertOk()->assertJsonPath('data.0.id', $municipality->id)
            ->assertJsonPath('data.0.province_code', 'RM');
        $this->getJson('/api/v1/territories/municipalities?country=FR&query=pa&limit=12')
            ->assertOk()->assertJsonCount(0, 'data');
        $fiscal = $this->postJson('/api/v1/customers/identity/fiscal-code', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'date_of_birth' => '1990-12-10',
            'sex' => 'female', 'birth_municipality_id' => $municipality->id,
        ])->assertOk()->json('data.fiscal_code');
        $this->assertTrue(app(CustomerIdentity::class)->isValid($fiscal));
        $this->postJson('/api/v1/customers/identity/fiscal-code', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'date_of_birth' => '1990-12-10',
            'sex' => 'female', 'birth_country_code' => 'IT',
        ])->assertUnprocessable()->assertSee('Select an Italian birth municipality');
        $this->postJson('/api/v1/customers/identity/health-card', ['barcode' => '123 '.$fiscal.' 999'])->assertOk()->assertJsonPath('data.fiscal_code', $fiscal);
        $this->postJson('/api/v1/customers/identity/health-card', ['barcode' => 'not-a-health-card'])->assertUnprocessable()->assertJsonValidationErrors('barcode');

        $id = $this->postJson('/api/v1/customers', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'creation_key' => (string) Str::uuid(),
            'fiscal_code' => strtolower($fiscal), 'birth_municipality_id' => $municipality->id,
            'residence_country_code' => 'IT', 'residence_municipality_id' => $municipality->id,
            'billing_name' => 'Ada Lovelace', 'billing_vat_number' => 'IT00123456789',
            'billing_pec' => 'ada@example.test', 'billing_recipient_code' => 'ABC1234',
        ])->assertCreated()->assertJsonPath('data.fiscal_code', $fiscal)->assertJsonPath('data.birth_municipality.name', 'Roma')->json('data.id');
        $this->getJson('/api/v1/customers/'.$id)->assertOk()->assertJsonPath('data.billing_recipient_code', 'ABC1234');
        $this->postJson('/api/v1/customers', ['first_name' => 'Invalid', 'last_name' => 'Code', 'fiscal_code' => 'RSSMRA85T10A562A', 'creation_key' => (string) Str::uuid()])->assertUnprocessable()->assertJsonValidationErrors('fiscal_code');
    }


    public function test_italian_municipalities_expose_only_exact_active_postal_codes(): void
    {
        $this->getJson('/api/v1/territories/municipalities?country=IT&query=058039')->assertUnauthorized();
        $this->login($this->owner('postal-catalogue@example.test'));

        foreach ([
            ['058039', 'Frascati', 'RM', true],
            ['017029', 'Brescia', 'BS', true],
            ['017119', 'Nuvolento', 'MI', true],
            ['058091', 'Old municipality', 'RM', false],
            ['999999', 'Unmapped municipality', 'RM', true],
        ] as [$istat, $name, $province, $active]) {
            TerritoryMunicipality::create([
                'istat_code' => $istat, 'name' => $name, 'province_code' => $province,
                'active' => $active, 'source_version' => 'test-fixture',
            ]);
        }

        $lookup = '/api/v1/territories/municipalities?country=IT&query=';
        $this->getJson($lookup.'058039')->assertOk()->assertJsonPath('data.0.postal_codes', ['00044']);
        $this->getJson($lookup.'017029')->assertOk()
            ->assertJsonCount(15, 'data.0.postal_codes')->assertJsonPath('data.0.postal_codes.1', '25122');
        $this->getJson($lookup.'017119')->assertOk()->assertJsonPath('data.0.postal_codes', []);
        $this->getJson($lookup.'058091&active=0')->assertOk()->assertJsonPath('data.0.postal_codes', []);
        $this->getJson($lookup.'999999')->assertOk()->assertJsonPath('data.0.postal_codes', []);
        $this->getJson('/api/v1/territories/municipalities?country=FR&query=058039')->assertOk()->assertJsonCount(0, 'data');

        $this->postJson('/api/v1/customers', [
            'first_name' => 'Postal', 'last_name' => 'Review', 'creation_key' => (string) Str::uuid(),
            'residence_country_code' => 'IT', 'residence_province_code' => 'RM', 'postal_code' => '00044',
            'billing_postal_code' => '00001',
        ])->assertCreated()->assertJsonPath('data.postal_code', '00044')->assertJsonPath('data.billing_postal_code', '00001');
    }

    public function test_a_verified_province_discrepancy_requires_exact_current_cadastral_identity(): void
    {
        $this->login($this->owner('province-crosswalk@example.test'));
        $municipality = TerritoryMunicipality::create([
            'istat_code' => '119001', 'name' => 'Buggerru', 'province_code' => 'CI',
            'cadastral_code' => 'B250', 'active' => true, 'source_version' => 'test-fixture',
        ]);
        $lookup = '/api/v1/territories/municipalities?country=IT&query=119001';
        $this->getJson($lookup)->assertOk()->assertJsonPath('data.0.postal_codes', ['09010']);
        $municipality->update(['cadastral_code' => 'M270']);
        $this->getJson($lookup)->assertOk()->assertJsonPath('data.0.postal_codes', []);
        $municipality->update(['cadastral_code' => null]);
        $this->getJson($lookup)->assertOk()->assertJsonPath('data.0.postal_codes', []);
    }

    public function test_country_dropdown_recovers_from_an_interrupted_country_seed(): void
    {
        $this->login($this->owner('country-catalogue@example.test'));
        TerritoryCountry::query()->delete();

        $this->getJson('/api/v1/territories/countries?query=italy')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'IT')
            ->assertJsonPath('data.0.name', 'Italy');

        $this->assertDatabaseCount('territory_countries', 249);
    }

    public function test_customer_tax_code_is_derived_on_create_and_rederived_when_identity_changes(): void
    {
        $this->login($this->owner('automatic-tax-code@example.test'));
        $municipality = $this->municipality();
        $identity = app(CustomerIdentity::class);
        $mario = [
            'first_name' => 'Mario', 'last_name' => 'Rossi', 'date_of_birth' => '1980-01-01',
            'sex' => 'male', 'birth_municipality_id' => $municipality->id,
        ];

        // This is the worked example supplied with the client reference file.
        $this->assertSame('RSSMRA80A01H501U', $identity->generate($mario));

        $customer = $this->postJson('/api/v1/customers', $mario + [
            'creation_key' => (string) Str::uuid(),
            // A submitted value must not override the derived identity value.
            'fiscal_code' => null,
        ])->assertCreated()->assertJsonPath('data.fiscal_code', 'RSSMRA80A01H501U')->json('data');

        $updatedIdentity = [...$mario, 'first_name' => 'Giuseppe'];
        $expected = $identity->generate($updatedIdentity);
        $this->patchJson('/api/v1/customers/'.$customer['id'], $updatedIdentity + [
            'version' => $customer['version'],
            'confirm_distinct' => true,
            'fiscal_code' => 'RSSMRA80A01H501U',
        ])->assertOk()->assertJsonPath('data.fiscal_code', $expected);
    }

    public function test_blank_optional_territory_controls_do_not_fail_customer_validation(): void
    {
        $this->login($this->owner('blank-territory-controls@example.test'));

        $this->postJson('/api/v1/customers/duplicate-check', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace',
            'birth_country_code' => '', 'birth_municipality_id' => '', 'birth_province_code' => '',
            'residence_country_code' => '', 'residence_municipality_id' => '', 'residence_province_code' => '',
        ])->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_foreign_customer_uses_the_selected_country_and_manual_locality_without_an_italian_municipality(): void
    {
        $this->login($this->owner('foreign-customer@example.test'));

        $this->postJson('/api/v1/customers', [
            'first_name' => 'Marie', 'last_name' => 'Durand', 'date_of_birth' => '1990-02-14', 'sex' => 'female',
            'birth_country_code' => 'FR', 'birth_place' => 'Paris', 'city' => 'Paris', 'residence_country_code' => 'FR',
            'creation_key' => (string) Str::uuid(),
        ])->assertCreated()
            ->assertJsonPath('data.birth_country_code', 'FR')
            ->assertJsonPath('data.birth_municipality_id', null)
            ->assertJsonPath('data.birth_place', 'Paris')
            ->assertJsonPath('data.city', 'Paris')
            // A country needs an approved Agenzia fiscal-place mapping before
            // an Italian fiscal code can be automatically derived.
            ->assertJsonPath('data.fiscal_code', null);
    }

    public function test_family_links_and_privacy_records_are_tenant_scoped_versioned_and_audited(): void
    {
        $firstOwner = $this->owner('family@example.test');
        $otherOwner = $this->owner('other-family@example.test');
        $this->login($firstOwner);
        $customer = $this->customer();
        $relative = $this->customer('Charles', 'Babbage');
        $this->postJson('/api/v1/customers/'.$customer.'/family', ['related_customer_id' => $relative, 'relationship' => 'partner'])->assertCreated()->assertJsonPath('data.related_customer.first_name', 'Charles');
        $this->getJson('/api/v1/customers/'.$customer.'/family')->assertOk()->assertJsonCount(1, 'data');

        $saved = $this->postJson('/api/v1/customers/'.$customer.'/privacy', [
            'purpose' => 'privacy_notice', 'granted' => true, 'notice_version' => '2026.1',
            'legal_basis' => 'information duty', 'evidence' => 'Signed at reception',
        ])->assertOk()->assertJsonPath('data.version', 1)->json('data');
        $this->postJson('/api/v1/customers/'.$customer.'/privacy', [
            'purpose' => 'privacy_notice', 'granted' => false, 'notice_version' => '2026.1',
            'legal_basis' => 'information duty', 'evidence' => 'Withdrawal recorded', 'version' => $saved['version'],
        ])->assertOk()->assertJsonPath('data.granted', false)->assertJsonPath('data.version', 2);
        $this->getJson('/api/v1/customers/'.$customer.'/privacy')->assertOk()->assertJsonCount(1, 'data')->assertJsonCount(2, 'history');
        $this->assertDatabaseHas('customer_events', ['customer_id' => $customer, 'action' => 'privacy.withdrawn']);

        $this->login($otherOwner);
        $this->getJson('/api/v1/customers/'.$customer.'/family')->assertNotFound();
        $this->getJson('/api/v1/customers/'.$customer.'/privacy')->assertNotFound();
        $this->postJson('/api/v1/customers/'.$customer.'/family', ['related_customer_id' => $relative, 'relationship' => 'attack'])->assertNotFound();
    }

    public function test_current_istat_header_and_legacy_numeric_key_preserve_existing_id(): void
    {
        $legacy = TerritoryMunicipality::create([
            'istat_code' => '58091', 'name' => 'Roma', 'province_code' => 'RM',
            'active' => true, 'source_version' => 'numeric-column catalogue',
        ]);
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([
            ['Codice Comune formato numerico', 'Codice Comune formato alfanumerico', 'Denominazione (Italiana e straniera)', 'Sigla automobilistica', 'Denominazione Regione', 'Codice Catastale del Comune'],
            [58091, '058091', 'Roma', 'RM', 'Lazio', 'H501'],
            [15146, '015146', 'Milano', 'MI', 'Lombardia', 'F205'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'istat-test-').'.xlsx';
        try {
            (new Xlsx($spreadsheet))->save($path);
            $command = app(SyncItalianMunicipalities::class);
            $command->setLaravel(app());
            $output = new BufferedOutput();
            $exit = $command->run(new ArrayInput(['source' => $path, '--catalogue-version' => 'test-current-catalogue']), $output);
            $this->assertSame(0, $exit, $output->fetch());
            $this->assertDatabaseCount('territory_municipalities', 2);
            $this->assertDatabaseHas('territory_municipalities', ['id' => $legacy->id, 'istat_code' => '58091', 'cadastral_code' => 'H501', 'cadastral_source_version' => 'test-current-catalogue']);
            $this->assertDatabaseHas('territory_municipalities', ['istat_code' => '015146', 'cadastral_code' => 'F205']);
            $this->assertFileExists($path);
        } finally {
            @unlink($path);
        }
    }

    public function test_official_catalogue_import_upserts_municipalities_with_cadastral_codes(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([
            ['Codice Comune formato numerico', 'Denominazione in italiano', 'Sigla automobilistica', 'Denominazione regione', 'Codice catastale'],
            ['058091', 'Roma', 'RM', 'Lazio', 'H501'],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'istat-test-').'.xlsx';
        try {
            (new Xlsx($spreadsheet))->save($path);
            $command = app(SyncItalianMunicipalities::class);
            $command->setLaravel(app());
            $output = new BufferedOutput();
            $exit = $command->run(new ArrayInput(['source' => $path, '--catalogue-version' => 'test-catalogue']), $output);
            $this->assertSame(0, $exit, $output->fetch());
            $this->assertDatabaseHas('territory_municipalities', ['istat_code' => '058091', 'name' => 'Roma', 'cadastral_code' => 'H501', 'source_version' => 'test-catalogue']);
        } finally {
            @unlink($path);
        }
    }
}
