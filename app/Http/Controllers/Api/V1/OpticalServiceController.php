<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OpticalService;
use App\Services\Audit;
use App\Services\Commerce\Money;
use App\Services\Commerce\ShopLock;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OpticalServiceController extends Controller
{
    private function permit(string $permission): void
    {
        abort_unless(app(TenantContext::class)->membership()->can($permission), 403);
    }

    public function index(Request $request)
    {
        $this->permit('orders.read');
        $data = $request->validate(['active' => 'nullable|boolean', 'category' => 'nullable|in:laboratory,additional', 'search' => 'nullable|string|max:100']);
        return ['data' => OpticalService::when(array_key_exists('active', $data), fn ($q) => $q->where('active', $data['active']))
            ->when($data['category'] ?? null, fn ($q, $category) => $q->where('category', $category))
            ->when($data['search'] ?? null, fn ($q, $value) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$value.'%')->orWhere('code', 'like', '%'.$value.'%')))
            ->orderBy('category')->orderBy('name')->get()];
    }

    public function save(Request $request, ?int $id = null)
    {
        $this->permit('shop.update');
        $data = $request->validate(['code' => 'required|string|max:80', 'name' => 'required|string|max:150', 'category' => 'required|in:laboratory,additional', 'price' => 'required|string|max:24', 'active' => 'required|boolean', 'version' => $id ? 'required|integer|min:1' : 'prohibited']);
        return DB::transaction(function () use ($data, $id, $request) {
            $shop = ShopLock::acquire();
            $row = $id ? OpticalService::lockForUpdate()->findOrFail($id) : new OpticalService;
            if ($id) abort_unless($row->version === (int) $data['version'], 409, 'Service changed. Refresh before saving.');
            if (OpticalService::whereRaw('LOWER(code) = ?', [mb_strtolower($data['code'])])->when($id, fn ($q) => $q->whereKeyNot($id))->exists()) {
                throw ValidationException::withMessages(['code' => 'This service code already exists.']);
            }
            $row->fill([
                'code' => $data['code'],
                'name' => $data['name'],
                'category' => $data['category'],
                'active' => $data['active'],
                'price_minor' => Money::parse($data['price'], $shop->currency, 'service price'),
                'currency' => $shop->currency,
                'price_decimals' => Money::precision($shop->currency),
            ]);
            $row->version = $id ? $row->version + 1 : 1;
            $row->save();
            Audit::record('optical_service.saved', $shop->id, $request->user()->id, 'optical_service', $row->id);
            return response()->json(['data' => $row], $id ? 200 : 201);
        }, 3);
    }
}
