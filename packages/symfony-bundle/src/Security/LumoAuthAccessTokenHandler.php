<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Error\LumoAuthConfigError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\AccessTokenCheck;
use LumoAuth\Verify\DpopRequest;
use LumoAuth\Verify\KeySetStore;
use LumoAuth\Verify\ReplayCache;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Resolves a LumoAuth access token to a Symfony user, for the security component's
 * `access_token` authenticator. The UserBadge carries the verified claims of the token
 * as attributes, so a user provider can build the user from them (LumoAuthUserProvider does).
 *
 * Every token is verified locally: the signature against the organization's keys (kept
 * in `cache.app` when the application has it), `typ` `at+jwt`, the issuer, `aud` = the
 * audience, the expiry, no test token, and the DPoP proof of a DPoP-bound token (read
 * from the current request, at most 60 seconds old, used once). UserInfo is never asked.
 *
 * The audience (`lumoauth.audience`, default: the environment variable
 * LUMOAUTH_AUDIENCE) is required. It is the Resource URI of this API. Without it the
 * constructor throws LumoAuthConfigError, so the first request to the firewall fails
 * with a message that says what to set.
 *
 * A refused token is a BadCredentialsException (401). When the keys cannot be read, no
 * token is accepted and the request ends with 503.
 */
final class LumoAuthAccessTokenHandler implements AccessTokenHandlerInterface
{
    /** Request attribute: the raw access token of the request, after it was verified. */
    public const TOKEN_ATTRIBUTE = '_lumoauth_access_token';
    /** Request attribute: the verified claims (LumoAuth\Verify\AccessTokenClaims). */
    public const CLAIMS_ATTRIBUTE = '_lumoauth_access_token_claims';

    private readonly AccessTokenCheck $check;

    /**
     * @param list<string>|string|null $requiredScopes scopes that every request must carry
     * @param string|null $resourceMetadata the address of the protected resource metadata of this API (RFC 9728);
     *                                      LumoAuthAuthenticationFailureHandler writes it into the 401 challenge
     *
     * @throws LumoAuthConfigError when no audience is set
     */
    public function __construct(
        LumoAuth $lumo,
        private readonly string $identifierClaim = 'sub',
        ?string $audience = null,
        private readonly ?RequestStack $requestStack = null,
        ?KeySetStore $keyStore = null,
        array|string|null $requiredScopes = null,
        bool $requireDpop = false,
        ?ReplayCache $replayCache = null,
        ?string $publicOrigin = null,
        ?string $resourceMetadata = null,
    ) {
        $this->check = new AccessTokenCheck(
            $lumo,
            $audience,
            keyStore: $keyStore,
            requiredScopes: $requiredScopes,
            requireDpop: $requireDpop,
            replayCache: $replayCache,
            publicOrigin: $publicOrigin,
            resourceMetadata: $resourceMetadata,
        );
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $request = $this->requestStack?->getCurrentRequest();
        $dpop = null;
        if ($request !== null) {
            [$scheme] = AccessTokenCheck::credential($request->headers->get('Authorization'));
            $dpop = new DpopRequest($request->getMethod(), $this->check->publicUrl($request->getUri()), $request->headers->get('DPoP'), $scheme);
        }
        try {
            $claims = $this->check->verify($accessToken, $dpop);
        } catch (LumoAuthConfigError $e) {
            throw $e;
        } catch (LumoAuthError $e) {
            if ($this->check->refusal($e)['status'] === 503) {
                // The token could not be checked: nobody is signed in, and Symfony answers 503 and logs the cause.
                // It is not a verdict about the token (a 401 tells the client to drop a good token).
                throw new ServiceUnavailableHttpException(null, 'The access token cannot be checked right now.', $e, 0, ['Cache-Control' => 'no-store']);
            }
            throw new BadCredentialsException(AccessTokenCheck::NOT_ACCEPTED, 0, $e);
        }
        $identifier = $claims->claims[$this->identifierClaim] ?? null;
        if (!is_string($identifier) || $identifier === '') {
            throw new BadCredentialsException(AccessTokenCheck::NOT_ACCEPTED);
        }
        if ($request !== null) {
            $request->attributes->set(self::TOKEN_ATTRIBUTE, $accessToken);
            $request->attributes->set(self::CLAIMS_ATTRIBUTE, $claims);
        }

        return new UserBadge($identifier, null, $claims->claims);
    }

    /**
     * The answer to a request that was not accepted (LumoAuthAuthenticationFailureHandler sends it).
     *
     * @return array{status: int, headers: array<string, string>, body: array{error: string, error_description: string}}
     */
    public function refusal(\Throwable $e, string $realm = 'api'): array
    {
        return $this->check->refusal($e, $realm);
    }
}
