# LumoAuth PHP SDK v1.7.0 (`php-v1.7.0`)

**Release Date:** November 26, 2026  
**Tag:** `php-v1.7.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `1.7.0` |
| `lumoauth/laravel` | `1.7.0` |
| `lumoauth/symfony-bundle` | `1.7.0` |

All three packages have code changes.

The `poppy` calls need a LumoAuth server that has these three endpoints:

- `POST /orgs/{orgId}/api/v1/poppy/sessions/verify`
- `POST /orgs/{orgId}/api/v1/poppy/sessions/status`
- `POST /orgs/{orgId}/api/v1/poppy/sessions/end`

---

## Highlights & Fixes

### 1. The Symfony Bundle Loads Again (`lumoauth/symfony-bundle`)

The bundle of 1.6.0 could not be loaded. Two defects caused that:

- **The service definitions called a method that does not exist.** `LumoAuthBundle::loadExtension()` called `$container->service()`. Symfony has `service()` only as a function. The container build therefore stopped with an error as soon as the bundle was registered.
- **The configuration key was not `lumoauth`.** Symfony derived the key `lumo_auth` from the class name, but the README and the doc comment told you to write `lumoauth:`. Symfony refused a file with that key.

Both are fixed. The bundle now calls the `service()` function, and it sets the configuration key to `lumoauth`.

A new test loads the bundle into a Symfony container and checks the key `lumoauth` and the registered services, so a defect of this kind now fails the suite.

### 2. Verify Requests from Personal Agents (all three packages)

A personal agent that follows the [Personal Agent Protocol](https://personalagentprotocol.org) sends the `Poppy-Session` header to your own API, not to LumoAuth. The new `$lumo->poppy` namespace asks LumoAuth who such a request is from: the personal agent, its user, the Session, and the account when the request carries an access token.

- **Three calls.** `$lumo->poppy->verifyRequest()`, `$lumo->poppy->getSessionStatus()` and `$lumo->poppy->endSession()`.
- **The calls authenticate as a confidential application.** They send its client ID and client secret with HTTP Basic. They never send the API key or the token of the client. The allowed scopes of the application must include `poppy:verify`.
- **`LumoAuth` has two new arguments for these credentials:** `clientId:` and `clientSecret:`. Without them, the client reads `LUMOAUTH_CLIENT_ID` and `LUMOAUTH_CLIENT_SECRET`. Only the `poppy` calls use the values.
- **A rejection is a result, not an exception.** `verifyRequest()` returns a `PoppyVerification` with `active` set to `false`. Its `response` is a `PoppyResponse` with the status, the headers and the body for the personal agent. `$who->response->send()` sends it unchanged.
- **An SDK error is about your service.** `verifyRequest()` throws when LumoAuth cannot be reached, and when LumoAuth rejects your own application with 401, 403, 404 or 429. Never relay such an error to the personal agent. Answer with a 5xx status.
- **A malformed answer is never read as verified.** A 200 answer that is neither a verified result nor a complete rejection throws `LumoAuthError`.
- **Only the protocol's headers leave your server.** You may pass every header of the request. The SDK sends five: `Poppy-Session`, `Poppy-Version`, `Poppy-Extensions`, `Authorization` and `DPoP`. It also drops the query of the URL.

**Symfony.** The new attribute `#[RequirePoppySession]` goes on an action, or on a controller class to cover every action. The action takes the result as a `PoppyVerification` argument.

```yaml
# config/packages/lumoauth.yaml
lumoauth:
    org_id: '%env(LUMOAUTH_ORG_ID)%'
    client_id: '%env(LUMOAUTH_CLIENT_ID)%'
    client_secret: '%env(LUMOAUTH_CLIENT_SECRET)%'
    poppy:
        public_origin: 'https://shop.example.com'
```

```php
#[Route('/api/orders', methods: ['GET'])]
#[RequirePoppySession('orders:read')]
public function orders(PoppyVerification $who): JsonResponse
{
    return $this->json(['account' => $who->account->sub, 'agent' => $who->clientId]);
}
```

