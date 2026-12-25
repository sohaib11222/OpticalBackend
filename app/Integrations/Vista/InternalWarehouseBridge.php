<?php

namespace App\Integrations\Vista;

use App\Models\InternalWarehouseCheckout;
use App\Models\VistaConnection;
use App\Services\Audit;
use App\Services\Commerce\ShopLock;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Server-side first-party seller bridge. Provider is authoritative for all
 * central stock, wholesale rates, wallet transactions and source orders.
 * CRM stores only checkout intent references, never another wallet balance.
 */
class InternalWarehouseBridge
{
    public const READ = 'internal_warehouse.read';
    public const PURCHASE = 'internal_warehouse.purchase';
    public const RECEIVE = 'internal_warehouse.receive';

    public function __construct(private readonly VistaClient $client) {}

    private function membership()
    {
        return app(TenantContext::class)->membership();
    }

    private function can(string $operation): bool
    {
        $m = $this->membership();
        if (! $m->can(self::READ) || ! $m->can('financial.cost')) {
            return false;
        }
        return match ($operation) {
            self::PURCHASE => $m->can(self::PURCHASE),
            self::RECEIVE => $m->can(self::RECEIVE) && $m->can('products.read') && $m->can('stock.read') && $m->can('stock.write')
                && $m->can('suppliers.read') && $m->can('procurement.read') && $m->can('procurement.write') && $m->can('procurement.receive'),
            default => true,
        };
    }

    private function connection(string $permission = self::READ): VistaConnection
    {
        if (! $this->can($permission)) {
            throw new InternalWarehouseFailure(403, 'You do not have permission to use this Internal Warehouse operation.', 'warehouse_permission_required');
        }
        $connection = VistaConnection::first();
        if (! $connection) {
            throw new InternalWarehouseFailure(403, 'Connect a Vista Express seller account.', 'warehouse_connection_required');
        }
        if ($connection->access_mode !== 'vista360') {
            throw new InternalWarehouseFailure(403, 'Sign in using the Vista Express 360 seller connection.', 'internal_warehouse_subscription_required');
        }
        if ($connection->status === 'disconnected' || ! $connection->access_token || ! $connection->expires_at?->isFuture()) {
            throw new InternalWarehouseFailure(403, 'Reconnect your Vista Express seller account.', 'warehouse_reconnect_required');
        }
        // The remote warehouse endpoints enforce fresh subscriptions and
        // the current seller/store grant on every request. No local plan
        // cache, standalone connection, email match or client-supplied ID
        // is sufficient for authorization.
        return $connection;
    }

    public function access(): array
    {
        try {
            $connection = $this->connection();
            $data = $this->source($connection, 'GET', 'access');
            $this->assertSeller($connection, $data);
            if (($data['eligible'] ?? null) !== true || ($data['currency'] ?? null) !== 'EUR') {
                throw new InternalWarehouseFailure(403, 'An eligible active Vista360 subscription is required.', 'internal_warehouse_subscription_required');
            }
            $purchase = $this->can(self::PURCHASE);
            $pending = $purchase ? $this->intents($connection)->where('state', 'pending')->first() : null;

            return [
                'eligible' => true,
                'reason' => null,
                'can_purchase' => $purchase,
                'can_receive' => $this->can(self::RECEIVE),
                'currency' => 'EUR',
                'wallet_url' => $this->walletUrl($data['wallet_url'] ?? null),
                'pending_checkout_key' => $pending?->client_key,
                'pending_quote_fingerprint' => $pending?->quote_fingerprint,
                'pending_can_retry' => $pending && (int) $pending->actor_id === (int) $this->membership()->user_id,
            ];
        } catch (VistaFailure $failure) {
            return $this->lockedAccess(match ($failure->reason) {
                'warehouse_permission_required' => 'permission_required',
                'warehouse_connection_required' => 'connection_required',
                'internal_warehouse_subscription_required', 'vista360_subscription_required' => 'subscription_required',
                'warehouse_reconnect_required' => 'reconnect_required',
                default => in_array($failure->status, [401, 403], true) ? 'reconnect_required' : 'provider_unavailable',
            });
        } catch (HttpExceptionInterface $failure) {
            return $this->lockedAccess($failure->getStatusCode() === 409 ? 'reconnect_required' : 'provider_unavailable');
        }
    }

    private function lockedAccess(string $reason): array
    {
        return ['eligible' => false, 'reason' => $reason, 'can_purchase' => false, 'can_receive' => false, 'pending_checkout_key' => null, 'pending_quote_fingerprint' => null, 'pending_can_retry' => false];
    }

