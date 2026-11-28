<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Error\LumoAuthApiError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Error\LumoAuthTokenError;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\AccessTokenCheck;
use LumoAuth\Verify\DpopRequest;
use LumoAuth\Verify\KeySetStore;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Resolves a LumoAuth access token to a Symfony user, for the security component's
 * `access_token` authenticator. The UserBadge carries the claims as attributes, so a
 * user provider can build the user from them without a second round trip
 * (LumoAuthUserProvider does).
 *
 * With $audience (`lumoauth.audience`, the identifier of your API) the token is verified
 * locally: signature against the organization's keys (kept in `cache.app` when the
 * application has it), `typ: at+jwt`, issuer, `aud` = the audience, expiry, no test
 * token, and the DPoP proof of a DPoP-bound token (read from the current request). The
 * claims are then the token's. Without $audience the userinfo endpoint checks the token
 * (it also accepts tokens that were issued for another API) and the claims are userinfo's.
 */
final class LumoAuthAccessTokenHandler implements AccessTokenHandlerInterface
{
    private readonly AccessTokenCheck $check;

    public function __construct(
        LumoAuth $lumo,
        private readonly string $identifierClaim = 'sub',
        ?string $audience = null,
        private readonly ?RequestStack $requestStack = null,
        ?KeySetStore $keyStore = null,
    ) {
        $this->check = new AccessTokenCheck($lumo, $audience, keyStore: $keyStore);
    }

    public function getUserBadgeFrom(string $accessToken): UserBadge
    {
        try {
            $claims = $this->check->check($accessToken, $this->dpopRequest());
        } catch (LumoAuthTokenError $e) {
            if ($e->errorCode === 'TOKEN_KEYS_UNAVAILABLE') {
                throw new BadCredentialsException('LumoAuth is unreachable.', 0, $e);
            }
            throw new BadCredentialsException(AccessTokenCheck::refusalText($e), 0, $e);
        } catch (LumoAuthApiError $e) {
            throw new BadCredentialsException('Invalid LumoAuth access token.', 0, $e);
        } catch (LumoAuthError $e) {
            throw new BadCredentialsException('LumoAuth is unreachable.', 0, $e);
        }
        $identifier = $claims[$this->identifierClaim] ?? null;
        if (!is_string($identifier) || $identifier === '') {
            throw new BadCredentialsException(sprintf('The token has no "%s" claim.', $this->identifierClaim));
        }

        return new UserBadge($identifier, null, $claims);
    }

    private function dpopRequest(): ?DpopRequest
    {
        $request = $this->requestStack?->getCurrentRequest();
        if ($request === null || !$this->check->verifiesLocally()) {
            return null;
        }
        $scheme = preg_match('/\A(DPoP|Bearer) /i', (string) $request->headers->get('Authorization', ''), $m) === 1 && strcasecmp($m[1], 'DPoP') === 0 ? 'DPoP' : 'Bearer';

        return new DpopRequest($request->getMethod(), $request->getUri(), $request->headers->get('DPoP'), $scheme);
    }
}
