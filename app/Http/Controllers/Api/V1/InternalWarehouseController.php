<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Integrations\Vista\InternalWarehouseBridge;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InternalWarehouseController extends Controller
{
    public function __construct(private readonly InternalWarehouseBridge $bridge) {}

    private function data(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }

    public function access(): JsonResponse
    {
        return $this->data($this->bridge->access());
    }

    public function products(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:120',
            'type' => 'nullable|in:eyeglasses,contact_lenses,contact_lens_solutions',
            'category_id' => 'nullable|integer|min:1',
            'availability' => 'nullable|in:all,in_stock,out_of_stock,low_stock',
            'page' => 'nullable|integer|min:1|max:10000',
            'per_page' => 'nullable|integer|min:1|max:60',
        ]);
        return $this->data($this->bridge->products(array_filter($filters, fn ($v) => $v !== null)));
    }

    public function product(int $id): JsonResponse
    {
        return $this->data($this->bridge->product($id));
    }

    public function cart(): JsonResponse
    {
        return $this->data($this->bridge->cart());
    }

    public function quote(): JsonResponse
    {
        return $this->data($this->bridge->quote());
    }

    public function addCartItem(Request $request): JsonResponse
    {
        $data = $request->validate(['warehouse_product_id' => 'required|integer|min:1', 'quantity' => 'required|integer|min:1|max:4294967295']);
        return $this->data($this->bridge->cartMutation('POST', 'cart/items', $data));
    }

    public function updateCartItem(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['quantity' => 'required|integer|min:1|max:4294967295']);
        return $this->data($this->bridge->cartMutation('PUT', 'cart/items/'.$id, $data));
    }

    public function removeCartItem(int $id): JsonResponse
    {
        return $this->data($this->bridge->cartMutation('DELETE', 'cart/items/'.$id));
    }

    public function checkout(Request $request): JsonResponse
    {
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'quote_fingerprint' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'shipping_address' => 'prohibited',
            'store_id' => 'prohibited',
            'seller_id' => 'prohibited',
            'total' => 'prohibited',
            'price' => 'prohibited',
            'shipping_fee' => 'prohibited',
        ]);
        return $this->data($this->bridge->checkout(strtolower($data['idempotency_key']), $data['quote_fingerprint']));
    }

    public function checkoutStatus(string $key): JsonResponse
    {
        return $this->data($this->bridge->checkoutStatus(strtolower($key)));
    }

    public function orders(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:120',
            'status' => 'nullable|in:pending,confirmed,processing,shipped,delivered,cancelled',
            'payment_status' => 'nullable|in:paid,refunded',
            'page' => 'nullable|integer|min:1|max:10000',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        return $this->data($this->bridge->orders(array_filter($filters, fn ($v) => $v !== null)));
    }

    public function order(int $id): JsonResponse
    {
        return $this->data($this->bridge->order($id));
    }
}