    public function receivingConnection(): VistaConnection
    {
        $connection = $this->connection(self::RECEIVE);
        $data = $this->source($connection, 'GET', 'access');
        $this->assertSeller($connection, $data);
        if (($data['eligible'] ?? null) !== true || ($data['currency'] ?? null) !== 'EUR') {
            throw new InternalWarehouseFailure(403, 'An eligible active Vista360 subscription is required.', 'internal_warehouse_subscription_required');
        }

        return $connection;
    }

    public function orderForReceipt(int $id): array
    {
        $connection = $this->connection(self::RECEIVE);
        return $this->sourceOrder($connection, $id);
    }

    public function products(array $filters): array
    {
        return $this->source($this->connection(), 'GET', 'products', $filters);
    }

    public function product(int $id): array
    {
        return $this->source($this->connection(), 'GET', 'products/'.$id);
    }

    public function cart(): array
    {
        // Requires purchase permission because the source creates the cart on
        // first access, and this screen is a buying workspace.
        return $this->source($this->connection(self::PURCHASE), 'GET', 'cart');
    }

    public function quote(): array
    {
        return $this->source($this->connection(self::PURCHASE), 'GET', 'quote');
    }

    public function cartMutation(string $method, string $path, array $data = []): array
    {
        $connection = $this->connection(self::PURCHASE);
        return $this->serialized($connection, function () use ($connection, $method, $path, $data) {
            if ($this->intents($connection)->where('state', 'pending')->exists()) {
                throw new InternalWarehouseFailure(409, 'Resolve your pending Warehouse checkout before changing the cart.', 'warehouse_checkout_pending');
            }
            return $this->source($connection, $method, $path, $data);
        });
    }

    public function orders(array $filters): array
    {
        $connection = $this->connection();
        $data = $this->source($connection, 'GET', 'orders', $filters);
        if (! isset($data['data']) || ! is_array($data['data'])) {
            $this->invalidResponse();
        }
        foreach ($data['data'] as $order) {
            if (! is_array($order)) {
                $this->invalidResponse();
            }
            $this->assertOrder($connection, $order);
        }
        $data['data'] = $this->withReceiptProgress($connection, $data['data']);
        return $data;
    }

    public function order(int $id): array
    {
        $connection = $this->connection();
        return $this->withReceiptProgress($connection, [$this->sourceOrder($connection, $id)])[0];
    }

    private function sourceOrder(VistaConnection $connection, int $id): array
    {
        $data = $this->source($connection, 'GET', 'orders/'.$id);
        $this->assertOrder($connection, $data, $id);
        return $data;
    }

    private function assertSeller(VistaConnection $connection, array $data): void
    {
        if ((string) ($data['seller_id'] ?? '') !== (string) $connection->subject
            || (string) ($data['store_id'] ?? '') !== (string) $connection->store_id) {
            $this->invalidResponse();
        }
    }

