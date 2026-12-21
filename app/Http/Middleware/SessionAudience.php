<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Cookies ignore ports: the admin and shop must never share a login cookie. */
class SessionAudience
{
    public function handle(Request $request, Closure $next)
    {
        $original = config('session.cookie');
        $admin = $request->is('api/v1/admin/*');
        if ($admin) {
            config(['session.cookie' => $original.'_admin']);
        }
        app('session')->driver()->setName(config('session.cookie'));

        $shopApi = ! $admin && $request->is('api/v1/*');
        $read = $request->isMethod('GET') || $request->isMethod('HEAD');
        $hasCookie = $request->cookies->has($original);
        $operatorContext = $hasCookie && $request->headers->has('X-Operator-Context');
        $rotatesSession = $request->is(
            'api/v1/auth/login', 'api/v1/auth/register', 'api/v1/auth/logout',
            'api/v1/auth/password', 'api/v1/auth/vista/finish',
            'api/v1/auth/operators/trust', 'api/v1/auth/operators/switch', 'api/v1/auth/operators/pin'
        );

        try {
            $response = $next($request);
            // A background response can finish after another tab rotated the
            // shop cookie. Passive reads and trusted work requests must not
            // reinstall an older identifier; they still refresh server state.
            // New CSRF sessions, verification links and successful auth
            // rotations keep their normal cookie behaviour.
            $readWithoutCookie = $read && ! $request->is('api/v1/auth/verify-email/*')
                && ($request->is('api/v1/auth/me') || (
                    $hasCookie && (! $request->is('api/v1/auth/csrf') || $operatorContext)
                ));
            $contextMutationWithoutCookie = ! $read && $operatorContext && ! $rotatesSession;
            $failedRotationWithoutCookie = $hasCookie && $rotatesSession && $response->getStatusCode() >= 400;
            if ($shopApi && ($readWithoutCookie || $contextMutationWithoutCookie || $failedRotationWithoutCookie)) {
                foreach ($response->headers->getCookies() as $cookie) {
                    if ($cookie->getName() === $original) {
                        $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
                    }
                }
            }

            return $response;
        } finally {
            config(['session.cookie' => $original]);
            app('session')->driver()->setName($original);
        }
    }
}
