<?php

namespace App\Services;

use App\Models\ContactLensRecord;
use App\Models\GlassesRecord;
use App\Models\OpticalRecord;
use App\Models\OptometryRecord;
use App\Models\Prescription;
use App\Models\VisualExamination;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OpticalDictionary
{
    public const MODELS = ['optometry' => OptometryRecord::class, 'examination' => VisualExamination::class, 'prescription' => Prescription::class, 'contact_lens' => ContactLensRecord::class, 'glasses' => GlassesRecord::class];

    public const LABELS = ['optometry' => 'Optometry', 'examination' => 'Visual examination', 'prescription' => 'Prescription', 'contact_lens' => 'Contact lenses', 'glasses' => 'Glasses'];

    public static function fields(string $kind): array
    {
        abort_unless(isset(self::MODELS[$kind]), 404);
        $out = [];
        $number = function ($key, $label, $min, $max, $unit, $step = '0.01') use (&$out) {
            $out[$key] = ['label' => $label, 'type' => 'number', 'min' => $min, 'max' => $max, 'unit' => $unit, 'step' => $step];
        };
        $text = function ($key, $label, $max = 255, $type = 'text') use (&$out) {
            $out[$key] = ['label' => $label, 'type' => $type, 'maxLength' => $max];
        };
        if (in_array($kind, ['optometry', 'examination', 'prescription'])) {
            foreach (['od' => 'Right eye (OD)', 'os' => 'Left eye (OS)'] as $eye => $name) {
                // The original OD/OS fields are retained as the distance
                // prescription so existing records and integrations continue
                // to round-trip without migration.
                $number($eye.'_sphere', $name.' distance sphere', -30, 30, 'D');
                $number($eye.'_cylinder', $name.' distance cylinder', -10, 10, 'D');
                $number($eye.'_axis', $name.' distance axis', 0, 180, 'degrees', '1');
                $number($eye.'_add', $name.' addition', 0, 5, 'D');
                foreach (['intermediate' => 'intermediate', 'near' => 'near'] as $range => $label) {
                    $number($range.'_'.$eye.'_sphere', $name.' '.$label.' sphere', -30, 30, 'D');
                    $number($range.'_'.$eye.'_cylinder', $name.' '.$label.' cylinder', -10, 10, 'D');
                    $number($range.'_'.$eye.'_axis', $name.' '.$label.' axis', 0, 180, 'degrees', '1');
                }
                $number('va_natural_'.$eye, $name.' natural visual acuity', 0, 3, 'decimal');
                $number('va_corrected_'.$eye, $name.' corrected visual acuity', 0, 3, 'decimal');
            }
            $out['axis_convention'] = ['label' => 'Axis convention', 'type' => 'select', 'options' => ['tabo', 'international']];
            $number('pd_binocular', 'Binocular pupillary distance', 50, 80, 'mm');
            $number('pd_monocular_od', 'Right pupillary distance', 25, 40, 'mm');
            $number('pd_monocular_os', 'Left pupillary distance', 25, 40, 'mm');
            $number('pd_near', 'Near pupillary distance', 50, 80, 'mm');
            $number('distance_phoria', 'Distance phoria', -50, 50, 'prism diopters');
            $number('near_phoria', 'Near phoria', -50, 50, 'prism diopters');
            $out['ocular_dominance'] = ['label' => 'Ocular dominance', 'type' => 'select', 'options' => ['od', 'os', 'balanced']];
        }
        if ($kind === 'prescription') {
            $out['prescription_type'] = ['label' => 'Prescription type', 'type' => 'select', 'options' => ['single_vision', 'bifocal', 'trifocal', 'progressive'], 'required' => true];
            $number('ph_od', 'Right horizontal prism', -999.99, 999.99, 'prism diopters');
            $number('ph_os', 'Left horizontal prism', -999.99, 999.99, 'prism diopters');
            $number('pv_od', 'Right vertical prism', -999.99, 999.99, 'prism diopters');
            $number('pv_os', 'Left vertical prism', -999.99, 999.99, 'prism diopters');
            $out['ph_base_od'] = ['label' => 'Right horizontal prism base', 'type' => 'select', 'options' => ['in', 'out']];
            $out['ph_base_os'] = ['label' => 'Left horizontal prism base', 'type' => 'select', 'options' => ['in', 'out']];
            $out['pv_base_od'] = ['label' => 'Right vertical prism base', 'type' => 'select', 'options' => ['up', 'down']];
            $out['pv_base_os'] = ['label' => 'Left vertical prism base', 'type' => 'select', 'options' => ['up', 'down']];
            $text('doctor_license', 'Practitioner license', 100);
            $text('expiry_date', 'Expiry date', 10, 'date');
        }
        if ($kind === 'examination') {
            // Objective measurements remain independent from subjective refraction.
            foreach (['autorefractor', 'retinoscopy_distance', 'retinoscopy_near'] as $method) {
                foreach (['od', 'os'] as $eye) {
                    $prefix = $method.'_'.$eye.'_';
                    $label = ucfirst(str_replace('_', ' ', $method)).' '.strtoupper($eye).' ';
                    $number($prefix.'sphere', $label.'sphere', -30, 30, 'D');
                    $number($prefix.'cylinder', $label.'cylinder', -10, 10, 'D');
                    $number($prefix.'axis', $label.'axis', 0, 180, 'degrees', '1');
                    $number($prefix.'prism', $label.'prism', 0, 99.99, 'prism diopters');
                    $out[$prefix.'base'] = ['label' => $label.'base', 'type' => 'select', 'options' => ['in', 'out', 'up', 'down']];
                }
            }
            $number('near_pd_od', 'Near right half PD', 25, 40, 'mm');
            $number('near_pd_os', 'Near left half PD', 25, 40, 'mm');
            $number('va_natural_binocular', 'Uncorrected binocular visual acuity', 0, 3, 'decimal');
            $number('va_corrected_binocular', 'Corrected binocular visual acuity', 0, 3, 'decimal');
            $text('reason_for_visit', 'Reason for visit', 2000, 'textarea');
            $text('observations', 'Examination observations', 5000, 'textarea');
        }
        if ($kind === 'optometry') {
            // These fields are deliberately kept in the existing JSON clinical
            // record.  They complete the single-prescription sheet without
            // altering a finalized-record, order, or prescription contract.
            foreach (['intermediate_pd_od' => 'Intermediate right half PD', 'intermediate_pd_os' => 'Intermediate left half PD', 'near_pd_od' => 'Near right half PD', 'near_pd_os' => 'Near left half PD'] as $key => $label) {
                $number($key, $label, 25, 40, 'mm');
            }
            foreach (['ph_od' => 'Right horizontal prism', 'ph_os' => 'Left horizontal prism', 'pv_od' => 'Right vertical prism', 'pv_os' => 'Left vertical prism'] as $key => $label) {
                $number($key, $label, 0, 99.99, 'prism diopters');
            }
            foreach (['ph_base_od' => 'Right horizontal prism base', 'ph_base_os' => 'Left horizontal prism base'] as $key => $label) {
                $out[$key] = ['label' => $label, 'type' => 'select', 'options' => ['in', 'out']];
            }
            foreach (['pv_base_od' => 'Right vertical prism base', 'pv_base_os' => 'Left vertical prism base'] as $key => $label) {
                $out[$key] = ['label' => $label, 'type' => 'select', 'options' => ['up', 'down']];
            }
            $number('va_natural_binocular', 'Natural binocular visual acuity', 0, 3, 'decimal');
            $number('va_corrected_binocular', 'Corrected binocular visual acuity', 0, 3, 'decimal');
            foreach (['distance_phoria_natural' => 'Distance phoria, natural', 'distance_phoria_corrected' => 'Distance phoria, corrected', 'near_phoria_natural' => 'Near phoria, natural', 'near_phoria_corrected' => 'Near phoria, corrected'] as $key => $label) {
                $text($key, $label, 100);
            }
            $out['distance_dominance'] = ['label' => 'Distance ocular dominance', 'type' => 'select', 'options' => ['od', 'os', 'balanced']];
            $out['near_dominance'] = ['label' => 'Near ocular dominance', 'type' => 'select', 'options' => ['od', 'os', 'balanced']];
            $out['current_glasses'] = ['label' => 'Current glasses', 'type' => 'boolean'];
            $text('prescribed_by', 'Prescribed by', 150);
            $text('prescription_date', 'Prescription date', 10, 'date');
            $text('checked_by', 'Checked by', 150);
            $text('next_recall_1', 'Next recall', 10, 'date');
            $text('next_recall_reason_1', 'Next recall reason', 255);
            $text('next_recall_2', 'Second recall', 10, 'date');
            $text('next_recall_reason_2', 'Second recall reason', 255);
            $out['source'] = ['label' => 'Source', 'type' => 'select', 'options' => ['in_house', 'eye_doctor', 'previous_glasses']];
            $text('measurement_context', 'Measurement method / context', 2000, 'textarea');
        }
        if ($kind === 'contact_lens') {
            foreach (['od' => 'Right eye (OD)', 'os' => 'Left eye (OS)'] as $eye => $name) {
                $number($eye.'_power', $name.' power', -30, 30, 'D');
                $number($eye.'_cylinder', $name.' cylinder', -10, 10, 'D');
                $number($eye.'_axis', $name.' axis', 0, 180, 'degrees', '1');
                $number($eye.'_base_curve', $name.' base curve', 0.01, 99.99, 'mm');
                $number($eye.'_diameter', $name.' diameter', 0.01, 99.99, 'mm');
                $number($eye.'_r1_mm', $name.' keratometry R1', 0.01, 99.99, 'mm');
                $number($eye.'_r1_axis', $name.' keratometry R1 axis', 0, 180, 'degrees', '1');
                $number($eye.'_r2_mm', $name.' keratometry R2', 0.01, 99.99, 'mm');
                $number($eye.'_r2_axis', $name.' keratometry R2 axis', 0, 180, 'degrees', '1');
                $number($eye.'_pupil_diameter', $name.' pupil diameter', 0.01, 20, 'mm');
                $number($eye.'_eyelid_aperture', $name.' eyelid aperture', 0.01, 50, 'mm');
                $number($eye.'_but_seconds', $name.' tear-film BUT', 0, 120, 'seconds');
                $number($eye.'_schirmer_mm', $name.' Schirmer test', 0, 100, 'mm');
                $number($eye.'_over_refraction_sphere', $name.' over-refraction sphere', -30, 30, 'D');
                $number($eye.'_over_refraction_cylinder', $name.' over-refraction cylinder', -10, 10, 'D');
                $number($eye.'_over_refraction_axis', $name.' over-refraction axis', 0, 180, 'degrees', '1');
                $number($eye.'_spectacle_power', $name.' spectacle-plane power', -30, 30, 'D');
                $number($eye.'_vertex_converted_power', $name.' vertex-converted contact-lens power', -30, 30, 'D');
            }
            foreach (['brand' => 'Lens brand', 'model' => 'Lens model', 'material' => 'Material', 'lens_type' => 'Lens type', 'replacement_frequency' => 'Replacement frequency', 'color' => 'Color'] as $key => $label) {
                $text($key, $label, 150);
            }
            $out['tear_film_test'] = ['label' => 'Tear-film assessment', 'type' => 'select', 'options' => ['normal', 'reduced', 'unstable']];
            $text('trial_lens_fitting', 'Trial lens fitting', 2000, 'textarea');
            $number('vertex_distance', 'Vertex distance', 0.01, 50, 'mm');
            $number('supply_quantity', 'Supply quantity', 0, 9999, 'units', '1');
            $text('supply_date', 'Supply date', 10, 'date');
            $text('next_follow_up', 'Next follow-up', 10, 'date');
            $text('lot_number', 'Supply lot number', 150);
            $text('expiry_date', 'Supply expiry date', 10, 'date');
            $text('fitting_notes', 'Fitting and follow-up notes', 5000, 'textarea');
        }
        if ($kind === 'glasses') {
            foreach (['brand' => 'Frame brand', 'model' => 'Frame model', 'color' => 'Frame color', 'frame_size' => 'Frame size', 'lens_type' => 'Lens type', 'lens_material' => 'Lens material', 'treatment' => 'Lens treatment'] as $key => $label) {
                $text($key, $label, 150);
            }
            $number('fitting_height_od', 'Right fitting height', 0.01, 999.99, 'mm');
            $number('fitting_height_os', 'Left fitting height', 0.01, 999.99, 'mm');
        }
        $text('notes', 'Notes', 5000, 'textarea');

        return $out;
    }

    public static function rules(string $kind, bool $final = false): array
    {
        $fields = self::fields($kind);
        $fieldKeys = array_keys($fields);
        if ($kind === 'contact_lens') {
            $fieldKeys[] = 'lens_workspace';
        }
        $rules = ['data' => ['required', 'array:'.implode(',', $fieldKeys)]];
        if ($kind === 'contact_lens') {
            $rules['data.lens_workspace'] = ['bail', 'nullable', 'string', LensWorkspace::validate(...)];
        }
        foreach ($fields as $key => $field) {
            $rule = ($final && ($field['required'] ?? false)) ? 'required' : 'nullable';
            $rules['data.'.$key] = match ($field['type']) {
                'number' => [$rule, $field['step'] === '1' ? 'integer' : 'numeric', 'between:'.$field['min'].','.$field['max'], 'decimal:0,2'],
                'select' => [$rule, Rule::in($field['options'])],
                'boolean' => [$rule, 'boolean'],
                'date' => [$rule, 'date_format:Y-m-d'],
                default => [$rule, 'string', 'max:'.$field['maxLength']]
            };
        }

        return $rules;
    }

    public static function validateFinal(OpticalRecord $record): void
    {
        validator(['data' => $record->data], self::rules($record->kind, true))->validate();
        $d = $record->data;
        $errors = [];
        if (in_array($record->kind, ['prescription', 'optometry', 'examination']) && ! isset($d['od_sphere']) && ! isset($d['os_sphere'])) {
            $errors['data.od_sphere'] = 'Record at least one eye sphere measurement before finalizing.';
        }
        if ($record->kind === 'contact_lens') {
            if (! isset($d['od_power']) && ! isset($d['os_power'])) {
                $errors['data.od_power'] = 'Record at least one eye power before finalizing.';
            }
            foreach (['od', 'os'] as $eye) {
                if (isset($d[$eye.'_power'])) {
                    foreach (['base_curve', 'diameter'] as $field) {
                        if (! isset($d[$eye.'_'.$field])) {
                            $errors['data.'.$eye.'_'.$field] = 'Record the lens '.$field.' for this eye.';
                        }
                    }
                }
            }
        }
        if ($record->kind === 'glasses') {
            foreach (['brand', 'model', 'color'] as $key) {
                if (empty($d[$key])) {
                    $errors['data.'.$key] = 'This frame detail is required before finalizing.';
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
