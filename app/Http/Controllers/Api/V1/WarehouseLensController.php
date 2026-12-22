<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WarehouseLensController extends Controller
{
    private const TEXT = [
        'ophthalmic_lenses' => ['lens_type', 'coatings'],
        'contact_lenses' => ['geometry', 'replacement_frequency', 'addition_grade', 'model', 'brand', 'name'],
    ];

    private const NUMBERS = [
        'ophthalmic_lenses' => ['sphere', 'cylinder', 'axis', 'addition', 'refractive_index'],
        'contact_lenses' => ['sphere', 'cylinder', 'axis', 'base_curve', 'diameter', 'lenses_per_box'],
    ];

    public function search(Request $request)
    {
        $membership = app(TenantContext::class)->membership();
        abort_unless($membership->can('products.read') && $membership->can('stock.read'), 403);
        $d = $request->validate([
            'category' => 'required|in:ophthalmic_lenses,contact_lenses',
            'page' => 'nullable|integer|min:1',
            'code' => 'nullable|string|max:150',
            'lens_type' => 'nullable|string|max:150',
            'coatings' => 'nullable|string|max:150',
            'geometry' => 'nullable|string|max:150',
            'replacement_frequency' => 'nullable|string|max:150',
            'addition_grade' => 'nullable|string|max:150',
            'model' => 'nullable|string|max:150',
            'brand' => 'nullable|string|max:150',
            'name' => 'nullable|string|max:200',
            'sphere' => 'nullable|numeric|between:-99.999,99.999|decimal:0,3',
            'cylinder' => 'nullable|numeric|between:-99.999,99.999|decimal:0,3',
            'axis' => 'nullable|integer|between:0,180',
            'addition' => 'nullable|numeric|between:-99.999,99.999|decimal:0,3',
            'refractive_index' => 'nullable|numeric|between:1,3|decimal:0,3',
            'base_curve' => 'nullable|numeric|gt:0|lt:10000|decimal:0,3',
            'diameter' => 'nullable|numeric|gt:0|lt:10000|decimal:0,3',
            'lenses_per_box' => 'nullable|integer|between:1,9999',
        ]);
        $category = $d['category'];
        $text = self::TEXT[$category];
        $numbers = self::NUMBERS[$category];
        foreach (array_diff(array_keys($d), ['category', 'page', 'code', ...$text, ...$numbers]) as $invalid) {
            if (isset($d[$invalid])) {
                throw ValidationException::withMessages([$invalid => 'This filter does not apply to the selected lens type.']);
            }
        }
        $today = now($membership->shop->timezone)->toDateString();
        $q = Product::query()->select(['id', 'name', 'sku', 'barcode', 'internal_code', 'internal_barcode', 'warehouse_attributes'])
            ->where('warehouse_category', $category)
            ->where('status', 'active')
            ->withSum('balances as lens_on_hand', 'on_hand')
            ->withSum('balances as lens_reserved', 'reserved')
            ->withExists(['priceListItems as supplier_catalogue_listing' => fn ($p) =>
                $p->where('active', true)->whereHas('supplier', fn ($s) => $s->where('active', true)->where('kind', 'supplier'))
                    ->where(fn ($valid) => $valid->whereNull('valid_from')->orWhereDate('valid_from', '<=', $today))
                    ->where(fn ($valid) => $valid->whereNull('valid_until')->orWhereDate('valid_until', '>=', $today))]);
        $grammar = $q->getQuery()->getGrammar();
        if (isset($d['code'])) {
            $code = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($d['code'])).'%';
            $q->where(function ($part) use ($code) {
                foreach (['sku', 'barcode', 'internal_code', 'internal_barcode'] as $column) {
                    $part->orWhereRaw("LOWER({$column}) LIKE ? ESCAPE '!'", [$code]);
                }
            });
        }
        foreach ($numbers as $key) {
            if (! isset($d[$key])) continue;
            $path = 'warehouse_attributes->'.$key;
            $column = $grammar->wrap($path);
            $same = "CAST({$column} AS DECIMAL(12,3)) = CAST(? AS DECIMAL(12,3))";
            if ($category === 'ophthalmic_lenses' && $key === 'axis') {
                // Generic stock lenses are edged to the prescription axis. If a specific
                // stock variant does record an axis, do not offer a mismatched one.
                $q->where(fn ($axis) => $axis->whereNull($path)->orWhereRaw($same, [$d[$key]]));
            } else {
                $q->whereRaw($same, [$d[$key]]);
            }
        }
        $photochromic = $grammar->wrap('warehouse_attributes->photochromic');
        foreach ($text as $key) {
            if (! isset($d[$key])) continue;
            $column = $grammar->wrap(in_array($key, ['model', 'brand', 'name'], true) ? $key : 'warehouse_attributes->'.$key);
            $variants = self::textVariants($key, $d[$key]);
            $q->where(function ($part) use ($key, $column, $variants, $photochromic) {
                foreach ($variants as $value) {
                    $part->orWhereRaw("LOWER(TRIM({$column})) = ?", [$value]);
                    if ($key === 'coatings' && $value === 'fotocromatico') {
                        // Only use explicitly recorded photochromic configuration, never infer it from the name.
                        $part->orWhereRaw("LOWER(TRIM({$photochromic})) IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
                            'yes', 'si', 'sì', 'true', '1', 'photochromic', 'fotocromatico', 'grey', 'gray',
                            'grigio', 'brown', 'marrone', 'green', 'verde',
                        ]);
                    }
                }
            });
        }
        return $q->orderBy('name')->orderBy('id')->paginate(24, page: $d['page'] ?? 1)->through(function (Product $p) {
            $available = max(0, (int) $p->lens_on_hand - (int) $p->lens_reserved);
            return [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'code' => $p->barcode ?: $p->internal_barcode ?: $p->internal_code,
                'specifications' => array_intersect_key($p->warehouse_attributes ?? [], array_flip([
                    'sphere', 'cylinder', 'axis', 'addition', 'base_curve', 'diameter', 'lenses_per_box',
                    'lens_type', 'refractive_index', 'coatings', 'photochromic', 'geometry', 'replacement_frequency', 'addition_grade',
                ])),
                'available' => $available,
                'availability' => $available > 0 ? 'in_stock' : ($p->supplier_catalogue_listing ? 'orderable' : 'out_of_stock'),
            ];
        });
    }

    private static function textVariants(string $field, string $raw): array
    {
        $sets = match ($field) {
            'lens_type' => [['single_vision', 'single-vision', 'single vision', 'monofocale'], ['progressive', 'progressiva'], ['occupational', 'occupazionale'], ['bifocal', 'bifocale']],
            'coatings' => [['anti_reflective', 'anti-reflective', 'antireflective', 'antiriflesso', 'ar'], ['photochromic', 'fotocromatico', 'fotocromatica'], ['hard_coat', 'hard coat', 'indurente']],
            'geometry' => [['spherical', 'sferica'], ['toric', 'torica', 'morbida torica', 'soft toric'], ['multifocal', 'multifocale']],
            'replacement_frequency' => [['daily', 'giornaliera'], ['monthly', 'mensile'], ['fortnightly', 'quindicinale'], ['quarterly', 'trimestrale'], ['annual', 'annuale'], ['custom', 'su misura']],
            'addition_grade' => [['low', 'bassa'], ['medium', 'media'], ['high', 'alta']],
            default => [],
        };
        $value = mb_strtolower(trim($raw));
        foreach ($sets as $set) {
            if (in_array($value, $set, true)) return $set;
        }
        return [$value];
    }
}
