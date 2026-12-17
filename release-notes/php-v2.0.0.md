# LumoAuth PHP SDK v2.0.0 (`php-v2.0.0`)

**Release Date:** December 16, 2026  
**Tag:** `php-v2.0.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `2.0.0` |
| `lumoauth/laravel` | `2.0.0` |
| `lumoauth/symfony-bundle` | `2.0.0` |

All three packages have code or dependency changes. The three packages share one version number, so all three move to 2.0.0.

Why this is a major version:

- `lumoauth/laravel` no longer supports Laravel 11.
- `lumoauth/symfony-bundle` answers 503, not 401, when it cannot check a token.
- Both framework packages now require `lumoauth/lumoauth` `^2.0`.

The core package `lumoauth/lumoauth` only adds new calls. Code that uses it alone keeps working without changes.

---

## Highlights & Fixes

### 1. Workload Authorization Grant (`lumoauth/lumoauth`)

An agent often needs a token from an authorization server that is not its own, such as the one in front of a partner's MCP server. With a Workload Authorization Grant (draft-carleton-workload-authz-grant-02), the agent needs no client registration and no secret at that server. LumoAuth signs a short-lived statement that names the agent: the grant. The agent presents the grant at the other server and gets an access token there.

The agent makes two calls:

```php
use LumoAuth\LumoAuthAgent;

$agent = new LumoAuthAgent(
    clientId: 'agt_0123456789abcdef',
    clientSecret: getenv('AGENT_CLIENT_SECRET'),
    orgId: 'acme-corp',
);

// 1. Ask LumoAuth for a grant for that authorization server
$grant = $agent->requestWorkloadGrant('https://auth.tickets.example');

// 2. Present the grant there and get an access token for one resource
$token = $agent->redeemWorkloadGrant(
    $grant,
    'https://tickets.example/mcp',
    tokenEndpoint: 'https://auth.tickets.example/oauth/token',
);
```

- **On the agent client:** `LumoAuthAgent::requestWorkloadGrant($audience, $scopes = null)` and `redeemWorkloadGrant($assertion, $resource, $scopes = null, $tokenEndpoint = null)`. The agent signs in first when it holds no token.
- **On a plain client:** `$lumo->auth->requestWorkloadGrant($subjectToken, $audience, $scopes, $subjectTokenType, $dpop)` takes the agent's access token. `$lumo->auth->redeemWorkloadGrant($assertion, $resource, $scopes, $dpop, $tokenEndpoint)` presents the grant.
- **New type `LumoAuth\OAuth\WorkloadGrant`:** holds `grant`, `expiresIn`, `scope` and `audience`. The grant is a credential: `var_dump()` and debuggers do not show it, and it is marked `#[\SensitiveParameter]` so it stays out of stack traces.
- **New constants on `LumoAuth\Resource\Auth`:** `WORKLOAD_GRANT_TOKEN_TYPE` (`urn:ietf:params:oauth:token-type:wag`), `WORKLOAD_GRANT_ASSERTION_TYPE` (`oauth-wag+jwt`), `WORKLOAD_GRANT_PROFILE` (`urn:ietf:params:oauth:grant-profile:wag`) and `JWT_BEARER_GRANT` (`urn:ietf:params:oauth:grant-type:jwt-bearer`). They match `sdk-contract/vectors/workload-grant.json`.
- **The audience is sent as given.** Pass the issuer identifier of the other authorization server exactly as it is listed in the portal. A trailing slash counts.
- **`scopes:`** takes a list or one string. It asks for some of the scopes that are listed for that server. Without it, the grant carries all of them.
- **The grant is the only credential when you redeem it.** The SDK sends no client ID, no secret, no API key and no bearer token with that call.
- **`tokenEndpoint:` is checked before any request.** It must be an absolute `https` URL with a lower-case scheme, no fragment, no user information and no white space. `http` is accepted only for `localhost`, `127.0.0.1` and `[::1]`. Any other value throws `LumoAuthValidationError`. Without `tokenEndpoint:`, the grant goes to the token endpoint of your own organization (or its custom domain).
- **Redirects are not followed.** A redirect answer from the token endpoint throws `LumoAuthApiError`. The grant is never sent a second time.
- **DPoP:** an agent created with `dpop: true` sends a DPoP proof with both calls. A `use_dpop_nonce` answer is retried once. Check `$token['token_type']`, and send the token with `$agent->dpopHeaders()` when it is `DPoP`.
- **Refusals:** LumoAuth answers `invalid_target` when the server is not listed or the agent is not named for it, and `invalid_scope` for a scope that is not listed. Both throw `LumoAuthApiError` with that `errorCode`. An answer that is not a grant throws `LumoAuthValidationError`, and the error message never contains the answer.
- **A grant is valid for a few minutes and works once.** The token response never holds a refresh token. When the access token expires, request a new grant and redeem it.

**Your organization as the authorization server.** When your organization accepts the agents of another platform, an agent of that platform redeems its grant at your token endpoint. With this SDK, call `$lumo->auth->redeemWorkloadGrant($grant, $resource)` on a client configured for your organization, without `tokenEndpoint:`.

