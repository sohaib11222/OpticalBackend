<?php

namespace App\Integrations\Vista;

use App\Models\VistaConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class VistaClient
{
    public function base(): string
    {
        $base = rtrim((string) config('vista.base_url'), '/');
        $u = parse_url($base);
        abort_unless(config('vista.enabled') && strlen((string) config('vista.client_secret')) >= 32 && $u && ! isset($u['user']) && ! isset($u['pass']) && ! isset($u['query']) && ! isset($u['fragment']), 503, 'Vista Express is not configured. Standalone shop features remain available.');
        abort_unless(($u['scheme'] ?? '') === 'https' || (app()->environment(['local', 'testing']) && ($u['scheme'] ?? '') === 'http' && in_array($u['host'] ?? '', ['localhost', '127.0.0.1'])), 503, 'Vista requires HTTPS or an explicit local development address.');

        return $base;
    }

    public function send(string $method, string $path, array $data = [], ?VistaConnection $connection = null, ?array $image = null): array
    {
        $base = $this->base();
        if ($connection) {
            abort_unless(hash_equals($connection->provider, $base) && $connection->status !== 'disconnected' && $connection->access_token, 409, 'Reconnect this Vista Express account.');
        }
        $request = Http::acceptJson()->connectTimeout(5)->timeout(config('vista.timeout', 20))->withoutRedirecting();
        if ($connection) {
            $request = $request->withToken($connection->access_token);
        }
        if ($image) {
            $request = $request->attach('file', $image['bytes'], $image['filename']);
        }
        try {
            $url = $base.'/api/optical/'.$path;
            $response = match ($method) {
                'GET' => $request->get($url, $data),
                'POST' => $request->post($url, $data),
                'PUT' => $request->put($url, $data),
                'DELETE' => $request->delete($url, $data),
                default => throw new \InvalidArgumentException('Unsupported Vista HTTP method.'),
            };
        } catch (ConnectionException) {
            if (str_starts_with($path, 'warehouse/')) {
                throw new InternalWarehouseFailure(503, 'Vista Warehouse did not respond. Retry the same operation or check its status.', 'warehouse_provider_unavailable');
            }
            throw new VistaFailure(503, 'Vista Express did not respond. Retry safely; reserved allocation is retained until the result is known.');
        }
        if (! $response->successful()) {
            $code = $response->status();
            $providerCode = is_string($response->json('code')) ? $response->json('code') : null;
            $providerData = is_array($response->json('data')) ? $response->json('data') : [];
            $invalid = array_filter(array_keys((array) $response->json('errors', [])), fn ($key) => is_string($key) && preg_match('/^(product\.)?[a-z_]+(\.[0-9]+)?$/D', $key));
            $fields = $invalid ? ' Fields: '.implode(', ', array_slice($invalid, 0, 10)).'.' : '';
            // Never log HTTP requests, bearer tokens, OAuth secrets or arbitrary remote exception content.
            if (str_starts_with($path, 'warehouse/')) {
                throw $this->warehouseFailure($code, $providerCode, $invalid);
            }
            if ($providerCode === 'vista360_subscription_required') {
                throw new VistaFailure(403, 'An active Vista Express 360 subscription is required. Renew or reactivate it in the Vista Seller Panel.', 'vista360_subscription_required', $providerData);
            }
            throw new VistaFailure($code, match ($code) {
                401,403 => 'Vista access expired, was revoked or the seller store is unavailable. Reconnect after resolving seller access.',409 => 'Vista product changed or this operation conflicts. Refresh the publication and review the mapping.',422 => 'Vista rejected product fields, category configuration, SKU or image. Review the publication details.'.$fields,default => 'Vista Express is temporarily unavailable. Retry the same operation.'
            }, $providerCode, $providerData);
        }
        $body = $response->status() === 204 ? [] : $response->json();
        if (! is_array($body)) {
            if (str_starts_with($path, 'warehouse/')) {
                throw new InternalWarehouseFailure(502, 'Vista returned an unexpected Warehouse response. Please try again.', 'warehouse_invalid_response');
            }
            throw new RuntimeException('Vista Express returned an invalid response.');
        }

        return $body;
    }

    /** Translate only the known warehouse failures; do not expose arbitrary remote messages. */
    private function warehouseFailure(int $status, ?string $code, array $fields): VistaFailure
    {
        $reason = match (true) {
            $code === 'warehouse_reconnect_required', $status === 401 => 'warehouse_reconnect_required',
            in_array($code, ['vista360_subscription_required', 'internal_warehouse_subscription_required'], true) => $code,
            $status === 403 => 'warehouse_reconnect_required',
            $status === 404 => 'warehouse_not_found',
            $code === 'warehouse_quote_changed' => 'warehouse_quote_changed',
            $status === 409 && $code === 'warehouse_key_conflict' => 'warehouse_checkout_key_conflict',
            $code === 'warehouse_address_required' || in_array('shipping_address', $fields, true) || in_array('address', $fields, true) => 'warehouse_address_required',
            $code === 'warehouse_insufficient_funds' || in_array('wallet', $fields, true) => 'warehouse_insufficient_funds',
            $code === 'warehouse_stock_unavailable' || in_array('quantity', $fields, true) || in_array('warehouse_product_id', $fields, true) => 'warehouse_stock_unavailable',
            $code === 'warehouse_invalid_cart' || in_array('cart', $fields, true) => 'warehouse_invalid_cart',
            default => 'warehouse_provider_unavailable',
        };
        $message = match ($reason) {
            'warehouse_reconnect_required' => 'Reconnect your Vista Express seller account.',
            'vista360_subscription_required', 'internal_warehouse_subscription_required' => 'An eligible active Vista Express 360 subscription is required.',
            'warehouse_not_found' => 'The Warehouse record is unavailable.',
            'warehouse_quote_changed' => 'The Warehouse cart, quantities or prices changed. Review and confirm a new quote.',
            'warehouse_checkout_key_conflict' => 'Vista could not accept this purchase key. No purchase was charged for this request. Review the cart and confirm a new purchase.',
            'warehouse_address_required' => 'A verified business delivery address is required. Update it in the Vista Seller Panel.',
            'warehouse_insufficient_funds' => 'The Seller Wallet has insufficient available funds.',
            'warehouse_stock_unavailable' => 'Some requested Warehouse items or quantities are no longer available.',
            'warehouse_invalid_cart' => 'Review unavailable or empty Warehouse cart items before checkout.',
            default => 'Vista Warehouse is temporarily unavailable. Retry the same operation.',
        };
        return new InternalWarehouseFailure($status, $message, $reason);
    }

}
