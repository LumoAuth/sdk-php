<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use LumoAuth\Resource\AccessTokenPrincipal;
use LumoAuth\Secret;
use LumoAuth\Verify\AccessTokenClaims;

/**
 * The person or agent of a LumoAuth access token, as a Laravel user. The
 * `lumoauth.auth` middleware and the `lumoauth` guard create it from the verified
 * claims of the token, and from nothing else. `lumoauth_sub` (the attribute that
 * `lumoauth.permission` reads) is the `sub` claim, so the two middlewares work together:
 *
 *     Route::put('/documents/{id}', …)->middleware(['lumoauth.auth', 'lumoauth.permission:documents.edit']);
 *
 * The accessors read the verified claims: sub(), scopes(), hasScope(), clientId(),
 * isAgent(), agentId(), act(), tokenRoles(), capabilities(), authorizationDetails()
 * and isDpopBound(). token() is the raw access token, for calls that the API makes as
 * the caller. It is left out of var_dump(), print_r() and serialization.
 */
final class LumoAuthUser implements Authenticatable
{
    use AccessTokenPrincipal;

    /** @var array<string, mixed> */
    private array $claims;
    private ?Secret $token;

    /**
     * @param AccessTokenClaims|array<string, mixed> $claims the verified claims of the token; `sub` is required
     * @param string|null $token the raw access token
     */
    public function __construct(AccessTokenClaims|array $claims, #[\SensitiveParameter] ?string $token = null)
    {
        $this->claims = $claims instanceof AccessTokenClaims ? $claims->claims : $claims;
        $this->token = Secret::of($token);
        if (!is_string($this->claims['sub'] ?? null) || $this->claims['sub'] === '') {
            throw new \InvalidArgumentException('A LumoAuth user needs the sub claim.');
        }
    }

    /** The subject (the `sub` claim): the LumoAuth user ID, or `agent_agt_…` for an agent. */
    public function sub(): string
    {
        return (string) $this->claims['sub'];
    }

    /** @return array<string, mixed> every verified claim */
    public function claims(): array
    {
        return $this->claims;
    }

    /** The raw access token, for calls that the API makes as the caller. Never log it. */
    public function token(): ?string
    {
        return $this->token?->reveal();
    }

    /** `lumoauth_sub` is the `sub` claim; any other key is a claim. */
    public function getAttribute(string $key): mixed
    {
        return $key === 'lumoauth_sub' ? $this->sub() : ($this->claims[$key] ?? null);
    }

    public function __get(string $key): mixed
    {
        return $this->getAttribute($key);
    }

    public function __isset(string $key): bool
    {
        return $this->getAttribute($key) !== null;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['claims' => $this->claims];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        return ['claims' => $this->claims];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->claims = is_array($data['claims'] ?? null) ? $data['claims'] : [];
        $this->token = null;
    }

    public function getAuthIdentifierName(): string
    {
        return 'sub';
    }

    public function getAuthIdentifier(): string
    {
        return $this->sub();
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        // A token user has no password in this application.
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void
    {
        // Token users are never remembered.
    }

    public function getRememberTokenName(): string
    {
        return '';
    }

    protected function principalClaims(): array
    {
        return $this->claims;
    }
}
