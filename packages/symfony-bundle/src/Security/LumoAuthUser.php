<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The person or agent of a LumoAuth access token, as a Symfony user.
 * LumoAuthUserProvider creates it from the claims that the access-token handler
 * read from userinfo. The identifier is the claim named by
 * `lumoauth.user_identifier_claim` (default `sub`).
 */
final class LumoAuthUser implements UserInterface
{
    /**
     * @param array<string, mixed> $claims the userinfo claims
     * @param list<string> $roles
     */
    public function __construct(private readonly string $identifier, private readonly array $claims = [], private readonly array $roles = ['ROLE_USER'])
    {
    }

    public function getUserIdentifier(): string
    {
        return $this->identifier;
    }

    /** The LumoAuth user ID (the `sub` claim), or the identifier when the claims are not known. */
    public function getSub(): string
    {
        $sub = $this->claims['sub'] ?? null;

        return is_string($sub) && $sub !== '' ? $sub : $this->identifier;
    }

    /** @return array<string, mixed> */
    public function getClaims(): array
    {
        return $this->claims;
    }

    public function getRoles(): array
    {
        return $this->roles;
    }

    public function eraseCredentials(): void
    {
        // A token user holds no credential.
    }
}
