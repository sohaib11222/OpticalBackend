<?php

namespace App\Services;

use App\Models\OperatorWorkstation;
use App\Models\ShopMembership;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class OperatorAccess
{
    public const DUMMY_PASSWORD_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    public const PIN_PATTERN = '/\A[0-9]{6,10}\z/D';

    public static function code(int $shopId): string
    {
        return 'SHOP-'.$shopId;
    }

    public static function shopId(string $code): ?int
    {
        return preg_match('/\ASHOP-([1-9][0-9]{0,14})\z/D', strtoupper($code), $matches)
            ? (int) $matches[1] : null;
    }

    public static function normalizeUsername(string $s): string
    {
        return strtolower(trim($s));
    }

    public static function normalizeEmployeeFields(Request $r): void
    {
        if ($r->has('username') && is_string($r->input('username'))) {
            $r->merge(['username' => self::normalizeUsername($r->input('username'))]);
        }
    }

    public static function employeeRules(int $shopId, ?int $membershipId): array
    {
        $unique = Rule::unique('shop_memberships', 'operator_username')->where('shop_id', $shopId);
        if ($membershipId) {
            $unique->ignore($membershipId);
        }

        return [
            'first_name' => ['required_with:last_name,username', 'nullable', 'string', 'max:75'],
            'last_name' => ['required_with:first_name,username', 'nullable', 'string', 'max:75'],
            'username' => ['required_with:first_name,last_name', 'nullable', 'string', 'min:3', 'max:64', 'regex:/\A[a-z0-9][a-z0-9._-]+\z/D', $unique],
        ];
    }

    public static function fullName(array $fields): string
    {
        return isset($fields['first_name'], $fields['last_name']) ? trim($fields['first_name'].' '.$fields['last_name']) : $fields['name'];
    }

    public static function employeeHasIdentity(array $fields): bool
    {
        return isset($fields['first_name'], $fields['last_name'], $fields['username']);
    }

    public static function passwordMatches(string $value, ?string $hash): bool
    {
        if (strlen($value) > 72 || str_contains($value, "\0")) {
            return false;
        }

        return Hash::check($value, $hash ?? self::DUMMY_PASSWORD_HASH);
    }

    public static function pinMaterial(string $pin): string
    {
        // The application's secret keeps a database-only disclosure from revealing low-entropy PINs.
        $key = config('app.key');
        abort_unless(is_string($key) && strlen($key) >= 32, 503, 'PIN switching is unavailable.');

        return hash_hmac('sha256', "optical/operator-pin/v1\0".$pin, $key);
    }

    public static function pinHash(string $pin): string
    {
        return Hash::make(self::pinMaterial($pin));
    }

    public static function passwordRequired(ShopMembership $membership): bool
    {
        if (in_array($membership->role->name, ['owner', 'operator_administrator'], true)) {
            return true;
        }

        foreach ($membership->effectivePermissions() as $permission) {
            if (in_array($permission, ['employees.manage', 'shop.update', 'financial.accounting', 'financial.cost', 'financial.margin', 'financial.turnover', 'accounting.write', 'fiscal.submit', 'compliance.write', 'payments.reverse', 'sales.reverse', 'integrations.write', 'integrations.publish'], true)) {
                return true;
            }
        }

        return false;
    }

    public static function workstation(Request $r): ?OperatorWorkstation
    {
        $id = $r->session()->get('operator_workstation_id');

        return is_string($id)
            ? OperatorWorkstation::with(['approver.user', 'approver.shop', 'approver.role.permissions'])->find($id)
            : null;
    }

    public static function retiredSession(Request $r): bool
    {
        return OperatorWorkstation::where('retired_session_digest', hash('sha256', $r->session()->getId()))->exists();
    }

    public static function workstationValid(Request $r, ?OperatorWorkstation $station): bool
    {
        if (! $station || $station->revoked_at || ! $station->expires_at->isFuture()
            || $station->generation !== (int) $r->session()->get('operator_workstation_generation')
            || (int) $station->shop_id !== (int) $r->session()->get('shop_id')) {
            return false;
        }

        $m = $station->approver;

        return $m && (int) $m->shop_id === (int) $station->shop_id && $m->shop->status === 'active'
            && $m->user->status === 'active' && $m->user->canUseVerifiedFeatures()
            && $m->version === $station->approver_membership_version
            && $m->user->auth_version === $station->approver_auth_version
            && $m->can('employees.manage');
    }

    public static function bind(Request $r, OperatorWorkstation $station): void
    {
        $r->session()->put([
            'operator_workstation_id' => $station->id,
            'operator_workstation_generation' => $station->generation,
            'operator_trusted_until' => $station->expires_at->toIso8601String(),
            'operator_context' => Str::random(40),
        ]);
    }
}

