<?php

namespace App\Services\Commerce;

use Illuminate\Validation\ValidationException;

final class WarehouseProduct
{
    private const COMMON = ['manufacturer', 'notes'];

    private const FRAME = ['colour_code', 'gender', 'frame_size', 'bridge_size', 'temple_length', 'frame_shape', 'frame_type', 'mounting_type'];

    private const POWER = ['sphere', 'cylinder', 'axis', 'addition', 'diameter'];

    public const FIELDS = [
        'optical_frames' => self::FRAME,
        'sunglasses' => [...self::FRAME, 'lens_colour', 'polarisation'],
        'ophthalmic_lenses' => [...self::POWER, 'lens_type', 'refractive_index', 'coatings', 'photochromic'],
        'contact_lenses' => [...self::POWER, 'base_curve', 'lenses_per_box', 'geometry', 'replacement_frequency', 'addition_grade'],
        'contact_lens_solutions' => ['volume', 'pack_size'],
        'accessories_spare_parts' => ['subcategory', 'pack_size'],
        'other_products' => [],
    ];

    public static function permittedFields(?string $category): array
    {
        return $category === null ? [] : [...self::COMMON, ...self::FIELDS[$category]];
    }

    public static function attributes(?string $category, ?array $attributes): ?array
    {
        if ($attributes === null) {
            return null;
        }

        $allowed = self::permittedFields($category);
        $result = [];
        foreach ($attributes as $key => $value) {
            $field = 'warehouse_attributes.'.$key;
            if (! in_array($key, $allowed, true)) {
                throw ValidationException::withMessages([$field => 'This specification does not apply to the selected warehouse category.']);
            }
            if ($value === null || trim($value) === '') {
                continue;
            }
            $value = trim($value);
            $valid = match ($key) {
                'axis' => preg_match('/^\d{1,3}$/D', $value) && (int) $value <= 180,
                'lenses_per_box', 'pack_size' => preg_match('/^\d{1,4}$/D', $value) && (int) $value > 0,
                'sphere', 'cylinder', 'addition' => preg_match('/^[+-]?\d{1,2}(?:\.\d{1,3})?$/D', $value),
                'frame_size', 'bridge_size', 'temple_length', 'diameter', 'base_curve', 'volume' => preg_match('/^\d{1,4}(?:\.\d{1,3})?$/D', $value) && (float) $value > 0,
                'refractive_index' => preg_match('/^\d(?:\.\d{1,3})?$/D', $value) && (float) $value >= 1 && (float) $value <= 3,
                'polarisation' => in_array(strtolower($value), ['yes', 'no'], true),
                default => true,
            };
            if (! $valid || mb_strlen($value) > ($key === 'notes' ? 2000 : 150)) {
                throw ValidationException::withMessages([$field => 'Enter a valid value for this specification.']);
            }
            $result[$key] = $value;
        }
        ksort($result);

        return $result ?: null;
    }

    public static function variationIdentity(?array $attributes): array
    {
        $keys = ['colour_code', 'frame_size', 'bridge_size', 'temple_length', 'lens_colour', 'material',
            'polarisation', 'lens_type', 'refractive_index', 'sphere', 'cylinder', 'axis', 'addition',
            'diameter', 'base_curve', 'coatings', 'photochromic', 'lenses_per_box', 'volume', 'pack_size', 'geometry', 'replacement_frequency', 'addition_grade'];
        $identity = array_intersect_key($attributes ?? [], array_flip($keys));
        foreach ($identity as $key => &$value) {
            if (in_array($key, ['frame_size', 'bridge_size', 'temple_length', 'refractive_index', 'sphere', 'cylinder', 'axis', 'addition', 'diameter', 'base_curve', 'lenses_per_box', 'volume', 'pack_size'], true)) {
                $value = rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
            }
        }
        unset($value);
        ksort($identity);

        return $identity;
    }

    /** A retailer may encode the same GTIN with additional leading zeroes. */
    public static function equivalentGtins(string $code): array
    {
        if (! self::validGtin($code)) {
            return [$code];
        }

        $significant = ltrim($code, '0');
        $values = [];
        foreach ([8, 12, 13, 14] as $length) {
            if (strlen($significant) <= $length) {
                $values[] = str_pad($significant, $length, '0', STR_PAD_LEFT);
            }
        }

        return $values;
    }

    public static function validGtin(string $code): bool
    {
        if (! preg_match('/^(?:\d{8}|\d{12,14})$/D', $code) || trim($code, '0') === '') {
            return false;
        }
        $sum = 0;
        $weight = 3;
        for ($i = strlen($code) - 2; $i >= 0; $i--) {
            $sum += (int) $code[$i] * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }

        return (10 - $sum % 10) % 10 === (int) $code[strlen($code) - 1];
    }
}
