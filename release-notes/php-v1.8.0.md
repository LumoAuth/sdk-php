# LumoAuth PHP SDK v1.8.0 (`php-v1.8.0`)

**Release Date:** November 28, 2026  
**Tag:** `php-v1.8.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `1.8.0` |
| `lumoauth/laravel` | `1.8.0` |
| `lumoauth/symfony-bundle` | `1.8.0` |

All three packages have code changes.

The new OAuth, CIBA, dynamic registration, workload attestation and token vault calls need a LumoAuth server that serves these endpoints:

- `POST /orgs/{orgId}/api/v1/oauth/par`
- `POST /orgs/{orgId}/api/v1/oauth/device_authorization`
- `POST /orgs/{orgId}/api/v1/oauth/bc-authorize`
- `POST /orgs/{orgId}/api/v1/oauth/introspect`
- `POST /orgs/{orgId}/api/v1/connect/register` and `GET /orgs/{orgId}/api/v1/connect/register/{clientId}`
- `POST /orgs/{orgId}/api/v1/agents/{agentId}/attest`
- `GET /orgs/{orgId}/api/v1/agents/me/connections` and `POST /orgs/{orgId}/api/v1/agents/me/connections/{connectionId}/token`

---

## Highlights & Fixes

### 1. Rich Authorization Requests (`authorizationDetails`, RFC 9396) (`lumoauth/lumoauth`)

A scope names a broad kind of access. Authorization details describe one exact action, such as paying one order. The SDK now supports `authorizationDetails:` across OAuth sign-in, token exchange and verification.

- **Where you pass it:** `$lumo->auth->authorizationUrl()`, `pushAuthorizationRequest()`, `deviceAuthorization()`, `createRequestObject()` (written as a JSON array claim), and `$lumo->delegation->consentUrl()`.
- **Validation and reading:** `LumoAuth\OAuth\AuthorizationDetails` validates the list shape and provides `AuthorizationDetails::of()` to read granted details from token responses and introspection answers. `AccessTokenClaims::authorizationDetails()` exposes them on verified JWT access tokens.
- **Narrowing on redemption or refresh:** `exchangeCode()` and `refreshToken()` accept `authorizationDetails:` to ask for a subset of the grant (`[]` asks for none).

```php
$url = $lumo->auth->authorizationUrl(
    clientId: $clientId,
    redirectUri: 'https://app.example.com/callback',
    authorizationDetails: [
        ['type' => 'payment_initiation', 'actions' => ['initiate'], 'identifier' => 'order-4711'],
    ],
);
```

### 2. Confidential OAuth 2.0 Flows, PAR, JAR, JARM, DPoP and Native JOSE (`lumoauth/lumoauth`)

The core package now covers the full set of LumoAuth OAuth 2.0 and FAPI 2.0 flows using native `ext-openssl` and `ext-sodium` crypto, with no new Composer dependency. The application credentials `clientId` and `clientSecret` (`LUMOAUTH_CLIENT_ID`, `LUMOAUTH_CLIENT_SECRET`) serve as default client authentication for these `auth` calls.

- **Client authentication (`LumoAuth\OAuth\ClientAuth`):** supports `none`, HTTP Basic, form body, `private_key_jwt` via `OAuth\ClientAssertionSigner` (`typ: client-authentication+jwt`), ready assertions, and attestation-based auth (`OAuth\ClientAttestation` and `$lumo->auth->clientAttestationHeaders()`). `exchangeCode()`, `refreshToken()`, `clientCredentials()` (secret now optional when `clientAuth:` is passed) and `tokenExchange()` all accept `clientAuth:`.
- **DPoP (RFC 9449):** new `LumoAuth\Dpop\DpopProofSigner`. Token calls, `pushAuthorizationRequest()` and `$lumo->mcp->exchange()` accept `dpop:`. A `use_dpop_nonce` challenge is retried once with a fresh DPoP proof and a newly signed client assertion or attestation proof.
- **Pushed authorization requests (RFC 9126):** `$lumo->auth->pushAuthorizationRequest()` returns `OAuth\PushedAuthorizationRequest`, and `authorizationUrlForPushedRequest()` builds the redirect URL with only `client_id` and `request_uri`.
- **Signed request objects (JAR, RFC 9101) and JARM:** `$lumo->auth->createRequestObject()` signs authorization parameters, and `verifyAuthorizationResponse()` verifies signed JARM responses against the organization's JWKS.
- **Device sign-in (RFC 8628) and OpenID CIBA:** added `$lumo->auth->deviceAuthorization()` / `pollDeviceToken()` and `backchannelAuthorize()` / `pollBackchannelToken()`. Polling waits the server's interval, adds 5 seconds on `slow_down`, and throws `LumoAuthApprovalDeniedError` or `LumoAuthApprovalTimeoutError`.
- **Introspection (RFC 7662) and dynamic registration (RFC 7591 / 7592):** `$lumo->auth->introspect()` returns `['active' => false]` as a normal result for inactive tokens. `registerClient()` and `getClientConfiguration()` handle dynamic client registration and metadata reads.
- **Built-in JOSE helpers (`LumoAuth\Jose`):** `SigningKey`, `Jwk`, `Jws`, `Pss`, `Der` and `Base64Url` support ES256/384/512, RS256/384/512, PS256/384/512 and EdDSA over `ext-openssl` and `ext-sodium`.

### 3. Local Token Verification, `LumoAuthAgent`, Token Vault and Capabilities (`lumoauth/lumoauth`)

- **Local token verification (`LumoAuth\Verify`):**
  - `Verify\AccessTokenVerifier` checks `at+jwt` signatures, issuer, audience, expiry, test tokens and DPoP proofs locally.
  - `Verify\JitTokenVerifier` verifies JIT approval tokens locally and checks binding to the caller.
  - Both support caching the organization's JWKS in PSR-6 (`Psr6KeySetStore`) or PSR-16 (`Psr16KeySetStore`) caches, and throw `LumoAuthTokenError` on failure.
- **Dedicated agent client (`LumoAuth\LumoAuthAgent`):** manages an agent's access token using a client secret or `private_key_jwt` and renews it before expiry. It supports DPoP and exposes `ask()`, `isAllowed()`, budget checks, MCP tokens and the token vault.
- **Token vault and workload attestation (`$lumo->agents`):** `listConnections()` and `getConnectionToken($connectionId, $userId)` fetch live third-party provider tokens. `attest()` exchanges a workload OIDC token for an agent access token without client credentials (`Routes::AGENTS_ATTEST`).
- **Trace context and capability matching:** `agents->ask()` and `isAllowed()` accept `traceparent:` to attach a W3C trace ID to audit logs. `LumoAuth\Capabilities::covers()` and `anyCovers()` match agent capability names using LumoAuth's exact rules.

### 4. Local Bearer Token Guards and Symfony Security Integration (`lumoauth/laravel`, `lumoauth/symfony-bundle`)

Both framework packages now support local JWT and DPoP verification and complete API authentication out of the box. Neither package builds browser sign-in URLs, so neither adds a PAR option.

- **Laravel (`lumoauth/laravel`):**
  - New `lumoauth.auth` middleware (`AuthenticateBearerToken`) and `lumoauth` guard (`auth:lumoauth`), returning `LumoAuth\Laravel\Auth\LumoAuthUser` (`sub()`, `claims()`, and the `lumoauth_sub` attribute read by `lumoauth.permission`).
  - Accepts both `Authorization: Bearer …` and `Authorization: DPoP …`.
  - When `LUMOAUTH_AUDIENCE` (`audience` in `config/lumoauth.php`) is set, tokens and DPoP proofs are verified locally against signing keys cached in Laravel's cache instead of calling userinfo on every request.
- **Symfony (`lumoauth/symfony-bundle`):**
  - New `LumoAuthEntryPoint` (`401` with `WWW-Authenticate: Bearer realm="api"`), `LumoAuthUser`, `LumoAuthUserProvider`, and `LumoAuthPermissionVoter` (answers `#[IsGranted('documents.edit')]` for dotted permission attributes; disable with `permission_voter: false`).
  - `LumoAuthAccessTokenHandler` now verifies JWT access tokens and DPoP proofs locally when `lumoauth.audience` is configured, caching signing keys in `cache.app` (configurable via `lumoauth.key_cache`).
  - `packages/symfony-bundle/composer.json` now requires `symfony/http-client` (`^6.4 || ^7.0`) and `nyholm/psr7` (`^1.8`) so PSR-18/PSR-17 discovery works out of the box.

