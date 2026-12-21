<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\SessionResource;
use App\Models\OperatorWorkstation;
use App\Models\ShopMembership;
use App\Services\Audit;
use App\Services\Commerce\ShopLock;
use App\Services\OperatorAccess;
use App\Services\Sessions;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OperatorController extends Controller
{
    public function index(Request $r)
    {
        $context = app(TenantContext::class);
        $trusted = OperatorAccess::workstationValid($r, OperatorAccess::workstation($r));
        $rows = [];
        if ($trusted) {
            $search = $r->validate(['search' => 'nullable|string|max:120'])['search'] ?? '';
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%';
            $nameExpression = DB::getDriverName() === 'mysql'
                ? "CONCAT(operator_first_name, ' ', operator_last_name)"
                : "operator_first_name || ' ' || operator_last_name";
            $rows = ShopMembership::where('shop_id', $context->id())
                ->where('status', 'active')->where('user_id', '<>', $r->user()->id)
                ->whereHas('user', fn ($q) => $q->where('status', 'active')->where('account_type', 'shop'))
                ->when($search !== '', fn ($q) => $q->where(function ($q) use ($pattern, $nameExpression) {
                    $q->whereRaw("LOWER(operator_username) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereRaw("LOWER($nameExpression) LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('user', fn ($user) => $user->whereRaw("LOWER(name) LIKE ? ESCAPE '!'", [$pattern]));
                }))
                ->with(['user', 'role.permissions'])->orderBy('id')->get()
                ->filter(fn ($m) => $m->user->canUseVerifiedFeatures() && ($m->operator_pin_hash || OperatorAccess::passwordRequired($m)))
                ->take(100)->map(fn ($m) => [
                    'id' => $m->id,
                    'name' => $m->operatorName(),
                    'role' => $m->role->name,
                    'credential' => OperatorAccess::passwordRequired($m) ? 'password' : 'pin',
                ])->values();
        }

        return ['data' => [
            'employees' => $rows,
            'trusted_until' => $trusted ? $r->session()->get('operator_trusted_until') : null,
            'can_trust' => $context->membership()->can('employees.manage'),
            'store_code' => OperatorAccess::code($context->id()),
        ]];
    }

    public function trust(Request $r)
    {
        $r->validate(['password' => 'required|string|max:1024']);
        $context = app(TenantContext::class);
        $membership = $context->membership();
        abort_unless($membership->can('employees.manage'), 403);
        $this->confirm($r);
        $station = DB::transaction(function () use ($r, $membership, $context) {
            ShopLock::acquire();
            if ($r->session()->has('operator_workstation_id')) {
                $this->revokeCurrent($r);
            }
            // Expired rows need not persist; audit events retain the station reference.
            OperatorWorkstation::where('shop_id', $context->id())->where('expires_at', '<=', now()->subMinutes(max(1440, (int) config('session.lifetime'))))->delete();
            $station = OperatorWorkstation::create([
                'id' => Str::uuid()->toString(), 'shop_id' => $context->id(),
                'approver_membership_id' => $membership->id, 'approver_membership_version' => $membership->version,
                'approver_auth_version' => $r->user()->auth_version, 'expires_at' => now()->addHours(8),
                'retired_session_digest' => hash('sha256', $r->session()->getId()),
            ]);
            Audit::record('operator.workstation_trusted', $context->id(), $r->user()->id, 'operator_workstation');

            return $station->refresh();
        });
        $r->session()->regenerate(true);
        OperatorAccess::bind($r, $station);

        return new SessionResource($r->user());
    }

    public function switch(Request $r)
    {
        $d = $r->validate(['id' => 'required|integer|min:1', 'credential' => 'required|string|max:1024']);
        $context = app(TenantContext::class);
        $actor = $r->user();
        $station = OperatorAccess::workstation($r);
        abort_unless(OperatorAccess::workstationValid($r, $station), 403, 'Authorize this workstation before switching operators.');
        $key = 'operator-switch:'.$context->id().':'.$d['id'];
        if (RateLimiter::hit($key, 300) > 5) {
            abort(429, 'Too many attempts. Try again shortly.', ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        $target = DB::transaction(function () use ($r, $context, $actor, $d, $station) {
            ShopLock::acquire();
            $station->refresh();
            abort_unless(OperatorAccess::workstationValid($r, $station), 409, 'The operator session has changed. Refresh before continuing.');
            $current = ShopMembership::where('shop_id', $context->id())->where('user_id', $actor->id)
                ->where('status', 'active')->with('user')->first();
            abort_unless($current && $current->user->status === 'active'
                && $current->user->auth_version === (int) $r->session()->get('auth_version'), 401);
            $target = ShopMembership::where('shop_id', $context->id())
                ->where('status', 'active')->whereKey($d['id'])->with(['user', 'role.permissions'])->first();
            $validTarget = $target && $target->user_id !== $actor->id && $target->user->status === 'active'
                && $target->user->account_type === 'shop' && $target->user->canUseVerifiedFeatures();
            $privileged = $validTarget && OperatorAccess::passwordRequired($target);
            if ($privileged) {
                $verified = OperatorAccess::passwordMatches($d['credential'], $target->user->password);
            } else {
                $pin = preg_match(OperatorAccess::PIN_PATTERN, $d['credential']) ? $d['credential'] : null;
                $hash = $validTarget ? $target->operator_pin_hash : null;
                $matches = Hash::check(OperatorAccess::pinMaterial($pin ?? '000000'), $hash ?? OperatorAccess::DUMMY_PASSWORD_HASH);
                $verified = $matches && $pin !== null && $hash !== null;
            }
            if (! $validTarget || ! $verified) {
                throw ValidationException::withMessages(['credential' => ['The credential is invalid or this operator is unavailable.']]);
            }

            $station->increment('generation');
            Audit::record('operator.switched', $context->id(), $actor->id, 'membership', $target->id, $target->operatorName());

            return $target;
        });

        RateLimiter::clear($key);
        $session = $r->session();
        Auth::guard('web')->logout();
        $session->invalidate();
        Auth::guard('web')->login($target->user);
        $session->regenerate(true);
        $session->put([
            'auth_version' => $target->user->auth_version,
            'authenticated_at' => now()->timestamp,
            'shop_id' => $context->id(),
        ]);
        OperatorAccess::bind($r, $station);

        return new SessionResource($target->user);
    }

    public function pin(Request $r)
    {
        $d = $r->validate([
            'password' => 'required|string|max:1024',
            'pin' => ['required', 'string', 'confirmed', 'regex:'.OperatorAccess::PIN_PATTERN],
        ]);
        $this->confirm($r);
        $m = app(TenantContext::class)->membership();
        $station = OperatorAccess::workstation($r);
        DB::transaction(function () use ($r, $d, $m, $station) {
            ShopLock::acquire();
            $m->forceFill(['operator_pin_hash' => OperatorAccess::pinHash($d['pin'])])->save();
            Sessions::revoke($r->user());

            // If another administrator authorized this station, keep only this active session.
            // A changed approver credential intentionally ends workstation trust.
            if ($station && (int) $station->approver_membership_id === (int) $m->id) {
                $station->forceFill(['revoked_at' => now()])->save();
                $r->session()->forget(['operator_workstation_id', 'operator_workstation_generation', 'operator_trusted_until', 'operator_context']);
            }
            Audit::record('operator.pin_changed', $m->shop_id, $r->user()->id, 'membership', $m->id);
        });
        $r->session()->regenerate(true);
        $r->session()->put('auth_version', $r->user()->auth_version);

        return new SessionResource($r->user());
    }

    public function endTrust(Request $r)
    {
        $this->revokeCurrent($r);
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->noContent();
    }

    private function revokeCurrent(Request $r): void
    {
        OperatorWorkstation::whereKey($r->session()->get('operator_workstation_id'))
            ->where('generation', $r->session()->get('operator_workstation_generation'))
            ->whereNull('revoked_at')->update(['revoked_at' => now()]);
    }

    private function confirm(Request $r): void
    {
        if (! OperatorAccess::passwordMatches((string) $r->input('password'), $r->user()->password)) {
            throw ValidationException::withMessages(['password' => ['The password is incorrect.']]);
        }
    }
}

