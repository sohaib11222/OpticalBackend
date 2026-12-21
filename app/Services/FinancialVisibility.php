<?php

namespace App\Services;

use App\Tenancy\TenantContext;
use WeakMap;

/** Extra data boundaries on top of the permissions for each business operation. */
final class FinancialVisibility
{
    public const COST = 'financial.cost';

    public const MARGIN = 'financial.margin';

    public const TURNOVER = 'financial.turnover';

    public const ACCOUNTING = 'financial.accounting';

    public static function can(string $permission): bool
    {
        $membership = app(TenantContext::class)->current();
        if (! $membership) {
            return false;
        }

        // Cache only for the validated, request-local membership instance. Lists
        // and nested relations can serialize hundreds of models in one request.
        static $checked;
        $checked ??= new WeakMap;
        $permissions = $checked[$membership] ?? [];
        if (! array_key_exists($permission, $permissions)) {
            $permissions[$permission] = $membership->can($permission);
            $checked[$membership] = $permissions;
        }

        return $permissions[$permission];
    }

    public static function require(string $permission): void
    {
        abort_unless(self::can($permission), 403, 'This financial data is not included in your permissions.');
    }

    public static function canSeeProfitability(): bool
    {
        // Revenue, cost, and gross profit can be inferred if any two are disclosed.
        return self::can(self::TURNOVER) && self::can(self::COST) && self::can(self::MARGIN);
    }
}
