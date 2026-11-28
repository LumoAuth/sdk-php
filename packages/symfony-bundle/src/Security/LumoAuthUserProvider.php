<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * User provider for a firewall that authenticates with LumoAuthAccessTokenHandler.
 * LumoAuth has checked the token already, so the provider keeps no users: it builds
 * a LumoAuthUser from the identifier and the userinfo claims of the token.
 *
 *     security:
 *         providers:
 *             lumoauth: { id: LumoAuth\Symfony\Security\LumoAuthUserProvider }
 *
 * @implements UserProviderInterface<LumoAuthUser>
 */
final class LumoAuthUserProvider implements UserProviderInterface
{
    /** @param array<string, mixed> $attributes the userinfo claims (Symfony 7.3+ passes them) */
    public function loadUserByIdentifier(string $identifier, array $attributes = []): UserInterface
    {
        return new LumoAuthUser($identifier, $attributes);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$user instanceof LumoAuthUser) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        return $user;
    }

    public function supportsClass(string $class): bool
    {
        return $class === LumoAuthUser::class || is_subclass_of($class, LumoAuthUser::class);
    }
}
