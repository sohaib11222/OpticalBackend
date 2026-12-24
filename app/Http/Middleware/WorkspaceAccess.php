<?php

namespace App\Http\Middleware;

use App\Services\AccessCatalog;
use App\Services\Audit;
use App\Tenancy\AdminShopMembership;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;

/** Additional operation checks; existing controller policies remain authoritative. */
class WorkspaceAccess
{
    public function handle(Request $r, Closure $next)
    {
        $controller = class_basename(explode('@', $r->route()->getActionName())[0]);
        $method = $r->route()->getActionMethod();
        $module = match ($controller) {
            'CustomerController' => 'customers', 'OpticalController' => 'optical', 'AgendaController' => 'agenda',
            'CatalogController' => in_array($method, ['inventory', 'movements', 'move', 'reverse']) ? 'stock' : 'products',
            'ProductImageController' => 'products', 'OrderController' => 'orders', 'DocumentController', 'PrivateFileController' => 'files', default => null,
        };
        $action = null;
        if ($module) {
            $action = match ($method) {
                'store', 'storeComplete', 'amend', 'move' => 'create', 'update', 'retry', 'reverse' => 'edit',
                'transition' => match ($r->route('action')) {
                    'cancel' => 'archive', 'confirm' => 'edit', default => null
                },
                'archive' => 'archive', 'status' => ($module === 'agenda' && $r->input('status') !== 'cancelled') ? 'edit' : 'archive',
                'categorySave' => $r->route('id') ? 'edit' : 'create', default => null,
            };
            if ($controller === 'ProductImageController' && $method === 'store') {
                $action = 'edit';
            }
            if ($controller === 'ProductImageController' && $method === 'update' && $r->input('action') === 'archive') {
                $action = 'archive';
            }
            if ($method === 'categorySave' && $r->input('status') === 'archived') {
                abort_unless(app(TenantContext::class)->membership()->can('products.archive'), 403);
            }
            if ($r->isMethodSafe() && $r->query('purpose') === 'print') {
                $action = 'print';
            }
            if ($action) {
                abort_unless(app(TenantContext::class)->membership()->can($module.'.'.$action), 403, 'This operation is not included in your permissions.');
            }
        }
        foreach ($this->finePermissions($r, $controller, $method) as $permission) {
            abort_unless($this->permitsFineOperation($permission, $controller), 403, 'This operation is not included in your permissions.');
        }
        $response = $next($r);
        if ($module && $response->getStatusCode() < 400 && ($action || $method === 'show')) {
            Audit::record($module.'.'.($action ?? 'view'), app(TenantContext::class)->id(), $r->user()->id, $module, is_numeric($r->route('id')) ? (int) $r->route('id') : null);
        }

        return $response;
    }

    /**
     * Separate actionable operations where a controller previously used one
     * broad .write grant. Preserve scoped grants for existing roles unless an
     * operator explicitly denies the finer action.
     */
    private function finePermissions(Request $r, string $controller, string $method): array
    {
        $id = $r->route('id');
        $action = $r->route('action') ?? $r->input('action');

        return match ($controller) {
            'CustomerProfileController' => match ($method) {
                'linkFamily', 'savePrivacy' => ['customers.edit'],
                'unlinkFamily' => ['customers.archive'],
                default => [],
            },
            'CustomerImportController' => match ($method) {
                'commit' => ['customers.create', 'customers.edit'],
                default => [],
            },
            'ProcurementController' => match ($method) {
                'saveSupplier', 'savePriceList' => [$id ? 'suppliers.edit' : 'suppliers.create'],
                'saveLocation' => [$id ? 'stock.location_edit' : 'stock.location_create'],
                'createPurchaseOrder' => ['procurement.create'],
                'updatePurchaseOrder' => ['procurement.edit'],
                'transitionPurchaseOrder' => match ($action) {
                    'order' => ['procurement.edit'],
                    'cancel' => ['procurement.archive'],
                    'verify_invoice' => ['procurement.verify_invoice'],
                    default => [],
                },
                'receivePurchaseOrder' => ['procurement.receive'],
                'returnPurchaseOrder' => ['procurement.return'],
                'createTransfer' => ['stock.transfer_create'],
                'transitionTransfer' => match ($action) {
                    'dispatch', 'receive' => ['stock.transfer_post'],
                    'cancel' => ['stock.transfer_cancel'],
                    default => [],
                },
                default => [],
            },
            'LaboratoryJobController' => match ($method) {
                'update', 'notifyReady' => ['laboratory.edit'],
                'transition' => match ($action) {
                    'cancel' => ['laboratory.archive'],
                    'start', 'quality_check', 'mark_ready' => ['laboratory.edit'],
                    default => [],
                },
                default => [],
            },
            'CatalogController' => $method === 'reverse' ? ['stock.reverse'] : [],
            'OrderController' => $method === 'checkout'
                ? ['orders.edit', 'payments.create', ...($r->filled('deposit') ? ['payments.record'] : [])]
                : [],
            'PaymentController' => match ($method) {
                'save' => [$id ? 'payments.edit' : 'payments.create'],
                'payment' => $r->filled('reverses_id') ? [] : ['payments.record'],
                default => [],
            },
            'FinancialAdministrationController' => match ($method) {
                'savePayable' => [$id ? 'accounting.edit' : 'accounting.create'],
                'payablePayment', 'recordCash' => ['accounting.post'],
                'saveFiscal' => [$id ? 'fiscal.edit' : 'fiscal.create'],
                'finalizeFiscal' => ['fiscal.finalize'],
                'saveCompliance' => [$id ? 'compliance.edit' : 'compliance.create'],
                default => [],
            },
            'ReminderController' => match ($method) {
                'save' => [$id ? 'reminders.edit' : 'reminders.create'],
                'status' => [$r->input('status') === 'cancelled' ? 'reminders.archive' : 'reminders.edit'],
                'saveRule' => [$id ? 'followups.edit' : 'followups.create'],
                default => [],
            },
            'CommunicationController' => match ($method) {
                'saveTemplate' => [$id ? 'communications.edit' : 'communications.create'],
                'consent' => ['communications.edit'],
                'action' => match ($action) {
                    'cancel' => ['communications.archive'],
                    'retry', 'resolve' => ['communications.edit'],
                    default => [],
                },
                default => [],
            },
            default => [],
        };
    }

    private function permitsFineOperation(string $permission, string $controller): bool
    {
        $membership = app(TenantContext::class)->membership();
        if ($membership->can($permission)) {
            return true;
        }

        // Some action keys predate these checks: honor explicit negatives, but
        // do not take away a working legacy route when the old role has only
        // the broad permission its controller actually checked.
        $sources = AccessCatalog::ROUTE_LEGACY_FALLBACK[$permission] ?? [];
        if ($permission === 'orders.edit' && $controller === 'OrderController') {
            $sources = ['orders.write'];
        }
        if (str_starts_with($permission, 'customers.') && $controller === 'CustomerImportController') {
            $sources = ['imports.write'];
        }
        if (str_starts_with($permission, 'communications.') && $controller === 'CommunicationController') {
            $sources[] = 'communications.send';
        }
        if ($membership instanceof AdminShopMembership) {
            return collect($sources)->contains(fn ($source) => $membership->can($source));
        }
        if (str_starts_with($membership->role->name, 'operator_')
            || array_key_exists($permission, $membership->permission_overrides ?? [])) {
            return false;
        }

        return collect($sources)->contains(fn ($source) => $membership->can($source));
    }

}
