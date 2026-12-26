<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Http;

use Illuminate\Http\Request;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Resource\AccessTokenCheck;
use LumoAuth\Verify\AccessTokenClaims;

/**
 * The verified claims of one request. The `lumoauth.auth` middleware may run more than
 * once for a request (on a group and on a route), next to the `lumoauth` guard. A DPoP
 * proof can be used once, so the claims of the first check are used again. A request
 * object whose method, address or credential changed is checked anew, and so is every
 * other request.
 *
 * @internal
 */
final class VerifiedRequest
{
    /** @var \WeakMap<Request, array{0: AccessTokenCheck, 1: list<?string>, 2: AccessTokenClaims}>|null */
    private static ?\WeakMap $verified = null;

    /** @throws LumoAuthError when the request is not accepted */
    public static function claims(AccessTokenCheck $check, Request $request): AccessTokenClaims
    {
        self::$verified ??= new \WeakMap();
        $input = [$request->getMethod(), $request->fullUrl(), $request->headers->get('Authorization'), $request->headers->get('DPoP')];
        [$by, $seen, $claims] = self::$verified[$request] ?? [null, null, null];
        if ($claims === null || $by !== $check || $seen !== $input) {
            $claims = $check->authenticate(...$input);
            self::$verified[$request] = [$check, $input, $claims];
        }

        return $claims;
    }
}
