<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Verify\AccessTokenClaims;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * User provider for a firewall that authenticates with LumoAuthAccessTokenHandler.
 * The handler has verified the token already, so the provider keeps no users: it
 * builds a LumoAuthUser from the identifier and the verified claims of the token.
 *
 *     security:
 *         providers:
 *             lumoauth: { id: LumoAuth\Symfony\Security\LumoAuthUserProvider }
 *
 * @implements UserProviderInterface<LumoAuthUser>
 */
final class LumoAuthUserProvider implements UserProviderInterface
{
    public function __construct(private readonly ?RequestStack $requestStack = null)
    {
    }

    /** @param array<string, mixed> $attributes the verified claims (Symfony 7.3+ passes them) */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): UserInterface
    {
        $request = $this->requestStack?->getCurrentRequest();
        $token = $request?->attributes->get(LumoAuthAccessTokenHandler::TOKEN_ATTRIBUTE);
        $verified = $request?->attributes->get(LumoAuthAccessTokenHandler::CLAIMS_ATTRIBUTE);
        if ($attributes === [] && $verified instanceof AccessTokenClaims) {
            // A Symfony version that passes no attributes: the handler left the claims on the request.
            $attributes = $verified->claims;
        }

        return new LumoAuthUser($identifier, $attributes, token: is_string($token) && $verified instanceof AccessTokenClaims ? $token : null);
    }

    /**
     * The user of a session, until the access token expires.
     *
     * @throws UserNotFoundException when the access token has expired: Symfony then signs the user out
     */
    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof LumoAuthUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $exp = $user->getClaims()['exp'] ?? null;
        if ((is_int($exp) || is_float($exp)) && time() >= $exp) {
            // Only a firewall that is not stateless comes here: its session must not outlive the token.
            $e = new UserNotFoundException('The access token of this user has expired.');
            $e->setUserIdentifier($user->getUserIdentifier());

            throw $e;
        }

        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return $class === LumoAuthUser::class || is_subclass_of($class, LumoAuthUser::class);
    }
}