**Laravel.** The new route middleware `lumoauth.poppy` does the same. Every parameter is a scope that the operation needs. `RequirePoppySession::verification($request)` returns the result.

```php
Route::get('/orders', function (Request $request) {
    $who = RequirePoppySession::verification($request);

    return ['account' => $who->account->sub, 'agent' => $who->clientId];
})->middleware('lumoauth.poppy:orders:read');
```

Both helpers behave in the same way:

- **Verified request.** The action runs and gets the `PoppyVerification`. The result is also in the request attribute `lumoauth.poppy`.
- **Rejected request.** The action does not run. The personal agent gets the response that LumoAuth gave: its status, every header and its body.
- **SDK error.** The action does not run, and nothing is relayed. The framework answers 500.

**The public origin comes from your configuration.** A Session header names the address that the personal agent called. Set `poppy.public_origin` in Symfony, or `LUMOAUTH_POPPY_PUBLIC_ORIGIN` in Laravel. The helpers build the URL from that value and the path of the request as the client sent it. They never use the `Host` header or the `X-Forwarded-*` headers, and they never read the request body.

**Other frameworks.** `$lumo->poppy->guard($publicOrigin)` returns a `PoppyGuard`. It takes the public origin once and then the raw request target of each request. `verifyPsrRequest()` does the same for a PSR-7 request, and `$who->response->toPsrResponse()` builds the response to relay. The static method `Poppy::buildVerifyBody()` builds the request body without sending it.

**Sessions.** `getSessionStatus($personalAgent, $sid)` returns a `PoppySessionStatus` with the status `active`, `ended` or `unknown`. An unknown Session is a result, not an error. `endSession($personalAgent, $sid)` returns `false` when the Session had ended before, and throws `LumoAuthNotFoundError` for an unknown Session.

New classes in `LumoAuth\Resource`: `Poppy`, `PoppyGuard`, `PoppyVerification`, `PoppySession`, `PoppyAccount`, `PoppyResponse` and `PoppySessionStatus`. `Routes` has three new constants: `POPPY_VERIFY_REQUEST`, `POPPY_GET_SESSION_STATUS` and `POPPY_END_SESSION`.

### 3. Custom Domains (all three packages)

An organization can serve LumoAuth on its own domain, for example `https://auth.acme.com`. Before this release, the SDK put `/orgs/{orgId}` in every organization path. A custom domain does not serve such a path, so every call to it got 404. The new argument `customDomain:` fixes that.

```php
use LumoAuth\LumoAuth;

$lumo = new LumoAuth(
    customDomain: 'auth.acme.com',           // or 'https://auth.acme.com'
    apiKey: getenv('LUMOAUTH_API_KEY'),
);

if ($lumo->permissions->check('document.edit')) {
    echo "Allowed\n";
}

echo $lumo->issuer(), "\n";
// https://auth.acme.com
```

With a custom domain:

- **No path has the `/orgs/...` segment.** A path that never had the segment, such as `/api/v1/authz/check`, stays the same.
- **The organization ID is not needed.** When you pass `orgId` too, the SDK never puts it in a path.
- **The custom domain wins over `baseUrl`.** The SDK does not use the base URL for any request. `$lumo->baseUrl` is then the custom domain.
- **The issuer is the bare domain**, `https://auth.acme.com`. The new method `$lumo->issuer()` returns it. On the platform host it returns `https://app.lumoauth.dev/orgs/acme-corp/api/v1`.

| Where | How you set it |
| :--- | :--- |
| `new LumoAuth(...)` | `customDomain:`, or `LUMOAUTH_CUSTOM_DOMAIN` |
| Symfony | `lumoauth.custom_domain`, or `LUMOAUTH_CUSTOM_DOMAIN` |
| Laravel | `custom_domain` in `config/lumoauth.php`, or `LUMOAUTH_CUSTOM_DOMAIN` |

