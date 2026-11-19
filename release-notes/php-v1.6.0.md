# LumoAuth PHP SDK v1.6.0 (`php-v1.6.0`)

**Release Date:** November 18, 2026  
**Tag:** `php-v1.6.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `1.6.0` |
| `lumoauth/laravel` | `1.6.0` |
| `lumoauth/symfony-bundle` | `1.6.0` |

Only `lumoauth/lumoauth` has code changes. The other two packages move to `1.6.0` so that all three keep the same version.

---

## Fixes

### 1. The Route `web.checkEmail` Now Points to the Endpoint for Applications (`lumoauth/lumoauth`)

`Routes::WEB_CHECK_EMAIL` (`web.checkEmail`) used to point to `POST /orgs/{orgId}/check-email`. That address is the route of the hosted login page, and it does not answer other sites.

The route now points to `POST /orgs/{orgId}/api/v1/oauth/check-email`. This endpoint is made for applications that render their own sign-in form. The change is in `packages/lumoauth/src/Routes.php`, which is generated from `sdk-contract/routes.json`.

The PHP SDK has no method that calls this route. The change matters only if your code calls the route itself, for example with `$lumo->http()->call(Routes::WEB_CHECK_EMAIL, ...)` or `Routes::path(Routes::WEB_CHECK_EMAIL, ...)`.

How the endpoint works:

- **The request is JSON.** The body has two required fields, `email` and `client_id`. `client_id` must be an active application of the organization.
- **Send no credential.** LumoAuth refuses a request to this endpoint that carries an access token or an API key. Pass `auth: false`.
- **The server checks the origin.** A request from a browser must come from one of the allowed origins of the application. A request from your PHP server sends no `Origin` header and passes this check.
- **The answer holds the sign-in methods that the organization offers:** `magic_link_enabled`, `passkey_enabled` and `password_enabled`.
- **The answer is the same for every address.** `exists` is always `true`. The answer does not say whether the address has an account, so show the same next step to everyone. An unknown address then fails at that step in the same way as a wrong password.
- **A refusal throws a `LumoAuthApiError`.** `$e->errorCode` holds the reason that the server gave:
  - `400` (`LumoAuthApiError`): `invalid_request` or `invalid_client`.
  - `403` (`LumoAuthPermissionDeniedError`): `origin_not_allowed`.
  - `404` (`LumoAuthNotFoundError`): `not_found` for an unknown organization.
  - `429` (`LumoAuthRateLimitError`): `rate_limited`. The `Retry-After` header gives the seconds to wait.

```php
use LumoAuth\Routes;

$methods = $lumo->http()->call(
    Routes::WEB_CHECK_EMAIL,
    json: [
        'email' => $email,
        'client_id' => 'your-client-id',
    ],
    auth: false,
);

if ($methods['magic_link_enabled'] ?? false) {
    // Offer "Email me a sign-in link".
} elseif ($methods['password_enabled'] ?? false) {
    // Show the password step.
}
```

### 2. The Default Delegation Scope Is Now `documents:read` (`lumoauth/lumoauth`)

LumoAuth writes agent capabilities, scopes and Ask actions as `<resource>:<action>`, such as `documents:read`.

- `Delegation::consentUrl()` now asks for `documents:read` when you pass no scopes. Earlier releases asked for `read:documents`.
- The method has a new doc comment that names this default.

---

## Upgrade Notes

- **The default delegation scope changed.** If your code calls `$lumo->delegation->consentUrl()` without scopes and expects `read:documents`, pass `['read:documents']`.
- **Write capabilities and Ask actions as `<resource>:<action>`.** LumoAuth refuses the dot form (`invoices.read`) when you register a capability, request a scope for its API or call `agents->ask()`. The SDK does not check this before it sends the request. The 1.5.0 README registered `invoices.read` and `invoices.send`. Write them as `invoices:read` and `invoices:send`. Permission slugs for `permissions->check()` keep the dot form, such as `document.edit`.
- **The request body for `Routes::WEB_CHECK_EMAIL` has changed.** The hosted page took form fields. The new endpoint takes the JSON body above. The earlier request never worked for an application, so no working code breaks.
- **`lumoauth/laravel` and `lumoauth/symfony-bundle` have no code changes in this release.** They still require `lumoauth/lumoauth` `^1.0`. If you install the SDK through one of them, `composer update lumoauth/laravel` or `composer update lumoauth/symfony-bundle` alone does not update `lumoauth/lumoauth`. To get the changes, run `composer update lumoauth/lumoauth`, or add `--with-dependencies`.
- No other breaking changes and no dependency changes in this release.

---

## Documentation & Tests

- Bumped `LumoAuth::VERSION` in `packages/lumoauth/src/LumoAuth.php` to `'1.6.0'`.
- The `LumoAuth` class doc comment now shows an organization API key as `lmk_…`.
- `README.md` and `packages/lumoauth/README.md` show `<resource>:<action>` in every example for Ask actions, capabilities and delegation scopes: `email:send`, `records:delete`, `invoices:read`, `documents:read`.
- `ResourcesTest` now checks that `consentUrl()` asks for `documents:read` when you pass no scopes. The agent tests use resource-first capabilities.
- `RoutesTest` compares `Routes.php` with `sdk-contract/routes.json`, and the contract names the new check-email path. The full suite passes (63 tests).
- Added the release notes for 1.5.0 (`release-notes/php-v1.5.0.md`).

---

## Commit Log (`php-v1.5.0..php-v1.6.0`)

- `3a14467` — `release: lumoauth/*@1.6.0`
- `49ce5ff` — `fix: update agent capabilities and permissions to use new naming conventions`
- `193d3fd` — `fix: update example API key and correct checkEmail endpoint path`
- `9baa74d` — `Merge branch 'main' of github-lumo:LumoAuth/sdk-php`
- `22970b6` — `feat: add release notes for LumoAuth PHP SDK v1.5.0 with updated magic link endpoint`
- `72149a2` — `Merge pull request #4 from LumoAuth/release/php-1.5.0`
