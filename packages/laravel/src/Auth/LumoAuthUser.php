<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Auth;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The person or agent of a LumoAuth access token, as a Laravel user. The
 * `lumoauth.auth` middleware and the `lumoauth` guard create it from the userinfo
 * claims. `lumoauth_sub` (the attribute that `lumoauth.permission` reads) is the
 * `sub` claim, so the two middlewares work together:
 *
 *     Route::put('/documents/{id}', …)->middleware(['lumoauth.auth', 'lumoauth.permission:documents.edit']);
 */
final class LumoAuthUser implements Authenticatable
{
    /** @param array<string, mixed> $claims the userinfo claims; `sub` is required */
    public function __construct(private readonly array $claims)
    {
        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new \InvalidArgumentException('A LumoAuth user needs the sub claim.');
        }
    }

    /** The LumoAuth user ID (the `sub` claim). */
    public function sub(): string
    {
        return (string) $this->claims['sub'];
    }

    /** @return array<string, mixed> */
    public function claims(): array
    {
        return $this->claims;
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
}
