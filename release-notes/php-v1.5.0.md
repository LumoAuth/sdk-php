# LumoAuth PHP SDK v1.5.0 (`php-v1.5.0`)

**Release Date:** November 13, 2026  
**Tag:** `php-v1.5.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `1.5.0` |
| `lumoauth/laravel` | `1.5.0` |
| `lumoauth/symfony-bundle` | `1.5.0` |

Only `lumoauth/lumoauth` has code changes. The other two packages move to `1.5.0` so that all three keep the same version.

This release needs a LumoAuth server that has the endpoint `POST /orgs/{orgId}/api/v1/oauth/magic-link`.

---

## Fixes

### The Route `web.magicLink` Now Points to the Endpoint for Applications (`lumoauth/lumoauth`)

`Routes::WEB_MAGIC_LINK` (`web.magicLink`) used to point to `POST /orgs/{orgId}/magic-link`. That address is the form endpoint of the hosted login page. It accepts a request only from the hosted page itself, so it refused every request that an application sent.

The route now points to `POST /orgs/{orgId}/api/v1/oauth/magic-link`. This endpoint is made for applications that render their own sign-in form. The change is in `packages/lumoauth/src/Routes.php`, which is generated from `sdk-contract/routes.json`.

The PHP SDK has no method that calls this route. The change matters only if your code calls the route itself, for example with `$lumo->http()->call(Routes::WEB_MAGIC_LINK, ...)` or `Routes::path(Routes::WEB_MAGIC_LINK, ...)`.

How the endpoint works:

- **The request is JSON.** The body has two required fields, `email` and `client_id`. `client_id` must be an active application of the organization.
- **Two fields are optional.**
  - `return_to` is the page of your app where the person goes after signing in. It must be an absolute `https` URL (`http` only on localhost) with at most 1,024 characters. Its origin must be an allowed origin of the application or the origin of one of its redirect URIs.
  - `captcha_token` is the token of the CAPTCHA widget. The server needs it when the organization protects sign-in link requests with a CAPTCHA.
- **Send no credential.** The endpoint refuses a request that carries an access token or an API key. Pass `auth: false`.
- **The server checks the origin.** A request from a browser must come from one of the allowed origins of the application. A request from your PHP server sends no `Origin` header and passes this check.
- **The answer is `{"status": "sent"}`.** The answer is the same whether or not the address belongs to an account.
- **A refusal throws a `LumoAuthApiError`.** `$e->errorCode` holds the reason that the server gave:
  - `400` (`LumoAuthApiError`): `invalid_request`, `invalid_client`, `invalid_return_to`, `captcha_required` or `captcha_failed`.
  - `403` (`LumoAuthPermissionDeniedError`): `origin_not_allowed`.
  - `404` (`LumoAuthNotFoundError`): `not_found` for an unknown organization, or `magic_link_disabled`.
  - `429` (`LumoAuthRateLimitError`): `rate_limited`.

```php
use LumoAuth\Routes;

$lumo->http()->call(
    Routes::WEB_MAGIC_LINK,
    json: [
        'email' => $email,
        'client_id' => 'your-client-id',
        'return_to' => 'https://app.example.com/signed-in',
    ],
    auth: false,
);
```

The link opens a confirmation page at LumoAuth. After the person confirms, LumoAuth signs them in and sends them to `return_to`. Start your normal authorization flow on that page. LumoAuth then issues a code without showing its login page.

The comment above the `webauth` constants in `Routes.php` now reads "Sign-in helpers for applications that render their own sign-in form".

---

## Upgrade Notes

- **Switch sign-in links on for the organization.** Without this setting, the server answers `magic_link_disabled`.
- **The request body has changed.** The hosted form took form fields and a CSRF token. The new endpoint takes the JSON body above. If you built a request on `Routes::WEB_MAGIC_LINK`, update the body. The earlier request never worked for an application, so no working code breaks.
- **`lumoauth/laravel` and `lumoauth/symfony-bundle` have no code changes in this release.** They still require `lumoauth/lumoauth` `^1.0`. If you install the SDK through one of them, `composer update lumoauth/laravel` or `composer update lumoauth/symfony-bundle` alone does not update `lumoauth/lumoauth`. To get the new route, run `composer update lumoauth/lumoauth`, or add `--with-dependencies`.
- No other breaking changes and no dependency changes in this release.

---

## Documentation & Tests

- Bumped `LumoAuth::VERSION` in `packages/lumoauth/src/LumoAuth.php` to `'1.5.0'`.
- No tests were added. `RoutesTest` compares `Routes.php` with `sdk-contract/routes.json`, and the contract names the new path. The full suite passes (63 tests).
- The READMEs do not mention the route, so they did not change.

---

## Commit Log (`php-v1.4.0..php-v1.5.0`)

- `dd734f0` — `release: lumoauth/*@1.5.0`
- `025659c` — `fix: update webauth comments and correct magic link API route`
- `1606ab4` — `Merge branch 'main' of github-lumo:LumoAuth/sdk-php`
- `c821030` — `feat: add release notes for LumoAuth PHP SDK v1.4.0 with token and cost usage reporting`
- `18ec4b9` — `Merge pull request #3 from LumoAuth/release/php-1.4.0`