- **The value** is a host name or an `https://` origin. The SDK stores it as `https://auth.acme.com`, in lower case and without a trailing slash. `http://` is accepted only for `localhost`, `127.0.0.1` and `[::1]`. A value with a path, a query, a fragment or credentials throws `LumoAuthConfigError` when the client is created. With an empty value, no custom domain is set.
- **Every namespace follows the rule.** So do the addresses that the SDK builds: the sign-in URL of `auth->authorizationUrl()`, and the token endpoint and the signed URL of `AAuthClient`.
- **The framework helpers follow their client:** `LumoAuthAccessTokenHandler` and `#[RequirePoppySession]` in Symfony, and the `lumoauth.permission` and `lumoauth.poppy` middleware in Laravel.
- **New on the client:** `$lumo->issuer()` and the read-only property `$lumo->customDomain`. **New on `HttpClient`:** `customDomain()`, `issuer()`, `url($route, $pathParams)` and the static `normalizeCustomDomain()`.

**AAuth keeps the platform issuer.** LumoAuth names the AAuth issuer with the platform address on every host, for example `https://app.lumoauth.dev/orgs/acme-corp/api/v1`. An AAuth token carries that address as `iss`, and an agent token addresses it as the audience. So `AAuthClient` sends its requests to the custom domain, but it never builds the AAuth issuer from the domain.

- The new method `$aauth->issuer()` returns the AAuth issuer. With a custom domain it reads the `issuer` member of the document that `discoverIssuer()` fetches, and it keeps the value for later calls.
- The new fourth constructor argument `issuer:` of `AAuthClient` sets the issuer yourself.
- `$lumo->issuer()` is the issuer of OAuth and OpenID Connect only.

**Paths that you write yourself.** `$lumo->http()->orgPath('/some/endpoint')` returns `/orgs/acme-corp/api/v1/some/endpoint` on the platform host and `/api/v1/some/endpoint` on a custom domain. A path that starts with the segment of the client's own organization still works, because the SDK removes the segment when the client has that `orgId`.

**The generated client cannot use a custom domain.** Its paths carry `/orgs/{orgId}`, so `$lumo->api()` throws `LumoAuthConfigError` on a client with a custom domain. Create a second client without `customDomain` for the generated client. The platform address of an organization keeps working next to its custom domain.

### 4. Laravel 10 Is No Longer Supported (`lumoauth/laravel`)

`lumoauth/laravel` now requires `illuminate/*` `^11.0 || ^12.0`. Earlier releases also allowed `^10.0`.

- Composer refuses to install Laravel 10 because of its security advisories, so the package could not be tested with it.
- Laravel 11 and 12 need PHP 8.2 or later. The package still declares `php: ^8.1`, but it installs only with PHP 8.2 or later.
- `lumoauth/lumoauth` and `lumoauth/symfony-bundle` still support PHP 8.1.

---

## Upgrade Notes

