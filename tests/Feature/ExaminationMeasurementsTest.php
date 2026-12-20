<?php

namespace Tests\Feature;

use App\Models\OpticalRecord;
use App\Services\OpticalDictionary;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ExaminationMeasurementsTest extends TestCase
{
    public function test_measurements_are_optional_and_use_the_existing_record_json(): void
    {
        $objective = [
            'autorefractor_od_sphere' => 0,
            'autorefractor_os_prism' => 1.75,
            'autorefractor_os_base' => 'in',
            'retinoscopy_distance_od_sphere' => -1.25,
            'retinoscopy_near_od_sphere' => 0.75,
            'pd_near' => 61,
            'near_pd_od' => 30,
            'near_pd_os' => 29,
            'va_natural_binocular' => 0,
            'va_corrected_binocular' => 1,
        ];
        $validated = validator(['data' => $objective], OpticalDictionary::rules('examination'))->validate();
        $this->assertSame($objective, $validated['data']);
        $record = new OpticalRecord(['kind' => 'examination', 'data' => $validated['data']]);
        $this->assertSame($objective, $record->data);
        $record->data = ['od_sphere' => 0, ...$objective];
        OpticalDictionary::validateFinal($record);
        $record->data = ['od_sphere' => 0];
        OpticalDictionary::validateFinal($record);
    }

    public function test_invalid_and_non_examination_objective_values_are_rejected(): void
    {
        $values = ['data' => ['retinoscopy_near_od_axis' => 181, 'autorefractor_os_base' => 'diagonal']];
        $errors = validator($values, OpticalDictionary::rules('examination'))->errors();
        $this->assertTrue($errors->has('data.retinoscopy_near_od_axis'));
        $this->assertTrue($errors->has('data.autorefractor_os_base'));
        $this->assertTrue(validator($values, OpticalDictionary::rules('prescription'))->errors()->has('data'));
    }

    public function test_objective_sphere_does_not_satisfy_the_existing_finalization_rule(): void
    {
        $record = new OpticalRecord(['kind' => 'examination', 'data' => ['autorefractor_od_sphere' => 0]]);
        try {
            OpticalDictionary::validateFinal($record);
            $this->fail('Expected the existing subjective sphere requirement.');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('data.od_sphere', $error->errors());
        }
    }
}
