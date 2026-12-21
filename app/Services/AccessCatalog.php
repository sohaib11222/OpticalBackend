<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\Role;

/** Stable permission vocabulary shared by migrations and the employee editor. */
class AccessCatalog
{
    public const MODULES = ['customers', 'optical', 'agenda', 'products', 'stock', 'orders', 'files', 'suppliers', 'procurement', 'laboratory'];

    public const ACTIONS = ['create', 'edit', 'archive', 'print', 'export'];

    public const NEW_PERMISSIONS = ['employees.read', 'employees.manage', 'audit.read', 'audit.export', 'audit.print', 'operations.read', 'reminders.read', 'reminders.write', 'followups.read', 'followups.write', 'communications.read', 'communications.send', 'communications.manage', 'payments.read', 'payments.write', 'payments.reverse', 'payments.print', 'payments.export', 'laboratory.read', 'laboratory.write', 'laboratory.deliver', 'support.read', 'support.create', 'support.reply', 'support.manage', 'accounting.read', 'accounting.write', 'accounting.export', 'fiscal.read', 'fiscal.write', 'fiscal.submit', 'compliance.read', 'compliance.write', 'reports.advanced'];

    public static function additions(): array
    {
        $p = self::NEW_PERMISSIONS;
        foreach (self::MODULES as $module) {
            foreach (self::ACTIONS as $action) {
                $p[] = "$module.$action";
            }
        }

        return $p;
    }

    public static function legacyPresets(): array
    {
        $common = ['shop.view', 'operations.read'];

        return [
            'optometrist' => [...$common, 'customers.read', 'optical.read', 'optical.write', 'optical.create', 'optical.edit', 'optical.finalize', 'optical.print', 'agenda.read', 'agenda.write', 'agenda.create', 'agenda.edit', 'agenda.archive', 'reminders.read', 'reminders.write', 'followups.read', 'communications.read', 'communications.send', 'support.read', 'support.create', 'support.reply'],
            'salesperson' => [...$common, 'customers.read', 'products.read', 'stock.read', 'orders.read', 'reminders.read', 'support.read', 'support.create', 'support.reply'],
            'cashier' => [...$common, 'customers.read', 'products.read', 'orders.read', 'orders.write', 'orders.create', 'orders.edit', 'orders.fulfil', 'orders.print', 'laboratory.read', 'laboratory.deliver', 'reports.read', 'payments.read', 'payments.write', 'payments.print', 'reminders.read', 'support.read', 'support.create', 'support.reply'],
            'warehouse' => [...$common, 'products.read', 'stock.read', 'stock.write', 'stock.create', 'stock.edit', 'stock.print', 'suppliers.read', 'procurement.read', 'procurement.write', 'orders.read', 'laboratory.read', 'laboratory.write', 'reminders.read', 'support.read', 'support.create', 'support.reply'],
            'store_administrator' => [...$common, 'customers.read', 'products.read', 'orders.read', 'laboratory.read', 'laboratory.write', 'laboratory.deliver', 'agenda.read', 'files.read', 'reminders.read', 'followups.read', 'communications.read', 'accounting.read', 'fiscal.read', 'compliance.read', 'support.read', 'support.create', 'support.reply', 'support.manage'],
        ];
    }


    /** Fine-grained capabilities added after the legacy presets were shipped. */
    public const GRANULAR = [
        'customers.create' => ['customers.write', 'customers.create'],
        'customers.edit' => ['customers.write', 'customers.edit'],
        'customers.archive' => ['customers.write', 'customers.archive'],
        'suppliers.create' => ['suppliers.write'],
        'suppliers.edit' => ['suppliers.write'],
        'procurement.create' => ['procurement.write'],
        'procurement.edit' => ['procurement.write'],
        'procurement.archive' => ['procurement.write'],
        'procurement.verify_invoice' => ['procurement.write'],
        'procurement.receive' => ['procurement.write'],
        'procurement.return' => ['procurement.write'],
        'stock.transfer_create' => ['stock.write'],
        'stock.transfer_post' => ['stock.write'],
        'stock.transfer_cancel' => ['stock.write'],
        'stock.location_create' => ['stock.write'],
        'stock.location_edit' => ['stock.write'],
        'stock.reverse' => ['stock.write'],
        'laboratory.edit' => ['laboratory.write'],
        'laboratory.archive' => ['laboratory.write'],
        'payments.create' => ['payments.write'],
        'payments.edit' => ['payments.write'],
        'payments.record' => ['payments.write'],
        'accounting.create' => ['accounting.write'],
        'accounting.edit' => ['accounting.write'],
        'accounting.post' => ['accounting.write'],
        'fiscal.create' => ['fiscal.write'],
        'fiscal.edit' => ['fiscal.write'],
        'fiscal.finalize' => ['fiscal.write'],
        'compliance.create' => ['compliance.write'],
        'compliance.edit' => ['compliance.write'],
        'reminders.create' => ['reminders.write'],
        'reminders.edit' => ['reminders.write'],
        'reminders.archive' => ['reminders.write'],
        'followups.create' => ['followups.write'],
        'followups.edit' => ['followups.write'],
        'communications.create' => ['communications.manage'],
        'communications.edit' => ['communications.manage'],
        'communications.archive' => ['communications.manage'],
    ];


