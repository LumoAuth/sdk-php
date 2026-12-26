<?php

declare(strict_types=1);

namespace LumoAuth\Symfony\Security;

use LumoAuth\Resource\AccessTokenPrincipal;
use LumoAuth\Secret;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The person or agent of a LumoAuth access token, as a Symfony user.
 * LumoAuthUserProvider creates it from the verified claims of the token, and from
 * nothing else. The identifier is the claim named by `lumoauth.user_identifier_claim`
 * (default `sub`).
 *
 * The accessors read the verified claims: getSub(), scopes(), hasScope(), clientId(),
 * isAgent(), agentId(), act(), tokenRoles(), capabilities(), authorizationDetails()
 * and isDpopBound(). token() is the raw access token, for calls that the API makes as
 * the caller. It is left out of var_dump(), dump() and serialization.
 */
final class LumoAuthUser implements UserInterface
{
    use AccessTokenPrincipal;

    /** @var array<string, mixed> */
    private array $claims;
    /** @var list<string> */
    private array $roles;
    private string $identifier;
    private ?Secret $token;

    /**
     * @param array<string, mixed> $claims the verified claims of the token
     * @param list<string> $roles the Symfony roles of the user
     * @param string|null $token the raw access token
     */
    public function __construct(string $identifier, array $claims = [], array $roles = ['ROLE_USER'], #[\SensitiveParameter] ?string $token = null)
    {
        $this->identifier = $identifier;
        $this->claims = $claims;
        $this->roles = $roles;
        $this->token = Secret::of($token);
    }

    public function getUserIdentifier(): string
    {
        return $this->identifier;
    }

    /** The subject (the `sub` claim), or the identifier when the claims are not known. */
    public function getSub(): string
    {
        $sub = $this->claims['sub'] ?? null;

        return is_string($sub) && $sub !== '' ? $sub : $this->identifier;
    }

    /** @return array<string, mixed> every verified claim */
    public function getClaims(): array
    {
        return $this->claims;
    }

    /** The raw access token, for calls that the API makes as the caller. Never log it. */
    public function token(): ?string
    {
        return $this->token?->reveal();
    }

    /** The Symfony roles. The `roles` claim of the token is tokenRoles(). */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function eraseCredentials(): void
    {
        // A token user holds no credential that outlives the request.
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['identifier' => $this->identifier, 'claims' => $this->claims, 'roles' => $this->roles];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return ['identifier' => $this->identifier, 'claims' => $this->claims, 'roles' => $this->roles];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->identifier = is_string($data['identifier'] ?? null) ? $data['identifier'] : '';
        $this->claims = is_array($data['claims'] ?? null) ? $data['claims'] : [];
        $this->roles = is_array($data['roles'] ?? null) ? array_values(array_filter($data['roles'], 'is_string')) : [];
        $this->token = null;
    }

    protected function principalClaims(): array
    {
        return $this->claims;
    }
}