```yaml
# config/packages/security.yaml
security:
    providers:
        lumoauth: { id: LumoAuth\Symfony\Security\LumoAuthUserProvider }
    firewalls:
        api:
            pattern: ^/api
            stateless: true
            provider: lumoauth
            entry_point: LumoAuth\Symfony\Security\LumoAuthEntryPoint
            access_token:
                token_handler: LumoAuth\Symfony\Security\LumoAuthAccessTokenHandler
```

### 5. AAuth Consent Fix, Delegation Updates, Error Mapping and Poppy `503` (all three packages)

- **AAuth consent detection fix (`AAuthClient::requestAuthorization()`):** user consent is now detected on HTTP `200` (`request_token` / `authorization_uri`, adding `authorization_required => true` and `auth_url`). An HTTP `401` without a consent URL now throws `LumoAuthAuthenticationError` instead of returning an empty consent result.
- **Delegation PKCE and depth limit (`$lumo->delegation`):** `Delegation::MAX_DELEGATION_DEPTH` increases from `3` to `5`. `consentUrl()` now accepts `codeChallenge:` (PKCE S256) and `authorizationDetails:`, and `exchangeCode()` accepts `codeVerifier:`.
- **Body-code error mapping and `Retry-After` dates (`HttpClient`):** OAuth error codes now choose the exception class regardless of HTTP status, keeping the real `$statusCode`:
  - `invalid_client` → `LumoAuthAuthenticationError`
  - `unauthorized_client`, `access_denied` → `LumoAuthPermissionDeniedError`
  - `budget_exceeded` → `LumoAuthBudgetExceededError` (now extends `LumoAuthRateLimitError` with optional `$statusCode`, default `429`)
  - `HttpClient::retryAfterSeconds()` parses both numeric seconds and RFC 9110 HTTP dates.
