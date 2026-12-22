<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\TerritoryCountry;
use App\Models\TerritoryMunicipality;
use App\Models\User;
use App\Services\CustomerIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class FiscalCodeDecodingTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/v1/customers/identity/health-card';

    private function login(): void
    {
        $user = User::factory()->create(['email' => 'fiscal-decode@example.test', 'password' => 'TestingPassword123!']);
        $shop = new Shop(['name' => 'Fiscal decode fixture']);
        $shop->status = 'active';
        $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $user->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        Auth::forgetGuards();
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'TestingPassword123!'])->assertOk();
        Auth::forgetGuards();
    }

    private function rome(array $overrides = []): TerritoryMunicipality
    {
        return TerritoryMunicipality::create(array_replace([
            'istat_code' => '058091', 'name' => 'Roma', 'province_code' => 'RM',
            'region_name' => 'Lazio', 'cadastral_code' => 'H501', 'active' => true,
            'source_version' => 'test-fixture',
        ], $overrides));
    }

    public function test_scanner_and_manual_codes_decode_with_same_local_authority_and_no_mutation(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 22)->startOfDay());
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A01H501U'])->assertUnauthorized();
        $this->login();
        $roma = $this->rome();
        foreach (['RSSMRA80A01H501U', '123 rssmra80a01h501u 999', 'RSSMRA80A01H50MM'] as $input) {
            $this->postJson(self::ENDPOINT, ['barcode' => $input])->assertOk()
                ->assertJsonPath('data.sex', 'male')
                ->assertJsonPath('data.date_of_birth', '1980-01-01')
                ->assertJsonPath('data.date_candidates', ['1980-01-01'])
                ->assertJsonPath('data.place_code', 'H501')
                ->assertJsonPath('data.birth_municipality.id', $roma->id)
                ->assertJsonPath('data.birth_country.code', 'IT');
        }
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A41H501Y'])->assertOk()
            ->assertJsonPath('data.sex', 'female')
            ->assertJsonPath('data.date_of_birth', '1980-01-01');
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_century_ambiguity_and_leap_date_are_returned_without_guessing(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 22)->startOfDay());
        $this->login();
        $roma = $this->rome();
        // Omocodia affects only the seven numeric positions.
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRALNAQMHRLMY'])->assertOk()
            ->assertJsonPath('data.fiscal_code', 'RSSMRALNAQMHRLMY')
            ->assertJsonPath('data.sex', 'female')
            ->assertJsonPath('data.date_of_birth', null)
            ->assertJsonPath('data.date_candidates', ['1902-01-01', '2002-01-01'])
            ->assertJsonPath('data.birth_municipality.id', $roma->id);
        // 1900 was not a leap year; 2000 was.
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA00B29H501Y'])->assertOk()
            ->assertJsonPath('data.date_of_birth', '2000-02-29');
    }

    public function test_bad_checksum_impossible_dates_and_ambiguous_scans_are_rejected(): void
    {
        $this->login();
        foreach (['RSSMRA80A01H501A', 'RSSMRA80B31H501W', 'RSSMRA80A40H501Z', 'RSSMRA80A01H50', 'RSSMRA80A01H501U RSSMRA80A41H501Y'] as $code) {
            $this->postJson(self::ENDPOINT, ['barcode' => $code])->assertUnprocessable()->assertJsonValidationErrors('barcode');
        }
        $this->postJson('/api/v1/customers', [
            'first_name' => 'Invalid', 'last_name' => 'Code', 'creation_key' => (string) Str::uuid(),
            'fiscal_code' => 'RSSMRA80B31H501W', 'preserve_fiscal_code' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('fiscal_code');
    }

    public function test_birth_place_remains_unresolved_when_mappings_are_missing_or_ambiguous(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 22)->startOfDay());
        $this->login();
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A01Y999X'])->assertOk()
            ->assertJsonPath('data.birth_municipality', null);
        $this->rome();
        $historical = $this->rome(['istat_code' => '900001', 'name' => 'Historic fixture', 'active' => false]);
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A01H501U'])->assertOk()
            ->assertJsonPath('data.birth_municipality', null);
        $historical->update(['valid_to' => '1950-12-31']);
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A01H501U'])->assertOk()
            ->assertJsonPath('data.birth_municipality.name', 'Roma');
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA02A01H501E'])->assertOk()
            ->assertJsonPath('data.birth_municipality', null);
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A01Z404R'])->assertOk()
            ->assertJsonPath('data.birth_country', null)
            ->assertJsonPath('data.birth_municipality', null);
        TerritoryCountry::where('code', 'US')->update(['fiscal_code_place' => 'Z404']);
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A01Z404R'])->assertOk()
            ->assertJsonPath('data.birth_country.code', 'US')
            ->assertJsonPath('data.birth_municipality', null);
    }

    public function test_verified_catalogue_decodes_unseeded_cities_and_retains_legacy_reference_id(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 22)->startOfDay());
        $this->login();
        $legacy = TerritoryMunicipality::create([
            'istat_code' => '15146', 'name' => 'Milano', 'province_code' => 'MI',
            'region_name' => 'Lombardia', 'cadastral_code' => null, 'active' => true,
            'source_version' => 'legacy numeric import',
        ]);
        foreach ([
            ['RSSMRA80A01L219M', 'Torino', 'male', 'TO'],
            ['RSSMRA80A41F839A', 'Napoli', 'female', 'NA'],
            ['RSSMRA80A01D612Y', 'Firenze', 'male', 'FI'],
            ['RSSMRA80A41A944M', 'Bologna', 'female', 'BO'],
            ['RSSMRA80A01F205X', 'Milano', 'male', 'MI'],
        ] as [$code, $name, $sex, $province]) {
            $this->postJson(self::ENDPOINT, ['barcode' => $code])->assertOk()
                ->assertJsonPath('data.sex', $sex)
                ->assertJsonPath('data.date_of_birth', '1980-01-01')
                ->assertJsonPath('data.birth_country.code', 'IT')
                ->assertJsonPath('data.birth_municipality.name', $name)
                ->assertJsonPath('data.birth_municipality.province_code', $province);
        }
        $this->postJson(self::ENDPOINT, ['barcode' => '123 rssmra80a01f205x 999'])->assertOk()
            ->assertJsonPath('data.birth_municipality.id', $legacy->id);
        $this->assertDatabaseCount('territory_municipalities', 5);
        $this->assertDatabaseHas('territory_municipalities', ['id' => $legacy->id, 'istat_code' => '15146', 'cadastral_code' => 'F205']);
        $this->assertDatabaseCount('customers', 0);
    }

    public function test_snapshot_does_not_guess_historical_name_or_overwrite_conflicting_code(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 22)->startOfDay());
        $this->login();
        // Abano was renamed Abano Terme in 1924. The code alone does not fix the century.
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA02A01A001L'])->assertOk()
            ->assertJsonPath('data.date_of_birth', null)
            ->assertJsonPath('data.birth_municipality', null);
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA02A01A001L', 'date_of_birth' => '1999-01-01'])->assertOk()
            ->assertJsonPath('data.date_of_birth', null)
            ->assertJsonPath('data.birth_municipality', null);
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA02A01A001L', 'date_of_birth' => '2002-01-01'])->assertOk()
            ->assertJsonPath('data.date_of_birth', '2002-01-01')
            ->assertJsonPath('data.date_candidates', ['1902-01-01', '2002-01-01'])
            ->assertJsonPath('data.birth_municipality.name', 'Abano Terme');
        // Earlier date still must not match the newly repaired current row.
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA02A01A001L', 'date_of_birth' => '1902-01-01'])->assertOk()
            ->assertJsonPath('data.birth_municipality', null);
        $conflict = TerritoryMunicipality::create([
            'istat_code' => '001272', 'name' => 'Torino', 'province_code' => 'TO',
            'cadastral_code' => 'Y999', 'active' => true, 'source_version' => 'existing approved mapping',
        ]);
        $this->postJson(self::ENDPOINT, ['barcode' => 'RSSMRA80A01L219M'])->assertOk()
            ->assertJsonPath('data.birth_municipality', null);
        $this->assertDatabaseHas('territory_municipalities', ['id' => $conflict->id, 'cadastral_code' => 'Y999']);
        $this->assertDatabaseCount('territory_municipalities', 2);
    }

    public function test_explicit_valid_code_is_retained_on_create_and_incomplete_update(): void
    {
        $this->login();
        $roma = $this->rome();
        $customer = $this->postJson('/api/v1/customers', [
            'first_name' => 'Mario', 'last_name' => 'Rossi', 'creation_key' => (string) Str::uuid(),
            'fiscal_code' => 'RSSMRA80A01H50MM', 'preserve_fiscal_code' => true, 'sex' => 'male',
            'birth_municipality_id' => $roma->id, 'birth_country_code' => 'IT',
        ])->assertCreated()->assertJsonPath('data.fiscal_code', 'RSSMRA80A01H50MM')->json('data');
        $payload = [
            'first_name' => 'Mario', 'last_name' => 'Rossi', 'version' => $customer['version'],
            'fiscal_code' => 'RSSMRA80A01H50MM', 'preserve_fiscal_code' => true, 'sex' => 'male',
            'birth_municipality_id' => $roma->id, 'birth_country_code' => 'IT',
        ];
        $customer = $this->patchJson('/api/v1/customers/'.$customer['id'], $payload)
            ->assertOk()->assertJsonPath('data.fiscal_code', 'RSSMRA80A01H50MM')->json('data');
        $this->patchJson('/api/v1/customers/'.$customer['id'], array_replace($payload, [
            'version' => $customer['version'], 'date_of_birth' => '1980-01-01',
        ]))->assertOk()->assertJsonPath('data.fiscal_code', 'RSSMRA80A01H50MM');
        $this->getJson('/api/v1/customers/'.$customer['id'])->assertOk()
            ->assertJsonPath('data.fiscal_code', 'RSSMRA80A01H50MM');
    }
}
