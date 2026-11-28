<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use LumoAuth\Error\LumoAuthAuthenticationError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Error\LumoAuthTokenError;
use LumoAuth\Laravel\Auth\LumoAuthUser;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\AccessTokenCheck;
use LumoAuth\Verify\DpopRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `lumoauth.auth` for an API: the request must carry a LumoAuth
 * access token (`Authorization: Bearer …`, or `Authorization: DPoP …` with a `DPoP`
 * proof for a DPoP-bound token).
 *
 * With `lumoauth.audience` (your API's identifier) the token is verified locally:
 * signature against the organization's keys (cached in Laravel's cache), `at+jwt`,
 * issuer, `aud` = the audience, expiry, and the DPoP proof of a bound token. Without
 * it LumoAuth's userinfo endpoint checks the token, which also accepts tokens for
 * another API.
 *
 *     Route::middleware('lumoauth.auth')->group(function () {
 *         Route::get('/me', fn (Request $r) => ['sub' => $r->user()->sub()]);
 *         Route::put('/documents/{id}', …)->middleware('lumoauth.permission:documents.edit');
 *     });
 *
 * - No token: 401 with `WWW-Authenticate: Bearer realm="api"` (RFC 6750).
 * - A refused token, or one for another API when `lumoauth.audience` is set: 401 with
 *   `WWW-Authenticate: Bearer realm="api", error="invalid_token", …` (`DPoP …` for a
 *   DPoP refusal). The detail of the refusal is logged at debug level, never answered.
 * - LumoAuth or its keys cannot be reached: 503 `temporarily_unavailable`, and the cause is logged.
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
        ?AccessTokenCheck $check = null,
    ) {
        $this->check = $check ?? new AccessTokenCheck($lumo, $audience);
    }

    public function handle(Request $request, Closure $next): Response
    {
        [$scheme, $token] = self::credential($request);
        if ($token === null) {
            return self::refusal(null, 'A bearer access token is required.');
        }
        try {
            $dpop = $this->check->verifiesLocally() ? new DpopRequest($request->getMethod(), $request->fullUrl(), $request->headers->get('DPoP'), $scheme) : null;
            $user = new LumoAuthUser($this->check->check($token, $dpop));
        } catch (LumoAuthTokenError $e) {
            if ($e->errorCode !== 'TOKEN_KEYS_UNAVAILABLE') {
                $this->logger?->debug('A bearer access token was refused: ' . $e->errorCode . ' ' . $e->getMessage());

                return self::refusal($e->oauthError, AccessTokenCheck::refusalText($e), $e->scheme);
            }
            $this->logger?->warning('A bearer access token could not be checked: ' . $e->getMessage(), ['exception' => $e]);

            return new JsonResponse(['error' => 'temporarily_unavailable', 'error_description' => 'The access token cannot be checked right now.'], 503, ['Cache-Control' => 'no-store']);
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

    /**
     * The scheme and the token of the `Authorization` header: `Bearer` or `DPoP` (RFC 9449 section 7.1).
     *
     * @return array{0: string, 1: ?string}
     */
    public static function credential(Request $request): array
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (preg_match('/\A(Bearer|DPoP) +(\S+)\s*\z/i', $header, $m) !== 1) {
            return ['Bearer', null];
        }

        return [strcasecmp($m[1], 'DPoP') === 0 ? 'DPoP' : 'Bearer', $m[2]];
    }

    private static function refusal(?string $error, string $description, string $scheme = 'Bearer'): JsonResponse
    {
        return new JsonResponse(
            ['error' => $error ?? 'unauthorized', 'error_description' => $description],
            401,
            ['WWW-Authenticate' => AccessTokenCheck::challenge($error, $error === null ? null : $description, scheme: $scheme), 'Cache-Control' => 'no-store'],
        );
    }
}
