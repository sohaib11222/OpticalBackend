<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\PasswordChangeWithCodeRequest;
use App\Http\Requests\Auth\PasswordRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\SessionResource;
use App\Models\AccountPasswordChangeCode;
use App\Models\OperatorWorkstation;
use App\Models\Role;
use App\Models\Shop;
use App\Models\ShopMembership;
use App\Models\User;
use App\Notifications\VerifyPasswordChangeCode;
use App\Services\Audit;
use App\Services\EmailVerification;
use App\Services\OperatorAccess;
use App\Services\Sessions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private function kind(Request $r): string
    {
        return $r->is('api/v1/admin/*') ? 'admin' : 'shop';
    }

    private function establish(Request $r, User $u, ?int $shopId = null): void
    {
        if ($r->session()->has('operator_workstation_id')) {
            $this->revokeWorkstation($r);
            $r->session()->invalidate();
        }
        Auth::guard('web')->login($u);
        $r->session()->regenerate();
        $r->session()->put(['auth_version' => $u->auth_version, 'authenticated_at' => now()->timestamp, 'shop_id' => $shopId ?? $u->memberships()->where('status', 'active')->value('shop_id')]);
    }

    public function register(RegisterRequest $r)
    {
        abort_if($r->user(), 409, 'Sign out before creating another account.');
        $u = DB::transaction(function () use ($r) {
            $u = User::create($r->safe()->only(['name', 'email', 'password']));
            $shop = new Shop(['name' => $r->validated('shop_name'), ...$r->safe()->only(Shop::BUSINESS_FIELDS)]);
            $shop->status = config('optical.registration_requires_approval') ? 'pending' : 'active';
            $shop->save();
            ShopMembership::create(['shop_id' => $shop->id, 'user_id' => $u->id, 'role_id' => Role::where('name', 'owner')->firstOrFail()->id]);
            Audit::record('account.registered', $shop->id, $u->id);
            $u->sendEmailVerificationNotification();

            return $u;
        });
        $u->refresh();
        $this->establish($r, $u);

        return (new SessionResource($u))->response()->setStatusCode(201);
    }

    public function login(LoginRequest $r)
    {
        $membership = null;
        if ($r->validated('username') !== null) {
            $shopId = OperatorAccess::shopId($r->validated('store_code'));
            $membership = ShopMembership::where('shop_id', $shopId)
                ->where('operator_username', $r->validated('username'))->where('status', 'active')
                ->whereHas('shop', fn ($q) => $q->whereIn('status', ['active', 'pending']))
                ->with('user')->first();
            $u = $membership?->user;
        } else {
            $u = User::where('email', $r->validated('email'))->first();
        }
        // Always perform an expensive hash check; no role, existence or suspension disclosure.
        $hash = $u?->password ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
        $matches = OperatorAccess::passwordMatches($r->validated('password'), $hash);
        if (! $u || ! $matches || $u->account_type !== $this->kind($r) || $u->status !== 'active') {
            throw ValidationException::withMessages(['email' => ['The credentials are invalid or the account is unavailable.']]);
        }
        if ($u->account_type === 'shop' && ! $u->memberships()->where('status', 'active')->whereHas('shop', fn ($q) => $q->whereIn('status', ['active', 'pending']))->exists()) {
            throw ValidationException::withMessages(['email' => ['The credentials are invalid or the account is unavailable.']]);
        }
        $this->establish($r, $u, $membership?->shop_id);
        Audit::record('account.login', $membership?->shop_id, $u->id);

        return new SessionResource($u);
    }

    public function me(Request $r)
    {
        return new SessionResource($r->user());
    }

    public function logout(Request $r)
    {
        Audit::record('account.logout', null, $r->user()->id);
        $this->revokeWorkstation($r);
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->noContent();
    }

    private function revokeWorkstation(Request $r): void
    {
        if ($r->session()->has('operator_workstation_id')) {
            OperatorWorkstation::whereKey($r->session()->get('operator_workstation_id'))
                ->where('generation', $r->session()->get('operator_workstation_generation'))
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
        }
    }

    public function forgot(Request $r)
    {
        $data = $r->validate(['email' => 'required|email:rfc|max:254']);
        $email = strtolower(trim($data['email']));
        if (User::where('email', $email)->where('account_type', $this->kind($r))->exists()) {
            Password::sendResetLink(['email' => $email]);
        }

        return response()->json(['message' => 'If this account exists, a password reset link will be sent.']);
    }

    public function reset(PasswordRequest $r)
    {
        $d = $r->validated();
        $d['email'] = strtolower(trim($d['email']));
        if (! User::where('email', $d['email'])->where('account_type', $this->kind($r))->exists()) {
            throw ValidationException::withMessages(['email' => ['This reset link is invalid or expired.']]);
        }
        $status = Password::reset($d, function (User $u, string $password) {
            DB::transaction(function () use ($u, $password) {
                $u->password = $password;
                $u->save();
                $u->memberships()->update(['operator_pin_hash' => null]);
                Sessions::revoke($u);
                Audit::record('account.password_reset', null, $u->id);
            });
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => ['This reset link is invalid or expired.']]);
        }

        return response()->json(['message' => 'Password reset. Sign in with your new password.']);
    }

    public function sendPasswordChangeCode(Request $r)
    {
        $u = $r->user();
        $sessionHash = hash('sha256', $r->session()->getId());
        $resendSeconds = max(30, (int) config('optical.password_change_code_resend_seconds', 60));
        $minutes = max(5, (int) config('optical.password_change_code_minutes', 15));
        $code = (string) random_int(10_000_000, 99_999_999);
        $record = DB::transaction(function () use ($u, $sessionHash, $resendSeconds, $minutes, $code) {
            // Lock the account so two browser requests cannot issue two valid
            // codes within the same resend window.
            User::whereKey($u->id)->lockForUpdate()->firstOrFail();
            $recent = AccountPasswordChangeCode::where('user_id', $u->id)
                ->latest('id')
                ->first();
            if ($recent && $recent->created_at->greaterThan(now()->subSeconds($resendSeconds))) {
                abort(429, 'Please wait before requesting another verification code.');
            }
            AccountPasswordChangeCode::where('user_id', $u->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]);

            return AccountPasswordChangeCode::create([
                'user_id' => $u->id,
                'session_hash' => $sessionHash,
                'code_hash' => Hash::make($code),
                'expires_at' => now()->addMinutes($minutes),
            ]);
        });

        try {
            // Do not queue this notification: the endpoint must not tell a
            // user that a code was sent if SMTP rejected it.
            $u->notify(new VerifyPasswordChangeCode($code, $minutes));
        } catch (\Throwable $exception) {
            $record->forceFill(['used_at' => now()])->save();
            report($exception);

            throw ValidationException::withMessages(['email' => ['The verification code could not be sent. Check the email service configuration and try again.']]);
        }
        Audit::record('account.password_change_code_sent', null, $u->id);

        return response()->json(['data' => [
            'email' => $u->email,
            'expires_at' => $record->expires_at->toIso8601String(),
            'resend_after_seconds' => $resendSeconds,
        ]]);
    }

    public function verifyPasswordChangeCode(Request $r)
    {
        $data = $r->validate(['code' => ['required', 'string', 'regex:/^\\d{8}$/']]);
        $u = $r->user();
        $maxAttempts = max(1, (int) config('optical.password_change_code_attempts', 5));
        $result = DB::transaction(function () use ($u, $data, $maxAttempts) {
            $record = AccountPasswordChangeCode::where('user_id', $u->id)
                ->whereNull('used_at')
                ->latest('id')
                ->lockForUpdate()
                ->first();
            if (! $record || $record->expires_at->isPast()) {
                if ($record) {
                    $record->forceFill(['used_at' => now()])->save();
                }
                return null;
            }
            if (! Hash::check($data['code'], $record->code_hash)) {
                $record->increment('attempts');
                if ($record->fresh()->attempts >= $maxAttempts) {
                    $record->forceFill(['used_at' => now()])->save();
                }
                return null;
            }
            $record->forceFill(['verified_at' => now()])->save();

            return $record;
        });
        if (! $result) {
            throw ValidationException::withMessages(['code' => ['This verification code is invalid or expired. Request a new code.']]);
        }
        $record = $result;
        Audit::record('account.password_change_code_verified', null, $u->id);

        return response()->json(['data' => ['verified' => true, 'expires_at' => $record->expires_at->toIso8601String()]]);
    }

    public function changePassword(PasswordChangeWithCodeRequest $r)
    {
        $u = $r->user();
        DB::transaction(function () use ($r, $u) {
            $code = AccountPasswordChangeCode::where('user_id', $u->id)
                ->whereNotNull('verified_at')
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->latest('verified_at')
                ->lockForUpdate()
                ->first();
            if (! $code) {
                throw ValidationException::withMessages(['code' => ['Verify the code sent to your registered email before changing the password.']]);
            }
            $u->password = $r->validated('password');
            $u->save();
            $code->forceFill(['used_at' => now()])->save();
            $u->memberships()->update(['operator_pin_hash' => null]);
            Sessions::revoke($u);
            Audit::record('account.password_changed', null, $u->id);
        });

        return $this->logout($r);
    }

    public function resend(Request $r)
    {
        if ($r->user()->account_type === 'admin') {
            return response()->json(['message' => 'Email verification is not required for platform administrators.']);
        }
        if (! $r->user()->hasVerifiedEmail()) {
            $r->user()->sendEmailVerificationNotification();
        }

        return response()->json(['message' => EmailVerification::required() ? 'Verification email requested. Check your inbox.' : 'Email verification is disabled for development.']);
    }

    public function verify(Request $r, string $id, string $hash)
    {
        $u = User::findOrFail($id);
        abort_unless(hash_equals(sha1($u->getEmailForVerification()), $hash), 403, 'Invalid verification link.');
        if (! $u->hasVerifiedEmail()) {
            $u->markEmailAsVerified();
            Audit::record('account.email_verified', null, $u->id);
        }

        return response()->json(['message' => 'Email verified. You can continue to your account.']);
    }
}