    /** Existing action keys that are newly checked on additional routes. */
    public const ROUTE_LEGACY_FALLBACK = [
        'customers.create' => ['customers.write'],
        'customers.edit' => ['customers.write'],
        'customers.archive' => ['customers.write'],
        'suppliers.create' => ['suppliers.write'],
        'suppliers.edit' => ['suppliers.write'],
        'procurement.create' => ['procurement.write'],
        'procurement.edit' => ['procurement.write'],
        'procurement.archive' => ['procurement.write'],
        'laboratory.edit' => ['laboratory.write'],
        'laboratory.archive' => ['laboratory.write'],
        'communications.edit' => ['communications.manage'],
        'communications.archive' => ['communications.send'],
    ];

    public const FINANCIAL_LEGACY = [
        'financial.cost' => ['products.read', 'products.write', 'stock.read', 'stock.write', 'orders.read', 'orders.write', 'orders.fulfil', 'sales.reverse', 'suppliers.read', 'suppliers.write', 'procurement.read', 'procurement.write', 'reports.advanced', 'laboratory.read', 'laboratory.write', 'laboratory.deliver'],
        'financial.margin' => ['reports.advanced'],
        'financial.turnover' => ['reports.read', 'reports.advanced'],
        'financial.accounting' => ['accounting.read', 'accounting.write', 'accounting.export', 'fiscal.read', 'fiscal.write', 'fiscal.submit', 'compliance.read', 'compliance.write', 'procurement.write', 'procurement.read', 'suppliers.read', 'suppliers.write'],
    ];

    public static function presets(): array
    {
        return self::operatorPresets() + self::legacyPresets();
    }

    /** Defaults for new operators. Existing roles and overrides are not rewritten. */
    public static function operatorPresets(): array
    {
        $common = ['shop.view', 'operations.read', 'notices.read', 'support.read', 'support.create', 'support.reply'];
        $customer = ['customers.read', 'customers.write', 'customers.create', 'customers.edit'];
        $sales = ['products.read', 'stock.read', 'orders.read', 'orders.write', 'orders.create', 'orders.edit', 'orders.print'];
        $warehouse = ['products.read', 'stock.read', 'stock.write', 'stock.create', 'stock.edit', 'stock.print', 'stock.transfer_create', 'stock.transfer_post', 'stock.location_create', 'stock.location_edit', 'suppliers.read', 'procurement.read', 'procurement.write', 'procurement.receive'];
        $lab = ['laboratory.read', 'laboratory.write', 'laboratory.edit'];
        $cashier = ['customers.read', 'products.read', 'orders.read', 'orders.print', 'payments.read', 'payments.write', 'payments.create', 'payments.edit', 'payments.record', 'payments.print'];
        $accounting = ['financial.accounting', 'financial.cost', 'financial.margin', 'financial.turnover', 'accounting.read', 'accounting.write', 'accounting.create', 'accounting.edit', 'accounting.post', 'accounting.export', 'fiscal.read', 'fiscal.write', 'fiscal.create', 'fiscal.edit', 'fiscal.finalize', 'fiscal.submit', 'compliance.read', 'compliance.write', 'compliance.create', 'compliance.edit', 'reports.read', 'reports.advanced', 'reports.export'];
        $optometry = ['optical.read', 'optical.write', 'optical.create', 'optical.edit', 'optical.finalize', 'optical.print', 'agenda.read', 'agenda.write', 'agenda.create', 'agenda.edit', 'reminders.read'];
        $manager = [...$common, ...$customer, ...$sales, ...$warehouse, ...$lab, 'agenda.read', 'agenda.write', 'agenda.create', 'agenda.edit', 'files.read', 'payments.read', 'reminders.read', 'followups.read', 'communications.read', 'reports.read', 'audit.read'];

        return [
            'operator_administrator' => array_values(array_unique([...$manager, ...$accounting, ...$cashier, ...$optometry, 'employees.read', 'employees.manage', 'audit.export', 'support.manage'])),
            'operator_accounting' => [...$common, ...$accounting],
            'operator_manager' => array_values(array_unique($manager)),
            'operator_optometrist' => [...$common, ...$customer, ...$optometry],
            'operator_sales' => [...$common, ...$customer, ...$sales],
            'operator_cashier' => [...$common, ...$cashier],
            'operator_warehouse' => [...$common, ...$warehouse],
            'operator_laboratory' => [...$common, ...$lab],
        ];
    }