- **Poppy verification errors answer `503`:** added `PoppyGuard::UNAVAILABLE_STATUS` (`503`) and `PoppyGuard::UNAVAILABLE_BODY` (`temporarily_unavailable`). Both Laravel's `lumoauth.poppy` middleware and Symfony's `#[RequirePoppySession]` listener now return `503` with `Cache-Control: no-store` and log a warning instead of returning `500` when LumoAuth cannot be reached or rejects your application.
- **CI release publishing:** added `.github/workflows/release.yml` to test, split and publish the three mirror repositories from GitHub Actions.

---

## Upgrade Notes

- **Update `lumoauth/lumoauth` together with `lumoauth/laravel` or `lumoauth/symfony-bundle`.** The framework packages rely on the new `Verify\AccessTokenVerifier`, `PoppyGuard::UNAVAILABLE_*` constants and `Resource\AccessTokenCheck` classes in `lumoauth/lumoauth` 1.8.0. Run `composer update lumoauth/lumoauth lumoauth/laravel` or `composer update lumoauth/lumoauth lumoauth/symfony-bundle`.
- **Configure `LUMOAUTH_AUDIENCE` (`lumoauth.audience`) for APIs.** Without it, Laravel and Symfony fall back to the userinfo endpoint, which accepts tokens issued for other APIs. With it set, only JWT access tokens are accepted, and user claims come from the JWT rather than userinfo.
- **Update Poppy error expectations in Laravel and Symfony.** Failed verification calls now return `503` `temporarily_unavailable` with `Cache-Control: no-store` instead of `500`.
- **Catch `LumoAuthAuthenticationError` around `AAuthClient::requestAuthorization()`.** A `401` refusal without a consent URL now throws instead of returning `authorization_required => true` with an empty `auth_url`.
- **Check `LumoAuthBudgetExceededError` before `LumoAuthRateLimitError`.** `LumoAuthBudgetExceededError` now extends `LumoAuthRateLimitError` (and both extend `LumoAuthApiError`).
- **Review OAuth `catch` blocks.** `400` responses carrying `unauthorized_client` or `access_denied` now throw `LumoAuthPermissionDeniedError`, and `invalid_client` throws `LumoAuthAuthenticationError` on any status.
- **Check `LUMOAUTH_CLIENT_ID` and `LUMOAUTH_CLIENT_SECRET`.** These values now also act as the default client authentication for the new `$lumo->auth` calls.
- **Extensions for JOSE and DPoP:** install `ext-openssl` for EC/RSA keys (`private_key_jwt`, DPoP, JAR/JARM, local verification) and `ext-sodium` for Ed25519 / AAuth. Both are listed under `suggest` in `lumoauth/lumoauth`.
- `LumoAuth::VERSION` is now `'1.8.0'`.
- `lumoauth/symfony-bundle` adds `symfony/http-client` (`^6.4 || ^7.0`) and `nyholm/psr7` (`^1.8`) to `require`. No new runtime dependencies were added to `lumoauth/lumoauth` or `lumoauth/laravel`.

---

## Documentation & Tests

- Updated `README.md`, `packages/laravel/README.md` and `packages/symfony-bundle/README.md` with guides and configuration tables for the new OAuth 2.0, FAPI 2.0, agent, local verification, Laravel/Symfony guard and Poppy `503` features.
- Added 8 new PHPUnit test classes: `AgentClientTest`, `AuthorizationDetailsTest`, `BearerTokenHelpersTest`, `FrameworkPackageRequirementsTest`, `JoseTest`, `OAuthFlowsTest`, `VerifyAccessTokenTest` and `VerifyJitTest` (plus `Fixtures/jose-vectors.json` and `Support/ArrayCachePool.php`).
- Expanded `ErrorsTest`, `HttpClientTest`, `LaravelRequirePoppySessionTest`, `ResourcesTest`, `SignerTest` and `SymfonyRequirePoppySessionTest`.
- The suite has 290 tests (3025 assertions). All pass, and none is skipped.
- Added the release notes for 1.7.0 (`release-notes/php-v1.7.0.md`).

---

## Commit Log (`php-v1.7.0..php-v1.8.0`)

- `48b996d` — `release: lumoauth/*@1.8.0`
- `b909585` — `feat: Implement RFC 9396 rich authorization requests`
- `7261449` — `feat: add VerifyJitTest for local verification of JIT tokens`
- `c65430f` — `feat: Enhance LumoAuth SDK with improved error handling and new security features`
- `9a1f4d4` — `Merge branch 'main' of github-lumo:LumoAuth/sdk-php`
- `25fe235` — `feat: add release notes for LumoAuth PHP SDK v1.7.0 with updates on Poppy session verification and custom domain support`
- `7c186ce` — `Merge pull request #6 from LumoAuth/release/php-1.7.0`
