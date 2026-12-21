<?php

namespace App\Http\Middleware;

use App\Services\OperatorAccess;
use App\Services\OperatorSessionFailure;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ValidSession
{
    public function handle(Request $r, Closure $next)
    {
        $u = $r->user();
        $cap = (int) config('optical.absolute_session_minutes');
        $authenticatedAt = (int) $r->session()->get('authenticated_at');
        $valid = $u && $u->status === 'active' && $r->session()->has('auth_version')
            && (int) $r->session()->get('auth_version') === $u->auth_version
            && $authenticatedAt > 0 && ($cap <= 0 || $authenticatedAt > now()->subMinutes($cap)->timestamp);
        $workstationExpired = $u && $u->account_type === 'shop' && (
            $r->session()->has('operator_workstation_id')
                ? ($valid && ! OperatorAccess::workstationValid($r, OperatorAccess::workstation($r)))
                : ($valid && OperatorAccess::retiredSession($r))
        );
        $valid = $valid && ! $workstationExpired;
        if (! $valid) {
            Auth::guard('web')->logout();
            $r->session()->invalidate();
            $r->session()->regenerateToken();
            if ($workstationExpired) {
                throw new OperatorSessionFailure(401, 'operator_workstation_expired', 'This workstation session has ended. Sign in again.');
            }
            abort(401, 'Your session has expired. Please sign in again.');
        }

        $context = $r->session()->get('operator_context');
        if ($u->account_type === 'shop' && ! $r->is('api/v1/auth/me')) {
            $presented = $r->header('X-Operator-Context');
            if ((is_string($context) || $presented !== null)
                && (! is_string($context) || ! is_string($presented) || ! hash_equals($context, $presented))) {
                throw new OperatorSessionFailure(409, 'operator_context_changed', 'The operator session changed. Refresh before continuing.');
            }
        }

        return $next($r);
    }

}
