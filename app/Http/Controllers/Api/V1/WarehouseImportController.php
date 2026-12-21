<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\Commerce\Catalog;
use App\Services\Commerce\Money;
use App\Services\Commerce\ShopLock;
use App\Services\Commerce\WarehouseProduct;
use App\Services\Files\FileScanner;
use App\Services\Imports\CustomerFileReader;
use App\Services\Operations\Access;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WarehouseImportController extends Controller
{
    private const REQUIRED = ['sku', 'name', 'category', 'brand', 'model', 'color', 'price'];

    private const OPTIONAL = ['barcode', 'description', 'warehouse_category'];

    private function guard(): void
    {
        Access::require('products.read');
        Access::require('products.write');
    }

    private function key(Request $r, string $token): string
    {
        return 'warehouse-import:'.app(TenantContext::class)->id().':'.$r->user()->id.':'.$token;
    }

    public function preview(Request $r, CustomerFileReader $reader, FileScanner $scanner)
    {
        $this->guard();
        $file = $r->validate(['file' => 'required|file|max:1024|mimes:csv,txt,xlsx'])['file'];
        $extension = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($extension, ['csv', 'xlsx'], true), 422, 'Upload a CSV or XLSX file.');
        $path = $file->getRealPath();
        $handle = fopen($path, 'rb');
        abort_unless($handle !== false, 422, 'Could not read file.');
        try {
            abort_unless($scanner->scan($handle), 422, 'The file could not be cleared for import.');
        } finally {
            fclose($handle);
        }
        try {
            $book = $reader->read($path, $extension, null, ',', true);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable) {
            abort(422, 'This file is not a readable catalog workbook.');
        }
        $headers = array_map(fn ($v) => strtolower(trim($v)), $book['headers']);
        $allowed = [...self::REQUIRED, ...self::OPTIONAL];
        abort_if(array_diff(self::REQUIRED, $headers) || array_diff($headers, $allowed) || array_unique($headers) !== $headers, 422, 'Use the Warehouse import template headers.');
        abort_if(count($book['rows']) > 100, 422, 'Import at most 100 products per file.');
        $currency = app(TenantContext::class)->membership()->shop->currency;
        abort_unless($currency, 409, 'Set the shop currency before importing.');
        $rows = [];
        $seenSkus = $seenBarcodes = [];
        foreach ($book['rows'] as $row) {
            $num = $row['row_number'];
            $data = [];
            foreach ($headers as $i => $header) {
                $data[$header] = $row['values'][$i] ?? '';
            }
            $sku = strtoupper($data['sku']);
            $code = $data['barcode'] ?? '';
            $errors = $row['errors'];
            $target = $sku !== '' ? Product::where('sku', $sku)->first() : null;
            $gtins = $code !== '' ? WarehouseProduct::equivalentGtins($code) : [];
            $byBarcode = $code !== '' && Product::where(fn ($query) => $query->whereIn('barcode', $gtins)->orWhere('internal_barcode', $code))->when($target, fn ($q) => $q->whereKeyNot($target->id))->exists();
            $category = ProductCategory::where('name', $data['category'])->where('status', 'active')->first();
            if (! $category) {
                $errors[] = 'Select the exact name of an active product category.';
            }
            $warehouse = $data['warehouse_category'] ?? '';
            if ($warehouse !== '' && ! in_array($warehouse, ['optical_frames', 'sunglasses', 'ophthalmic_lenses', 'contact_lenses', 'contact_lens_solutions', 'accessories_spare_parts', 'other_products'], true)) {
                $errors[] = 'Choose a supported warehouse category code.';
            }
            $limits = ['name' => 200, 'brand' => 100, 'model' => 100, 'color' => 80, 'description' => 4096];
            foreach ($limits as $field => $max) {
                $v = $data[$field] ?? '';
                if (($field !== 'description' && $v === '') || mb_strlen($v) > $max) {
                    $errors[] = 'Check '.$field.'.';
                }
            }
            if (! preg_match('/^[A-Z0-9][A-Z0-9._-]{0,79}$/D', $sku)) {
                $errors[] = 'Enter a valid SKU.';
            }
            if ($byBarcode) {
                $errors[] = 'Barcode belongs to another record. Resolve the identifier conflict.';
            }
            if ($code !== '' && $code !== $target?->barcode && ! WarehouseProduct::validGtin($code)) {
                $errors[] = 'Enter a valid manufacturer GTIN or leave it blank for internal labeling.';
            }
            if ($target?->status === 'archived') {
                $errors[] = 'Restore the archived product before updating.';
            }
            try {
                Money::parse($data['price'], $currency);
            } catch (ValidationException) {
                $errors[] = 'Enter a valid price in '.$currency.'.';
            }
            $seenSkus[$sku][] = $num;
            if ($code !== '') {
                $canonical = WarehouseProduct::validGtin($code) ? str_pad($code, 14, '0', STR_PAD_LEFT) : $code;
                $seenBarcodes[$canonical][] = $num;
            }
            $rows[$num] = ['row' => $num, 'sku' => $sku, 'name' => $data['name'], 'action' => $target ? 'update' : 'create', 'errors' => $errors, 'version' => $target?->version, 'id' => $target?->id,
                'payload' => ['sku' => $sku, 'name' => $data['name'], 'brand' => $data['brand'], 'model' => $data['model'], 'color' => $data['color'], 'category_id' => $category?->id, 'price' => $data['price'], 'barcode' => $code ?: $target?->barcode, 'description' => ($data['description'] ?? '') ?: $target?->description, 'low_stock_threshold' => $target?->low_stock_threshold ?? 0, ...($warehouse !== '' ? ['warehouse_category' => $warehouse] : [])]];
        }
        foreach (array_merge(array_values($seenSkus), array_values($seenBarcodes)) as $group) {
            if (count($group) > 1) {
                foreach ($group as $num) {
                    $rows[$num]['errors'][] = 'Duplicate identifier in this file.';
                }
            }
        }
        $token = (string) Str::uuid();
        Cache::store('database')->put($this->key($r, $token), ['rows' => $rows, 'currency' => $currency], now()->addMinutes(15));

        return ['token' => $token, 'headers' => $headers, 'rows' => array_values(array_map(fn ($row) => array_intersect_key($row, array_flip(['row', 'sku', 'name', 'action', 'errors'])), $rows))];
    }

    public function commit(Request $r, Catalog $catalog)
    {
        $this->guard();
        $d = $r->validate(['token' => 'required|uuid', 'rows' => 'required|array|min:1|max:100', 'rows.*' => 'required|integer|min:2|distinct']);
        $key = $this->key($r, $d['token']);
        $selected = array_map('intval', $d['rows']);
        sort($selected);

        return Cache::store('database')->lock($key.':lock', 120)->block(3, function () use ($key, $selected, $catalog, $r) {
            $review = Cache::store('database')->get($key);
            abort_unless($review, 409, 'Review expired. Upload and review the file again.');
            if (isset($review['result'])) {
                abort_unless($review['committed'] === $selected, 409, 'This review has already been committed.');

                return $review['result'];
            }
            $result = DB::transaction(function () use ($selected, $review, $catalog, $r) {
                $shop = ShopLock::acquire();
                abort_unless($review['currency'] === $shop->currency, 409, 'Shop currency changed; preview again.');
                $count = ['created' => 0, 'updated' => 0];
                foreach ($selected as $num) {
                    $row = $review['rows'][$num] ?? null;
                    abort_unless($row && ! $row['errors'], 422, 'Only valid reviewed rows may be committed.');
                    $data = $row['payload'];
                    $target = Product::where('sku', $row['sku'])->first();
                    abort_unless($target?->id === $row['id'] && $target?->version === $row['version'], 409, 'A product changed after preview. Review the file again.');
                    if ($data['barcode'] && Product::where(fn ($q) => $q->whereIn('barcode', WarehouseProduct::equivalentGtins($data['barcode']))->orWhere('internal_barcode', $data['barcode']))
                        ->when($target, fn ($q) => $q->whereKeyNot($target->id))->exists()) {
                        abort(409, 'A barcode was assigned after preview. Review the file again.');
                    }
                    if ($target) {
                        $data['version'] = $row['version'];
                        $catalog->save($data, $r->user()->id, $target->id);
                        $count['updated']++;
                    } else {
                        $data['creation_key'] = (string) Str::uuid();
                        $data['initial_quantity'] = 0;
                        $catalog->save($data, $r->user()->id);
                        $count['created']++;
                    }
                }

                return $count;
            }, 3);
            Cache::store('database')->put($key, ['result' => $result, 'committed' => $selected], now()->addMinutes(15));

            return $result;
        });
    }
}
