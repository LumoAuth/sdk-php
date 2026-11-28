<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use LumoAuth\Error\LumoAuthAuthenticationError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Laravel\Auth\LumoAuthUser;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\AccessTokenCheck;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `lumoauth.auth` for an API: the request must carry a LumoAuth
 * access token (`Authorization: Bearer …`).
 *
 *     Route::middleware('lumoauth.auth')->group(function () {
 *         Route::get('/me', fn (Request $r) => ['sub' => $r->user()->sub()]);
 *         Route::put('/documents/{id}', …)->middleware('lumoauth.permission:documents.edit');
 *     });
 *
 * - No token: 401 with `WWW-Authenticate: Bearer realm="api"` (RFC 6750).
 * - A token that LumoAuth refuses, or one for another API when `lumoauth.audience`
 *   is set: 401 with `WWW-Authenticate: Bearer realm="api", error="invalid_token", …`.
 * - LumoAuth cannot be reached: 503 `temporarily_unavailable`, and the cause is logged.
 * - Otherwise `$request->user()` is a LumoAuthUser (also on the `lumoauth` guard), whose
 *   `lumoauth_sub` the `lumoauth.permission` middleware reads.
 *
 * Nothing redirects to a login page, and Laravel's exception handler is not involved.
 */
final class AuthenticateBearerToken
{
    private readonly AccessTokenCheck $check;

    public function __construct(
        LumoAuth $lumo,
        ?string $audience = null,
        private readonly ?AuthFactory $auth = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->check = new AccessTokenCheck($lumo, $audience);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '') {
            return self::refusal(null, 'A bearer access token is required.');
        }
        try {
            $user = new LumoAuthUser($this->check->check($token));
        } catch (LumoAuthAuthenticationError $e) {
            return self::refusal('invalid_token', $e->getMessage() === 'The access token is for another API.' ? $e->getMessage() : 'The access token is not valid.');
        } catch (LumoAuthError $e) {
            $this->logger?->warning('A bearer access token could not be checked: ' . $e->getMessage(), ['exception' => $e]);

            return new JsonResponse(['error' => 'temporarily_unavailable', 'error_description' => 'The access token cannot be checked right now.'], 503, ['Cache-Control' => 'no-store']);
        }

        $request->setUserResolver(static fn () => $user);
        if ($this->auth !== null) {
            $guard = $this->auth->guard('lumoauth');
            if (method_exists($guard, 'setUser')) {
                $guard->setUser($user);
            }
        }

        return $next($request);
    }

    private static function refusal(?string $error, string $description): JsonResponse
    {
        return new JsonResponse(
            ['error' => $error ?? 'unauthorized', 'error_description' => $description],
            401,
            ['WWW-Authenticate' => AccessTokenCheck::challenge($error, $error === null ? null : $description), 'Cache-Control' => 'no-store'],
        );
    }
}