### 2. Laravel 13 (`lumoauth/laravel`)

- **Laravel 13** is supported, next to Laravel 12. `illuminate/contracts`, `illuminate/http` and `illuminate/support` now require `^12.0 || ^13.0`.
- **Laravel 11 is no longer supported.** Its security fixes ended on 12 March 2026.
- Laravel 12 needs PHP 8.2 or later, and Laravel 13 needs PHP 8.3 or later.

### 3. Symfony 8 and a 503 for tokens that cannot be checked (`lumoauth/symfony-bundle`)

- **Symfony 8** is supported, next to Symfony 6.4 and 7. Every `symfony/*` requirement now reads `^6.4 || ^7.0 || ^8.0`.
- **`LumoAuthAccessTokenHandler` answers 503 when it cannot check a token.** It used to answer 401, and a 401 tells a client to drop a token that may be good. The handler now throws `ServiceUnavailableHttpException` (503, `Cache-Control: no-store`, message `The access token cannot be checked right now.`) in these cases:
  - LumoAuth or its signing keys cannot be reached.
  - LumoAuth answers with a status other than 400, 401 or 403, for example 429 or 500.

  No token is accepted while this lasts, and Symfony logs the cause. A refused token is still a `BadCredentialsException`, so Symfony still answers 401.

---

## Upgrade Notes

- **Update the packages together.** `lumoauth/laravel` 2.0.0 and `lumoauth/symfony-bundle` 2.0.0 require `lumoauth/lumoauth` `^2.0`. Run `composer update lumoauth/lumoauth lumoauth/laravel -W` or `composer update lumoauth/lumoauth lumoauth/symfony-bundle -W`. A constraint such as `"lumoauth/lumoauth": "^1.8"` in your own `composer.json` blocks the update: change it to `^2.0`.
- **Laravel 11 applications:** move to Laravel 12 or 13 first. Until then, Composer keeps `lumoauth/laravel` 1.8.0, which still works with Laravel 11.
- **Symfony APIs: expect 503 when LumoAuth cannot be reached.** Monitoring, load balancer rules and API clients that took 401 as the only failure must now also handle 503. A 503 from the token handler is not a verdict about the token, so clients should retry rather than sign the user out.
- **Workload Authorization Grant setup:** before `requestWorkloadGrant()` works, an administrator of your organization goes to **AI Agents → Agents → Agent platforms** in the portal. There they list the other authorization server with the agents that get a grant for it, and switch on **Issue grants for your own agents**.
- **Use the agent's normal token for a grant.** LumoAuth refuses a grant request that comes with a scope-narrowed agent token (an agent created with `scopes:`, or a token from `authenticate($scopes)`).
- **Your own PSR-18 client:** when you pass one to `LumoAuth`, it should not follow redirects either, so that a grant only ever goes to the token endpoint you named.
- `LumoAuth::VERSION` is now `'2.0.0'`.
- `lumoauth/lumoauth` still needs PHP 8.1 or later and has no new dependencies.

---

## Documentation & Tests

- `README.md` has a new section, [Workload Authorization Grant: tokens at another authorization server](../README.md#workload-authorization-grant-tokens-at-another-authorization-server), and lists the new calls, the `WorkloadGrant` type and the new constants in the API reference.
- The requirement tables and install commands in `README.md`, `packages/laravel/README.md` and `packages/symfony-bundle/README.md` now name Laravel 12 / 13 and Symfony 6.4 / 7 / 8. The Symfony README describes the new 503.
- CI (`.github/workflows/ci.yml`) resolves Laravel 13 with Symfony 7 on PHP 8.3, and Laravel 13 with Symfony 8 on PHP 8.4. On PHP 8.1 the Laravel tests still skip, and say why.
- New test class `WorkloadGrantTest` with 34 tests. It checks the contract's constants, request forms and token endpoints. It also covers DPoP and nonce retries, refused redirects, token endpoint checks, and that grants stay out of error messages and stack traces.
- `BearerTokenHelpersTest` has a new test for the Symfony handler's 503 cases. `needLaravel()` moved from `LaravelRequirePoppySessionTest` to the shared `TestCase`.
- At the tag, the suite has 325 tests (3399 assertions). All pass and none is skipped on PHP 8.5 with Laravel 13.48, Symfony 8.2 and PHPUnit 11.5.
- Added the release notes for 1.8.0 (`release-notes/php-v1.8.0.md`).

---

## Commit Log (`php-v1.8.0..php-v2.0.0`)

- `26f20f5` — `release: lumoauth/*@2.0.0`
- `05a33a8` — `test: improve sensitivity handling in WorkloadGrantTest for PHP 8.2 compatibility`
- `1537139` — `feat: support Laravel 12 and 13, Symfony 8; update dependencies and documentation`
- `00c8cc7` — `feat: add Workload Authorization Grant support`
- `0f005b6` — `Merge branch 'main' of github-lumo:LumoAuth/sdk-php`
- `3e589fc` — `feat: Add release notes for LumoAuth PHP SDK v1.8.0 with updates on OAuth 2.0 flows and local verification features`
- `7860831` — `Merge pull request #7 from LumoAuth/release/php-1.8.0`