    private function assertOrder(VistaConnection $connection, array $order, ?int $expectedId = null): void
    {
        $this->assertSeller($connection, $order);
        $id = filter_var($order['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (! $id || ($expectedId !== null && $id !== $expectedId) || ($order['currency'] ?? null) !== 'EUR'
            || ! is_array($order['items'] ?? null)) {
            $this->invalidResponse();
        }
        foreach ($order['items'] as $line) {
            if (! is_array($line) || ! filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) {
                $this->invalidResponse();
            }
        }
    }

    private function source(VistaConnection $connection, string $method, string $path, array $data = []): array
    {
        $response = $this->client->send($method, 'warehouse/'.$path, $data, $connection);
        if (! is_array($response['data'] ?? null)) {
            $this->invalidResponse();
        }
        return $response['data'];
    }

    private function invalidResponse(): never
    {
        throw new InternalWarehouseFailure(502, 'Vista returned an unexpected Warehouse response. Please try again.', 'warehouse_invalid_response');
    }

    private function intents(VistaConnection $connection)
    {
        return InternalWarehouseCheckout::where('vista_connection_id', $connection->id)
            ->where('seller_subject', $connection->subject)->where('store_id', $connection->store_id);
    }

    private function serialized(VistaConnection $connection, callable $action): mixed
    {
        // No remote requests under a local DB transaction. Serialize cart,
        // charge and reconciliation operations through the existing cache lock
        // plus a persisted shop-level pending intent. Cache lock expires safely;
        // provider idempotency is still authoritative if the process dies.
        $lock = Cache::lock('internal-warehouse:shop:'.$connection->shop_id, 180);
        if (! $lock->get()) {
            throw new InternalWarehouseFailure(409, 'Another Warehouse operation is in progress. Please retry shortly.', 'warehouse_operation_busy');
        }
        try {
            return $action();
        } finally {
            $lock->release();
        }
    }

    public function checkout(string $clientKey, string $quote): array
    {
        $connection = $this->connection(self::PURCHASE);
        return $this->serialized($connection, function () use ($connection, $clientKey, $quote) {
            $actor = (int) $this->membership()->user_id;
            // Fail closed before even recording a fresh payment intent; the
            // checkout route checks entitlement again under provider control.
            $access = $this->source($connection, 'GET', 'access');
            $this->assertSeller($connection, $access);
            if (($access['eligible'] ?? null) !== true || ($access['currency'] ?? null) !== 'EUR') {
                throw new InternalWarehouseFailure(403, 'An eligible active Vista360 subscription is required.', 'internal_warehouse_subscription_required');
            }

            $intent = DB::transaction(function () use ($connection, $clientKey, $quote, $actor) {
                ShopLock::acquire();
                $existing = $this->intents($connection)->where('client_key', $clientKey)->lockForUpdate()->first();
                if ($existing) {
                    if (! hash_equals($existing->quote_fingerprint, $quote)) {
                        throw new InternalWarehouseFailure(409, 'This purchase key was used for a different quote.', 'warehouse_checkout_key_conflict');
                    }
                    return $existing;
                }
                if ($this->intents($connection)->where('state', 'pending')->exists()) {
                    throw new InternalWarehouseFailure(409, 'Resolve your pending Warehouse checkout before starting another.', 'warehouse_checkout_pending');
                }
                $intent = InternalWarehouseCheckout::create([
                    'vista_connection_id' => $connection->id,
                    'seller_subject' => $connection->subject,
                    'store_id' => $connection->store_id,
                    'actor_id' => $actor,
                    'client_key' => $clientKey,
                    'provider_key' => hash('sha256', implode('|', ['optical-crm-warehouse-v1', $connection->provider, $connection->subject, $connection->store_id, $clientKey])),
                    'quote_fingerprint' => $quote,
                    'state' => 'pending',
                ]);
                Audit::record('internal_warehouse.checkout_requested', $connection->shop_id, $actor, 'internal_warehouse_checkout', $intent->id);
                return $intent;
            });

            if ($intent->state === 'failed') {
                throw new InternalWarehouseFailure(409, 'This purchase was rejected. Review the cart and obtain a new quote.', $intent->error_code ?? 'warehouse_checkout_failed');
            }

            // Status first on replay: never post a new purchase if an earlier
            // timeout already charged the seller. A committed intent is
            // immutable and only re-reads the provider's authoritative result.
            if (! $intent->wasRecentlyCreated || $intent->state === 'committed') {
                $result = $this->sourceStatus($connection, $intent);
                if ($result) {
                    return $result;
                }
                if ($intent->state === 'committed') {
                    $this->invalidResponse();
                }
            }
            if ((int) $intent->actor_id !== $actor) {
                throw new InternalWarehouseFailure(409, 'Only the operator who approved this pending payment can retry it.', 'warehouse_checkout_pending');
            }
            try {
                $order = $this->source($connection, 'POST', 'checkout', [
                    'idempotency_key' => $intent->provider_key,
                    'quote_fingerprint' => $intent->quote_fingerprint,
                ]);
                $this->assertOrder($connection, $order);
                return $this->committed($intent, $order);
            } catch (VistaFailure $failure) {
                // Only explicit locked-source validation rejection can prove
                // no purchase. Network/timeouts, 5xx and grant changes keep
                // the durable intent pending until source status is known.
                if (in_array($failure->reason, ['warehouse_quote_changed', 'warehouse_address_required', 'warehouse_insufficient_funds', 'warehouse_stock_unavailable', 'warehouse_invalid_cart', 'warehouse_checkout_key_conflict'], true)
                    && in_array($failure->status, [409, 422], true)) {
                    DB::transaction(function () use ($intent, $failure, $connection, $actor) {
                        ShopLock::acquire();
                        $fresh = InternalWarehouseCheckout::whereKey($intent->id)->lockForUpdate()->firstOrFail();
                        if ($fresh->state === 'pending') {
                            $fresh->update(['state' => 'failed', 'error_code' => $failure->reason]);
                            Audit::record('internal_warehouse.checkout_rejected', $connection->shop_id, $actor, 'internal_warehouse_checkout', $fresh->id);
                        }
                    });
                }
                throw $failure;
            }
        });
    }

    private function committed(InternalWarehouseCheckout $intent, array $order): array
    {
        DB::transaction(function () use ($intent, $order) {
            ShopLock::acquire();
            $fresh = InternalWarehouseCheckout::whereKey($intent->id)->lockForUpdate()->firstOrFail();
            if ($fresh->state === 'committed') {
                if ((int) $fresh->remote_order_id !== (int) $order['id']) {
                    $this->invalidResponse();
                }
                return;
            }
            // Provider confirmation wins, even if the previous local response
            // was interpreted as rejected. Never record a second charge.
            $fresh->update(['state' => 'committed', 'remote_order_id' => (int) $order['id'], 'error_code' => null]);
            Audit::record('internal_warehouse.checkout_committed', $fresh->shop_id, $fresh->actor_id, 'internal_warehouse_checkout', $fresh->id);
        });
        return $order;
    }

    /** Returns an authoritative committed order, or null when not yet found. */
    private function sourceStatus(VistaConnection $connection, InternalWarehouseCheckout $intent): ?array
    {
        $status = $this->source($connection, 'GET', 'checkout/'.$intent->provider_key);
        if (($status['state'] ?? null) === 'not_found') {
            return null;
        }
        $order = $status['order'] ?? null;
        if (($status['state'] ?? null) !== 'committed' || ! is_array($order)) {
            $this->invalidResponse();
        }
        $this->assertOrder($connection, $order, $intent->remote_order_id ? (int) $intent->remote_order_id : null);
        return $this->committed($intent, $order);
    }

    public function checkoutStatus(string $clientKey): array
    {
        $connection = $this->connection(self::PURCHASE);
        return $this->serialized($connection, function () use ($connection, $clientKey) {
            $intent = $this->intents($connection)->where('client_key', $clientKey)->first();
            if (! $intent) {
                return ['state' => 'not_found', 'order' => null];
            }
            // Even a locally rejected result is checked against the provider,
            // as the source is the only authority on the seller wallet.
            $order = $this->sourceStatus($connection, $intent);
            if ($order) {
                return ['state' => 'committed', 'order' => $order];
            }
            if ($intent->state === 'committed') {
                $this->invalidResponse();
            }
            return [
                'state' => $intent->state,
                'order' => null,
                'quote_fingerprint' => $intent->quote_fingerprint,
                'can_retry' => $intent->state === 'pending' && (int) $intent->actor_id === (int) $this->membership()->user_id,
                'error_code' => $intent->error_code,
            ];
        });
    }

    /** Local accepted receipt totals remain distinct from remote fulfilment. */
    private function withReceiptProgress(VistaConnection $connection, array $orders): array
    {
        $ids = array_map(fn (array $order) => (int) $order['id'], $orders);
        if ($ids === []) {
            return [];
        }
        $counts = DB::table('vista_warehouse_receipt_lines as lines')
            ->join('vista_warehouse_receipts as receipts', function ($join) {
                $join->on('receipts.id', '=', 'lines.receipt_id')->on('receipts.shop_id', '=', 'lines.shop_id');
            })
            ->where('receipts.shop_id', $connection->shop_id)
            ->where('receipts.vista_connection_id', $connection->id)
            ->whereIn('receipts.order_id', $ids)
            ->groupBy('receipts.order_id')
            ->selectRaw('receipts.order_id, SUM(lines.quantity) as quantity')
            ->pluck('quantity', 'order_id');
        return array_map(function (array $order) use ($counts) {
            $ordered = array_sum(array_map(fn (array $line) => (int) ($line['quantity'] ?? 0), $order['items']));
            $received = (int) ($counts[(int) $order['id']] ?? 0);
            return array_merge($order, ['received_quantity' => $received, 'outstanding_quantity' => max(0, $ordered - $received)]);
        }, $orders);
    }


    private function walletUrl(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 1000) {
            return null;
        }
        $parsed = parse_url($value);
        if (! $parsed || empty($parsed['host']) || isset($parsed['user']) || isset($parsed['pass'])
            || isset($parsed['query']) || isset($parsed['fragment'])) {
            return null;
        }
        return (($parsed['scheme'] ?? null) === 'https'
            || (app()->environment(['local', 'testing']) && ($parsed['scheme'] ?? null) === 'http' && in_array($parsed['host'], ['127.0.0.1', 'localhost'], true)))
            ? $value : null;
    }

}