    /** On legacy memberships only, existing base permissions keep their previous meaning. */
    public static function inferredLegacyPermissions(array $effective, array $overrides): array
    {
        foreach (self::FINANCIAL_LEGACY + self::GRANULAR as $key => $sources) {
            if (array_key_exists($key, $overrides) || in_array($key, $effective, true)) {
                continue;
            }
            // When the existing key was already a real permission, never infer
            // it for the whole catalog (only the previously unguarded route can fall back).
            if (isset(self::ROUTE_LEGACY_FALLBACK[$key])) {
                continue;
            }
            if (array_intersect($sources, $effective)) {
                $effective[] = $key;
            }
        }

        return $effective;
    }

    public static function installOperatorPresets(): void
    {
        $owner = Role::where('name', 'owner')->firstOrFail();
        $platform = Role::where('name', 'system_admin')->firstOrFail();
        $platformCodes = $platform->permissions()->pluck('name')->all();
        foreach (self::GRANULAR + self::FINANCIAL_LEGACY as $key => $sources) {
            $permission = Permission::firstOrCreate(['name' => $key]);
            $owner->permissions()->syncWithoutDetaching([$permission->id]);
            if (array_intersect(array_map(fn ($source) => 'shops.'.$source, $sources), $platformCodes)) {
                $scoped = Permission::firstOrCreate(['name' => 'shops.'.$key]);
                $platform->permissions()->syncWithoutDetaching([$scoped->id]);
            }
        }

        foreach (self::operatorPresets() as $key => $permissions) {
            if ($key === 'operator_administrator') {
                // Shop Administrator can grant the store capabilities held
                // by current users, but never owns another shop or gains
                // platform authority. Owner-only record protections still
                // use the distinct owner role.
                $permissions = $owner->permissions()->where('permissions.name', 'not like', 'shops.%')
                    ->where('permissions.name', 'not like', 'platform.%')->pluck('permissions.name')->all();
            }
            $role = Role::firstOrCreate(['name' => $key]);
            $ids = Permission::whereIn('name', $permissions)->pluck('id');
            if ($ids->count() !== count(array_unique($permissions))) {
                throw new \LogicException('Unknown operator permission in preset: '.$key);
            }
            $role->permissions()->sync($ids);
        }
    }

    public static function install(): void
    {
        foreach (self::additions() as $name) {
            $p = Permission::firstOrCreate(['name' => $name]);
            Role::where('name', 'owner')->firstOrFail()->permissions()->syncWithoutDetaching([$p->id]);
            $admin = Permission::firstOrCreate(['name' => 'shops.'.$name]);
            Role::where('name', 'system_admin')->firstOrFail()->permissions()->syncWithoutDetaching([$admin->id]);
        }
        // Preserve previously configured custom roles when adding finer operation checks.
        foreach (Role::whereNotIn('name', ['owner', 'system_admin'])->get() as $role) {
            $existing = $role->permissions()->pluck('name')->all();
            foreach (self::MODULES as $module) {
                $suffixes = in_array($module.'.write', $existing) ? ['create', 'edit', 'archive'] : [];
                foreach ($suffixes as $suffix) {
                    $role->permissions()->syncWithoutDetaching([Permission::where('name', "$module.$suffix")->value('id')]);
                }
            }
        }
        foreach (self::legacyPresets() as $name => $permissions) {
            $role = Role::firstOrCreate(['name' => $name]);
            $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));
        }
    }
}
