# lumoauth/symfony-bundle

The LumoAuth bundle for Symfony 6.4, 7 and 8. It does three things:

- It registers the `LumoAuth\LumoAuth` client as a service that you can autowire.
- It provides `LumoAuthAccessTokenHandler`, which lets the Symfony security component
  accept bearer tokens from LumoAuth on your API.
- It provides the `#[RequirePoppySession]` attribute, which verifies the requests that
  personal agents send to your API.

The bundle builds on the core SDK, [`lumoauth/lumoauth`](../lumoauth/README.md). That
package documents the namespaces, credentials, scopes and errors.

## Install

```bash
composer require lumoauth/symfony-bundle
```

The command installs the latest version.
[Packagist](https://packagist.org/packages/lumoauth/symfony-bundle) lists the versions.
It also installs `symfony/http-client` and `nyholm/psr7`: the SDK sends its requests
through a PSR-18 client, and finds Symfony's own client and these factories by itself.
To use another client, set `http_client` to the ID of a PSR-18 client service.

Add the bundle to `config/bundles.php`. Symfony Flex does not do it for this package,
because the package has no Flex recipe:

```php
// config/bundles.php
return [
    // …
    LumoAuth\Symfony\LumoAuthBundle::class => ['all' => true],
];
```

## Configuration

The bundle reads the environment by default, so `.env` is often enough:

```dotenv
LUMOAUTH_URL=https://app.lumoauth.dev
LUMOAUTH_ORG_ID=acme-corp
LUMOAUTH_API_KEY=lmk_…
```

To set the values in YAML, create `config/packages/lumoauth.yaml`:

```yaml
lumoauth:
    url: '%env(LUMOAUTH_URL)%'
    org_id: '%env(LUMOAUTH_ORG_ID)%'
    api_key: '%env(LUMOAUTH_API_KEY)%'
```

| Key | Default | Meaning |
|---|---|---|
| `url` | `LUMOAUTH_URL`, else `https://app.lumoauth.dev` | LumoAuth URL for your region (EU: `https://eu.app.lumoauth.dev`) |
| `org_id` | `LUMOAUTH_ORG_ID` | Organization slug. Not needed with `custom_domain`. |
| `custom_domain` | `LUMOAUTH_CUSTOM_DOMAIN` | The organization's own domain, such as `auth.acme.com`. It replaces `url`. See [Use a custom domain](#use-a-custom-domain). |
| `api_key` | `LUMOAUTH_API_KEY` | Organization API key, sent as `X-API-Key` |
| `http_client` | `null` | Service ID of a PSR-18 client. When it is `null`, the SDK finds one. |
| `user_identifier_claim` | `sub` | The userinfo claim that becomes the user identifier in Symfony |
| `audience` | `LUMOAUTH_AUDIENCE` | The identifier of your API, such as `https://api.example.com`. When it is set, the access-token handler verifies access tokens locally and accepts only those whose `aud` names it. |
| `key_cache` | `cache.app` | The PSR-6 pool that keeps the organization's signing keys between requests (local verification). Used when the service exists; `null` turns it off. |
| `permission_voter` | `true` | Registers `LumoAuthPermissionVoter` |
| `client_id` | `LUMOAUTH_CLIENT_ID` | Client ID of a confidential application whose allowed scopes include `poppy:verify` |
| `client_secret` | `LUMOAUTH_CLIENT_SECRET` | Client secret of that application |
| `poppy.public_origin` | `LUMOAUTH_POPPY_PUBLIC_ORIGIN` | The address that personal agents call, such as `https://shop.example.com`. `#[RequirePoppySession]` needs it. |

## Use a custom domain

An organization can serve LumoAuth on its own domain, for example
`https://auth.acme.com`. Set `custom_domain` instead of `url` and `org_id`:

```yaml
# config/packages/lumoauth.yaml
lumoauth:
    custom_domain: 'auth.acme.com'
    api_key: '%env(LUMOAUTH_API_KEY)%'
```

The bundle also reads `LUMOAUTH_CUSTOM_DOMAIN` when the key is not set. With a custom
domain:

- The client sends every request to the domain, and `url` is not used.
- The organization ID is not needed, and no path has an `/orgs/...` segment.
- The issuer of OAuth and OpenID Connect is the bare domain, `https://auth.acme.com`.
  `$lumo->issuer()` returns it.
- `LumoAuthAccessTokenHandler` and `#[RequirePoppySession]` call the domain too.

A value with a path, a query, a fragment or credentials throws `LumoAuthConfigError`
when Symfony creates the client.

## Use the client

Autowire `LumoAuth\LumoAuth`. The service is also available under the ID `lumoauth`.

```php
use LumoAuth\LumoAuth;

final class DocumentController
{
    public function __construct(private readonly LumoAuth $lumo) {}

    public function edit(): Response
    {
        if (!$this->lumo->permissions->check('document.edit')) {
            throw new AccessDeniedHttpException();
        }
        // …
    }
}
```

The configured client uses the organization API key. A permission check with that key is
about the user who created the key. To check a signed-in user, pass the user's LumoAuth
user ID as `userId:`. With the default `user_identifier_claim` of `sub`, that ID is the
Symfony user identifier:

```php
$lumo->permissions->check('document.edit', userId: $this->getUser()->getUserIdentifier());
```

The API key needs the `authz:check` scope for this. Without it, LumoAuth answers 403
`INSUFFICIENT_PERMISSIONS`. If you set `user_identifier_claim` to another claim, such as
`email`, the identifier is no longer a LumoAuth user ID. In that case, call LumoAuth with
the user's own access token instead:

```php
$asUser = new LumoAuth(orgId: 'acme-corp', tokenProvider: fn () => $accessToken);
$asUser->permissions->check('document.edit');
```

## Accept bearer tokens from LumoAuth

`LumoAuthAccessTokenHandler` works with the security component's `access_token`
authenticator. Set `audience` to your API's identifier, the `resource` that clients ask
tokens for: the handler then verifies each token locally, with no call to LumoAuth per
request. It checks the signature against the organization's keys (kept in `cache.app`),
`typ: at+jwt`, the issuer, `aud`, the expiry, test tokens, and for a DPoP-bound token the
`DPoP` proof of the current request. Without `audience` it calls the LumoAuth userinfo
endpoint with the token, which also accepts tokens for another API. It returns a user
badge whose identifier is the `sub` claim, or the claim set in `user_identifier_claim`.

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
    access_control:
        - { path: ^/api, roles: IS_AUTHENTICATED }
```

```php
use LumoAuth\Symfony\Security\LumoAuthUser;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('documents.edit')]
public function edit(string $id, #[CurrentUser] LumoAuthUser $user): JsonResponse
{
    return new JsonResponse(['document' => $id, 'by' => $user->getSub()]);
}
```

- `LumoAuthUserProvider` keeps no users: it gives a `LumoAuthUser` with the identifier
  and the userinfo claims (`getSub()`, `getClaims()`). Your own provider works too: it
  loads the user by the identifier, and the badge carries every userinfo claim as
  attributes.
- `LumoAuthPermissionVoter` answers `isGranted()` for an attribute in the form of a
  LumoAuth permission (lower case with a dot, such as `documents.edit`) and no subject.
  It asks LumoAuth with the API key whether the person holds the permission, so the key
  needs the `authz:check` scope. It abstains on roles, on other attributes and on checks
  with a subject, and denies when LumoAuth cannot be reached. Set `permission_voter:
  false` to leave it out.
- A request without a token gets 401 with `WWW-Authenticate: Bearer realm="api"` from
  `LumoAuthEntryPoint`. An invalid or expired token causes a `BadCredentialsException`,
  and Symfony answers 401 with `error="invalid_token"`. When LumoAuth or its keys cannot
  be reached, no token is accepted: the request ends with 503 (`Cache-Control: no-store`),
  and Symfony logs the cause.
- **With `audience`.** Only JWT access tokens are accepted: set the access token format
  of the clients' application to JWT. The badge then carries the token's claims (`sub`,
  `scope`, `client_id`, …), not the profile from userinfo. A token is not checked for
  revocation before it expires; introspect it (`$lumo->auth->introspect()`) where that
  matters.
- **DPoP-bound tokens.** The default header extractor reads `Authorization: Bearer` only.
  For clients that send `Authorization: DPoP …`, define a service of
  `Symfony\Component\Security\Http\AccessToken\HeaderAccessTokenExtractor` with the
  arguments `'Authorization'` and `'DPoP'`, and list its id next to `header` in
  `access_token.token_extractors`. The handler reads the method, the URL
  and the `DPoP` header of the current request; behind a proxy, configure trusted proxies
  so that the URL is the one that the client called.

## Verify requests from personal agents

A personal agent is an AI assistant that acts for one person, and it sends a
`Poppy-Session` header to your API, as the Personal Agent Protocol defines.
`#[RequirePoppySession]` asks LumoAuth to verify that header before the action runs. The
action then gets the personal agent, the user, the Session and the account of the request.

The bundle authenticates these calls as one of your organization's confidential
applications. The application needs the `poppy:verify` scope among its allowed scopes.
Set its credentials and the public origin of your API:

```yaml
# config/packages/lumoauth.yaml
lumoauth:
    org_id: '%env(LUMOAUTH_ORG_ID)%'
    client_id: '%env(LUMOAUTH_CLIENT_ID)%'
    client_secret: '%env(LUMOAUTH_CLIENT_SECRET)%'
    poppy:
        public_origin: 'https://shop.example.com'
```

Put the attribute on an action, or on a controller class to cover every action:

```php
<?php
// src/Controller/ShopApiController.php

namespace App\Controller;

use LumoAuth\Resource\PoppyVerification;
use LumoAuth\Symfony\Poppy\RequirePoppySession;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

final class ShopApiController extends AbstractController
{
    // A signed-out operation: every verified personal agent may call it.
    #[Route('/api/catalog', methods: ['GET'])]
    #[RequirePoppySession]
    public function catalog(PoppyVerification $who): JsonResponse
    {
        return $this->json([
            'products' => ['stormline-shell-m', 'trail-socks-3'],
            'session' => $who->session->id,       // store a cart under this ID
            'signed_in' => $who->signedIn,
        ]);
    }

    // An account operation: the access token must carry the scope.
    #[Route('/api/orders', methods: ['GET'])]
    #[RequirePoppySession('orders:read')]
    public function orders(PoppyVerification $who): JsonResponse
    {
        return $this->json([
            'account' => $who->account->sub,      // the user in your LumoAuth organization
            'agent' => $who->clientId,
        ]);
    }
}
```

| Argument of the attribute | Meaning |
|---|---|
| `requiredScope` | The scopes that the operation needs, as a string or a list. Leave it out for a signed-out operation. |
| `resource` | The resource identifier of your service, when it takes only tokens that were issued for it |
| `allowReplay` | `true` accepts a Session header that was verified before. The default is `false`. |

An attribute on an action replaces the attribute on its class.

| Situation | What happens |
|---|---|
| LumoAuth verifies the request | The action runs. It takes the result as a `PoppyVerification` argument. The result is also in the request attribute `lumoauth.poppy` (`PoppyGuard::REQUEST_ATTRIBUTE`). |
| LumoAuth rejects the request | The action does not run. The personal agent gets the response that LumoAuth gave: its status, every header and its body. Symfony's error page is not used. |
| The SDK throws an error | The action does not run, and nothing is relayed. The personal agent gets `503` `temporarily_unavailable` with `Cache-Control: no-store`, and the cause is logged as a warning through the `logger` service. This happens when LumoAuth cannot be reached, when the protocol is switched off for the organization (404), and when LumoAuth rejects your own application with 401, 403 or 429. |
| `poppy.public_origin` is missing | A protected action throws `LumoAuthConfigError`, and Symfony answers 500. A malformed value fails every request. |

- **The public origin comes from configuration.** The bundle builds the URL from
  `poppy.public_origin` and the path of the request as the client sent it
  (`getRequestUri()`). It never uses the `Host` header or the `X-Forwarded-*` headers. The
  path includes the base URL when the application runs under a path prefix.
- **Only the protocol's headers are sent to LumoAuth:** `Poppy-Session`, `Poppy-Version`,
  `Poppy-Extensions`, `Authorization` and `DPoP`. The bundle never reads the request body.
- **One verification for each request.** A Session header is good for one verification.
  Pass the `PoppyVerification` on to your own services.

To verify a request yourself, call the core SDK and relay a rejection with
`PoppyRefusalResponse`:

```php
use LumoAuth\LumoAuth;
use LumoAuth\Symfony\Poppy\PoppyRefusalResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

public function returnOrder(Request $request, LumoAuth $lumo): Response
{
    $who = $lumo->poppy->guard('https://shop.example.com')->verify(
        $request->getRealMethod(),
        $request->getRequestUri(),
        $request->headers->all(),
        requiredScope: 'orders:write',
    );
    if (!$who->active) {
        return PoppyRefusalResponse::from($who);
    }
    // …
}
```

The core SDK also looks up and ends Sessions: `$lumo->poppy->getSessionStatus()` and
`$lumo->poppy->endSession()`. See the
[full guide](../../README.md#verify-requests-from-personal-agents) and the LumoAuth
documentation: [Session verification](https://docs.lumoauth.dev/agents/personal-agent-protocol-verify).

## More

- Core SDK guide: [`lumoauth/lumoauth`](../lumoauth/README.md)
- Full guide and troubleshooting: [sdk-php README](../../README.md)

## Licence

MIT