- **Update `lumoauth/lumoauth` together with a framework package.** `lumoauth/laravel` and `lumoauth/symfony-bundle` 1.7.0 pass `clientId`, `clientSecret` and `customDomain` to the core client. They still declare `lumoauth/lumoauth` `^1.0`, so Composer does not force the update. With a core package older than 1.7.0, the client cannot be created. Run `composer update lumoauth/lumoauth lumoauth/laravel`, or `composer update lumoauth/lumoauth lumoauth/symfony-bundle`.
- **Symfony: write the configuration under `lumoauth:`.** If you worked around the 1.6.0 defect with the key `lumo_auth:`, rename it.
- **Laravel 10: stay on `lumoauth/laravel` 1.6.0, or move to Laravel 11 or 12.** Composer keeps 1.6.0 for a Laravel 10 application.
- **Nothing changes for a client without a custom domain.** Every address on the LumoAuth host is the same as in 1.6.0.
- **If your organization has a custom domain, pass it as `customDomain`, not as `baseUrl`.** A client that gets the domain as `baseUrl` still sends `/orgs/...` paths, and the domain answers 404.
- **Check your environment for the new variables.** The client reads `LUMOAUTH_CUSTOM_DOMAIN`, `LUMOAUTH_CLIENT_ID` and `LUMOAUTH_CLIENT_SECRET`. A custom domain that is set wins over `baseUrl`, also when you pass `baseUrl` in code.
- **Laravel: a published `config/lumoauth.php` needs no change.** The package still reads the new variables. Publish the file again to see the new keys.
- **To use the `poppy` namespace, set up a confidential application.** Add `poppy:verify` to its allowed scopes under **Applications**, and pass its client ID and client secret. Without both values, every `poppy` call throws `LumoAuthConfigError` and sends nothing.
- **Set the public origin to the address that personal agents call.** Add the base path if your API has one. With a wrong value, every personal agent is rejected with `invalid_session`, and the description names the URL (`htu`).
- **Verify each request once.** A Session header is good for one verification. Pass the `PoppyVerification` on to your own services. A service that checks one request in several places sets `allowReplay`.
- **`$lumo->api()` throws on a client with a custom domain.** Use a second client without `customDomain` for the generated client.
- `LumoAuth::VERSION` is now `'1.7.0'`.
- No change to the runtime dependencies of `lumoauth/lumoauth` and `lumoauth/symfony-bundle`.

---

## Documentation & Tests

- `README.md` has two new guides: "Use a custom domain" and "Verify requests from personal agents". It also has a reference table for `$lumo->poppy`, a new row in the credentials table and six new rows in the troubleshooting table.
- `packages/symfony-bundle/README.md` and `packages/laravel/README.md` each have the same two sections, with the options of the helper and a table of the outcomes.
- No README names an SDK version any more. Each one points to Packagist and to this folder.
- **The framework tests now run.** Symfony and Laravel are development dependencies of the repository, and the root `composer.json` autoloads both framework packages. Before, the suite covered only the core package.
- **The suite installs on PHP 8.1.** The root `composer.json` allows PHPUnit `^10.5 || ^11.0`. On PHP 8.1 the 11 Laravel tests are skipped, because Laravel needs PHP 8.2.
- Added `PoppyTest`. It runs every case of `vectors/poppy-verification.json` from the SDK contract: the request body, the verified and rejected answers, the malformed answers, and the two Session calls.
- Added `CustomDomainTest`. It runs every case of `vectors/custom-domain.json` from the SDK contract: every route in both forms, the derived addresses, the AAuth issuer and the accepted and refused values.
- Added `SymfonyRequirePoppySessionTest` and `LaravelRequirePoppySessionTest`. They run each helper inside its framework. They cover the three outcomes, the relay of a rejection, the public URL under a path prefix and a custom domain.
- The suite has 121 tests. On PHP 8.4 all of them pass and none is skipped.
- Fixed the CI workflow (`.github/workflows/ci.yml`):
  - It checked out the contract repository outside the workspace, which `actions/checkout` does not allow. The contract tests therefore never ran. The checkout now goes into a subdirectory.
  - The PHP 8.1 job removes Laravel before it installs.
  - A new step runs `composer validate`.
- Added the release notes for 1.6.0 (`release-notes/php-v1.6.0.md`).

---

## Commit Log (`php-v1.6.0..php-v1.7.0`)

- `d4a48e0` — `release: lumoauth/*@1.7.0`
- `45766fe` — `feat: Enhance LumoAuth Symfony bundle with Poppy session verification`
- `c167470` — `Merge branch 'main' of github-lumo:LumoAuth/sdk-php`
- `5c6e239` — `feat: add release notes for LumoAuth PHP SDK v1.6.0 with updated checkEmail endpoint and delegation scope`
- `740483d` — `Merge pull request #5 from LumoAuth/release/php-1.6.0`
