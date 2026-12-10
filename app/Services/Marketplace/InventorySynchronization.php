<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceStockEvent;
use App\Models\StockBalance;
use App\Models\VistaConnection;
use App\Models\VistaOutbox;
use App\Models\VistaPublication;
use App\Services\Audit;
use App\Services\Commerce\ShopLock;
use Illuminate\Support\Facades\DB;

/**
 * The marketplace is not allowed to mutate store stock merely because a
 * snapshot changed. This ledger is the future provider webhook boundary: each
 * provider event is idempotent and reconciliation is visible before a signed
 * provider contract can enable automatic adjustments.
 */
class InventorySynchronization
{
    public function health(VistaConnection $connection): array
    {
        $publications = VistaPublication::where('vista_connection_id', $connection->id)->with('product:id,name,sku')->get()->map(function (VistaPublication $publication) {
            $balance = (int) StockBalance::where('product_id', $publication->product_id)->sum(DB::raw('on_hand - reserved'));
            // The outbox retains history, so summing every successful publish
            // would overstate a product that was republished. The latest
            // durable operation is the provider-facing allocation snapshot.
            $allocated = (int) (VistaOutbox::where('vista_publication_id', $publication->id)->latest('id')->value('allocated_quantity') ?? 0);
            return ['publication_id' => $publication->id, 'product_id' => $publication->product_id, 'sku' => $publication->product?->sku, 'name' => $publication->product?->name, 'available_minor_units' => $balance, 'allocated_to_marketplace' => $allocated, 'remote_id' => $publication->remote_id, 'visible' => $publication->visible];
        })->values();

        return ['mode' => $connection->inventory_mode ?: 'allocated', 'synchronization_available' => (bool) config('vista.inventory_synchronization_enabled'), 'last_checked_at' => $connection->inventory_checked_at, 'outbox_pending' => VistaOutbox::whereIn('status', ['pending', 'processing', 'uncertain'])->count(), 'idempotent_events' => MarketplaceStockEvent::where('vista_connection_id', $connection->id)->count(), 'publications' => $publications];
    }

    public function configure(VistaConnection $connection, string $mode, int $actor): VistaConnection
    {
        return DB::transaction(function () use ($connection, $mode, $actor) {
            $shop = ShopLock::acquire();
            $connection = VistaConnection::lockForUpdate()->findOrFail($connection->id);
            abort_if($mode === 'synchronized' && ! config('vista.inventory_synchronization_enabled'), 409, 'Synchronized inventory is disabled until the approved marketplace event contract is installed. Allocated stock remains active.');
            abort_if($mode === 'synchronized' && $connection->status !== 'connected', 409, 'Reconnect Vista Express before enabling synchronized inventory.');
            $connection->forceFill(['inventory_mode' => $mode, 'inventory_checked_at' => now()])->save();
            Audit::record('vista.inventory_mode_changed', $shop->id, $actor, 'vista_connection', $connection->id);
            return $connection;
        }, 3);
    }

    public function reconcile(VistaConnection $connection, int $actor): array
    {
        return DB::transaction(function () use ($connection, $actor) {
            $shop = ShopLock::acquire();
            $connection = VistaConnection::lockForUpdate()->findOrFail($connection->id);
            $connection->forceFill(['inventory_checked_at' => now()])->save();
            Audit::record('vista.inventory_reconciled', $shop->id, $actor, 'vista_connection', $connection->id);
            // This intentionally performs no stock movement. A snapshot can be
            // stale or incomplete; only a signed provider event adapter may
            // produce a local inventory movement under the shop lock.
            return $this->health($connection);
        }, 3);
    }
}
