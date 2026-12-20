<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Services\OpticalDictionary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Tests\TestCase;

class LensWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function workspace(array $fields = [], array $dx = [], array $sx = []): string
    {
        return json_encode(['version' => 1, 'fields' => (object) $fields, 'controls' => compact('dx', 'sx')], JSON_THROW_ON_ERROR);
    }

    public function test_workspace_is_hidden_bounded_validated_and_contact_lens_only(): void
    {
        $valid = $this->workspace(
            ['pre_dx_note' => 'Test', 'conf_file' => 'instructions.pdf', 'conf_datap' => '2026-02-28', 'serv_29_qta' => '1', 'ctr_dx_sost' => true, 'for_sconto' => '4'],
            [['data' => '', 'commento' => 'Test', 'es' => false, 'sostituzione' => true]],
        );
        $this->assertArrayNotHasKey('lens_workspace', OpticalDictionary::fields('contact_lens'));
        $this->assertTrue(validator(['data' => ['lens_workspace' => $valid]], OpticalDictionary::rules('contact_lens'))->passes());
        $this->assertTrue(validator(['data' => ['lens_workspace' => $valid]], OpticalDictionary::rules('examination'))->errors()->has('data'));
        foreach ([
            '{',
            str_replace('"version":1', '"version":2', $valid),
            $this->workspace(['for_totale' => '13']),
            $this->workspace(['serv_30_qta' => '1']),
            $this->workspace(['ctr_dx_sost' => 'true']),
            $this->workspace(['conf_file' => '..\\instructions.pdf']),
            $this->workspace(['conf_data' => '2026-02-29']),
            $this->workspace(['pre_dx_note' => str_repeat('x', 5001)]),
            $this->workspace([], array_fill(0, 51, ['data' => '', 'commento' => '', 'es' => false, 'sostituzione' => false])),
            $this->workspace([], array_fill(0, 20, ['data' => '', 'commento' => str_repeat('x', 5000), 'es' => false, 'sostituzione' => false])),
        ] as $invalid) {
            $this->assertTrue(validator(['data' => ['lens_workspace' => $invalid]], OpticalDictionary::rules('contact_lens'))->errors()->has('data.lens_workspace'));
        }
    }

    public function test_legacy_draft_edits_preserve_workspace_and_finalization_keeps_existing_rules(): void
    {
        $user = User::factory()->create(['password' => 'SyntheticTestPassword123!']);
        $shop = new Shop(['name' => 'Synthetic test shop']);
        $shop->status = 'active';
        $shop->save();
        ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $user->id, 'role_id' => Role::where('name', 'owner')->value('id')]);
        $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'SyntheticTestPassword123!'])->assertOk();
        Auth::forgetGuards();
        $customerId = $this->postJson('/api/v1/customers', ['first_name' => 'Synthetic', 'last_name' => 'Patient', 'creation_key' => (string) Str::uuid()])->assertCreated()->json('data.id');

        $path = '/api/v1/customers/'.$customerId.'/optical/';
        $workspace = $this->workspace(['len_dx_marca' => 'Synthetic test lens']);
        $common = ['recorded_on' => '2026-01-01', 'practitioner' => 'Synthetic Optician'];
        $id = $this->postJson($path.'contact_lens', $common + ['creation_key' => (string) Str::uuid(), 'data' => ['lens_workspace' => $workspace]])
            ->assertCreated()->assertJsonPath('data.data.lens_workspace', $workspace)->json('data.id');
        $exportPath = '/api/v1/record-output/optical?purpose=export&format=json';
        $this->getJson($exportPath)->assertUnprocessable();
        $this->getJson($exportPath.'&customer_id='.$customerId.'&record_id='.$id)
            ->assertOk()->assertJsonPath('record.id', $id)->assertJsonPath('record.data.lens_workspace', $workspace);
        $unrelated = $this->postJson('/api/v1/customers', ['first_name' => 'Other', 'last_name' => 'Fixture', 'creation_key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $this->getJson($exportPath.'&customer_id='.$unrelated.'&record_id='.$id)->assertNotFound();
        $this->postJson($path.$id.'/finalize', ['version' => 1])->assertUnprocessable()->assertJsonValidationErrors('data.od_power');
        $this->patchJson($path.$id, $common + ['version' => 1, 'data' => ['od_power' => -1, 'od_base_curve' => 8.6, 'od_diameter' => 14]])
            ->assertOk()->assertJsonPath('data.data.lens_workspace', $workspace);
        $this->postJson($path.$id.'/finalize', ['version' => 2])->assertOk()->assertJsonPath('data.data.lens_workspace', $workspace);
        $this->postJson($path.$id.'/amend', ['version' => 3, 'creation_key' => (string) Str::uuid(), 'reason' => 'Synthetic correction'])
            ->assertCreated()->assertJsonPath('data.data.lens_workspace', $workspace);
    }
}
