<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use LumoAuth\Error\LumoAuthConfigError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Error\LumoAuthTokenError;
use LumoAuth\Laravel\Auth\LumoAuthUser;
use LumoAuth\Laravel\Http\VerifiedRequest;
use LumoAuth\Resource\AccessTokenCheck;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `lumoauth.auth` for an API: the request must carry a LumoAuth
 * access token for this API (`Authorization: Bearer …`, or `Authorization: DPoP …`
 * with a `DPoP` proof for a DPoP-bound token).
 *
 * Every token is verified locally: the signature against the organization's keys
 * (kept in Laravel's cache), `typ` `at+jwt`, the issuer, `aud` = `lumoauth.audience`,
 * the expiry, and the DPoP proof of a bound token. The audience is required: without
 * `LUMOAUTH_AUDIENCE` the middleware throws LumoAuthConfigError when it is created.
 *
 *     Route::middleware('lumoauth.auth')->group(function () {
 *         Route::get('/me', fn (Request $r) => ['sub' => $r->user()->sub()]);
 *         Route::post('/orders', …)->middleware('lumoauth.auth:orders:write');
 *     });
 *
 * - No token: 401 with `WWW-Authenticate: Bearer realm="api"` (RFC 6750).
 * - A refused token: 401 with `error="invalid_token"` (the `DPoP` scheme for a bound
 *   token). The answer never says which check failed. The cause is logged at debug level.
 * - A scope is missing (`lumoauth.required_scopes`, or the scopes after
 *   `lumoauth.auth:`): 403 with `error="insufficient_scope"` and the scope list.
 * - The keys cannot be read: 503 `temporarily_unavailable`, and the cause is logged.
 * - Otherwise `$request->user()` is a LumoAuthUser (also on the `lumoauth` guard),
 *   built from the verified claims of the token. `$request->user('admin')` stays the
 *   user of the guard `admin`.
 *
 * The middleware may run on a group and again on a route of the group, as above: the
 * token and its DPoP proof are checked once per request, and the scopes each time.
 *
 * Nothing redirects to a login page, and Laravel's exception handler is not involved.
 */
final class AuthenticateBearerToken
{
    public function __construct(
        private readonly AccessTokenCheck $check,
        private readonly ?AuthFactory $auth = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** @param string ...$scopes scopes that this route requires, next to `lumoauth.required_scopes` */
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $authorization = $request->headers->get('Authorization');
        try {
            $claims = VerifiedRequest::claims($this->check, $request);
        } catch (LumoAuthConfigError $e) {
            throw $e;
        } catch (LumoAuthError $e) {
            $refusal = $this->check->refusal($e);
            if ($refusal['status'] === 503) {
                $this->logger?->warning('An access token could not be checked: ' . $e->getMessage(), ['exception' => $e]);
            } elseif ($e->errorCode !== 'TOKEN_MISSING') {
                $this->logger?->debug('An access token was refused: ' . $e->errorCode . ' ' . $e->getMessage());
            }

            return new JsonResponse($refusal['body'], $refusal['status'], $refusal['headers']);
        }
        if ($scopes !== [] && $claims->missingScopes(array_values($scopes)) !== []) {
            $text = 'The access token lacks a required scope.';
            $scheme = AccessTokenCheck::credential($authorization)[0];
            $header = AccessTokenCheck::challenge('insufficient_scope', $text, scheme: $scheme) . ', scope="' . addcslashes(implode(' ', $scopes), '"\\') . '"';

            return new JsonResponse(['error' => 'insufficient_scope', 'error_description' => $text], 403, ['WWW-Authenticate' => $header, 'Cache-Control' => 'no-store']);
        }

        [, $token] = AccessTokenCheck::credential($authorization);
        $user = new LumoAuthUser($claims, $token);
        // Another guard has its own user: `$request->user('admin')` is never the caller of this token.
        $request->setUserResolver(fn (?string $guard = null): mixed => $guard === null || $guard === 'lumoauth' ? $user : $this->auth?->guard($guard)->user());
        if ($this->auth !== null) {
            $guard = $this->auth->guard('lumoauth');
            if (method_exists($guard, 'setUser')) {
                $guard->setUser($user);
            }
        }

        return $next($request);
    }

    /**
     * The scheme and the token of the `Authorization` header: `Bearer` or `DPoP` (RFC 9449 section 7.1).
     *
     * @return array{0: string, 1: ?string}
     */
    public static function credential(Request $request): array
    {
        return AccessTokenCheck::credential($request->headers->get('Authorization'));
    }
}
