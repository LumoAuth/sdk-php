# LumoAuth PHP SDK: changes after v1.7.0 (unreleased)

This file collects the changes that the next release notes describe. It is not a release.
[`unreleased.md`](unreleased.md) lists the later changes, and it starts with the
breaking changes of the next major version.

## New after v1.8.0 in `lumoauth/lumoauth`

- **Workload Authorization Grant**: `$agent->requestWorkloadGrant($audience)` asks
  LumoAuth for a grant that names the agent at another authorization server, and
  `$agent->redeemWorkloadGrant($grant, $resource, tokenEndpoint: …)` presents it there
  for an access token. The same calls are on `$lumo->auth` (`requestWorkloadGrant()`,
  `redeemWorkloadGrant()`). New type `LumoAuth\OAuth\WorkloadGrant` and constants
  `Auth::WORKLOAD_GRANT_TOKEN_TYPE`, `Auth::WORKLOAD_GRANT_ASSERTION_TYPE`,
  `Auth::WORKLOAD_GRANT_PROFILE` and `Auth::JWT_BEARER_GRANT`. See
  [Workload Authorization Grant](../README.md#workload-authorization-grant-tokens-at-another-authorization-server).

## New after v1.8.0 in `lumoauth/laravel`

- **Laravel 13** is supported, next to Laravel 12.
- **Changed:** Laravel 11 is no longer supported. Its security fixes ended on 12 March 2026.
  An application on Laravel 11 keeps the version of `lumoauth/laravel` that it has; update it
  to Laravel 12 or 13 to get new versions.

## New after v1.8.0 in `lumoauth/symfony-bundle`

- **Symfony 8** is supported, next to Symfony 6.4 and 7.
- **Changed:** `LumoAuthAccessTokenHandler` ends a request with 503
  (`Cache-Control: no-store`) when LumoAuth or its keys cannot be reached, or when LumoAuth
  answers with an error that says nothing about the token. It answered 401, which tells a
  client to drop a good token. No token is accepted meanwhile, and Symfony logs the cause.

## Packages

All three packages have code changes: `lumoauth/lumoauth`, `lumoauth/laravel` and
`lumoauth/symfony-bundle`.

## New in `lumoauth/lumoauth`

- **Device sign-in** (RFC 8628): `auth->deviceAuthorization()` and
  `auth->pollDeviceToken()`. Polling waits the server's interval, adds 5 seconds on
  `slow_down`, and ends with `LumoAuthApprovalDeniedError` (`access_denied`) or
  `LumoAuthApprovalTimeoutError` (`expired_token` or the deadline).
- **Pushed authorization requests** (RFC 9126): `auth->pushAuthorizationRequest()` and
  `auth->authorizationUrlForPushedRequest()`.
- **CIBA for an application**: `auth->backchannelAuthorize()` and
  `auth->pollBackchannelToken()`.
- **Introspection** (RFC 7662): `auth->introspect()`; `['active' => false]` is an answer.
- **Dynamic client registration** (RFC 7591, RFC 7592 read): `auth->registerClient()`
  and `auth->getClientConfiguration()`.
- **Signed request objects (JAR) and JARM**: `auth->createRequestObject()` and
  `auth->verifyAuthorizationResponse()`.
- **Client authentication**: `OAuth\ClientAuth` (none, HTTP Basic, form body,
  `private_key_jwt`, a ready assertion, attestation), `OAuth\ClientAssertionSigner`
  (client assertions, `typ: client-authentication+jwt`) and `OAuth\ClientAttestation` /
  `auth->clientAttestationHeaders()` (`attest_jwt_client_auth`). `exchangeCode()`,
  `refreshToken()`, `clientCredentials()` and `tokenExchange()` take `clientAuth:`.
- **DPoP** (RFC 9449): `Dpop\DpopProofSigner`; the token calls, `pushAuthorizationRequest()`
  and `mcp->exchange()` take `dpop:`, and a `use_dpop_nonce` answer is retried once with a
  new proof and a new client assertion.
- **Local token verification**: `Verify\AccessTokenVerifier` (`at+jwt`, issuer, audience,
  expiry, test tokens, DPoP binding) and `Verify\JitTokenVerifier` (JIT approvals, bound
  to their caller), with key stores for PSR-16 and PSR-6 caches.
- **The agent client** `LumoAuthAgent`: the agent's token with a secret or a private key,
  renewed before it expires, DPoP, `ask()` / `isAllowed()`, budget, MCP tokens and the
  token vault.
- **Token vault**: `agents->listConnections()` and `agents->getConnectionToken()`.
- **Trace context**: `agents->ask()` and `isAllowed()` take `traceparent`.
- **Capabilities**: `Capabilities::covers()` / `anyCovers()` match agent capabilities as
  LumoAuth does.
- **Rich authorization requests** (RFC 9396): `authorizationDetails:` on
  `authorizationUrl()`, `pushAuthorizationRequest()`, `deviceAuthorization()`,
  `createRequestObject()` (a JSON array claim) and `delegation->consentUrl()`, and on
  `refreshToken()` / `exchangeCode()` to ask for a subset (`[]` for none);
  `OAuth\AuthorizationDetails::of()` reads them from token responses and introspection
  answers, and `AccessTokenClaims::authorizationDetails()` from verified access tokens.
- JOSE signing and verification over `ext-openssl` and `ext-sodium` (`Jose\SigningKey`,
  `Jose\Jwk`, `Jose\Jws`): ES256/384/512, RS256/384/512, PS256/384/512 and EdDSA, with no
  new Composer dependency.

## Changed

- The class of an OAuth refusal follows its error code, whatever the status:
  `invalid_client` throws `LumoAuthAuthenticationError` (also on a 400), and
  `unauthorized_client` and `access_denied` throw `LumoAuthPermissionDeniedError` (also on
  a 400). Code that caught `LumoAuthApiError` still catches them.
- `budget_exceeded` throws `LumoAuthBudgetExceededError` whatever the status, as the other
  SDKs do (LumoAuth sends it with 429, so nothing changes in practice). Its `$statusCode` is
  the status that LumoAuth sent; the constructor takes an optional `statusCode` (default 429).
- `auth->clientCredentials()`: the secret is optional when `clientAuth:` is given.
- The application's `clientId` / `clientSecret` (`LUMOAUTH_CLIENT_ID`,
  `LUMOAUTH_CLIENT_SECRET`) are also the default client authentication of the new `auth`
  calls.

## `lumoauth/laravel` and `lumoauth/symfony-bundle`

- With an audience (`LUMOAUTH_AUDIENCE` / `lumoauth.audience`) the bearer-token guard
  verifies access tokens locally, also their DPoP proofs, instead of asking userinfo. The
  organization's keys are kept in Laravel's cache or in Symfony's `cache.app` (new option
  `key_cache`). The user's claims are then the token's claims.
- Laravel's `lumoauth.auth` accepts `Authorization: DPoP …`.
- Neither package builds sign-in addresses, so neither has a PAR option.
