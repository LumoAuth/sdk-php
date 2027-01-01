# lumoauth/symfony-bundle

The LumoAuth bundle for Symfony 6.4, 7 and 8. It does three things:

- It registers the `LumoAuth\LumoAuth` client as a service that you can autowire.
- It provides `LumoAuthAccessTokenHandler`, which lets the Symfony security component
  accept bearer tokens from LumoAuth on your API.
- It provides the `#[RequirePoppySession]` attribute, which verifies the requests that
  personal agents send to your API.

The bundle builds on the core SDK, [`lumoauth/lumoauth`](../lumoauth/README.md). That
package documents the namespaces, credentials, scopes and errors.

**Support level: maintained.** The bundle and the core SDK keep the whole API of the shared
SDK contract, and they get security fixes. New agent features arrive first in the
[JS/TS](https://github.com/lumoauth/sdk-js) and [Python](https://github.com/lumoauth/sdk-python)
SDKs, which have full support. New helper features arrive here later, or on request.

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
| `http_client` | `null` | Service ID of a PSR-18 client. When it is `null`, the SDK finds one. A Symfony or Guzzle client follows no redirect for the SDK, whatever its options say. |
| `user_identifier_claim` | `sub` | The claim of the access token that becomes the user identifier in Symfony |
| `audience` | `LUMOAUTH_AUDIENCE` | The Resource URI of your API, such as `https://api.example.com`. The access token handler needs it, and accepts only a token whose `aud` contains it. See [Accept bearer tokens from LumoAuth](#accept-bearer-tokens-from-lumoauth). |
| `required_scopes` | `[]` | Scopes that every request to the access token handler must carry |
| `require_dpop` | `false` | `true` refuses every access token that is not DPoP-bound |
| `public_origin` | `null` | The public origin of your API, for an application behind a proxy. The address in a DPoP proof is compared with it. |
| `resource_metadata` | `null` | The address where your API serves its protected resource metadata (RFC 9728). Every 401 of `LumoAuthEntryPoint` and `LumoAuthAuthenticationFailureHandler` then names it. |
| `key_cache` | `cache.app` | The PSR-6 pool that keeps the organization's signing keys and the used DPoP proofs between requests. Used when the service exists; `null` turns it off. |
| `permission_voter` | `true` | Registers `LumoAuthPermissionVoter` |
| `subject_resolver` | `null` | Service ID of a `LumoAuthSubjectResolverInterface`. It gives the voter the LumoAuth user ID of a user of your own application. See [Users of your own application](#users-of-your-own-application). |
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
about the user who created the key. To check the user of a LumoAuth access token, pass the
`sub` claim as `userId:`:

```php
use LumoAuth\Symfony\Security\LumoAuthUser;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

public function edit(#[CurrentUser] LumoAuthUser $user): Response
{
    $allowed = $this->lumo->permissions->check('document.edit', userId: $user->getClaims()['sub']);
    // …
}
```

Never pass `getUserIdentifier()` of another user class. It is a name or an email address
of your application, and not a LumoAuth user ID.

The API key needs the `authz:check` scope for this. Without it, LumoAuth answers 403
`INSUFFICIENT_PERMISSIONS`. You can also call LumoAuth with the user's own access token:

```php
$asUser = new LumoAuth(orgId: 'acme-corp', tokenProvider: fn () => $accessToken);
$asUser->permissions->check('document.edit');
```

## Accept bearer tokens from LumoAuth

`LumoAuthAccessTokenHandler` works with the security component's `access_token`
authenticator. It accepts a LumoAuth access token only when the token was issued for
your API.

**Set the audience first.** The audience is the Resource URI of your API: the value that
a client sends as `resource` when it asks for a token. LumoAuth writes it into the `aud`
claim of the token.

```dotenv
LUMOAUTH_AUDIENCE=https://api.example.com
```

The handler needs the audience. Without it the handler throws `LumoAuthConfigError` when
Symfony creates it, and the message says what to set. No setting switches the audience
check off. An application that uses only the API client does not need the audience.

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
                token_extractors: LumoAuth\Symfony\Security\LumoAuthAccessTokenExtractor
                failure_handler: LumoAuth\Symfony\Security\LumoAuthAuthenticationFailureHandler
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

The handler verifies each token locally, with no call to LumoAuth per request. It checks
these things:

- The token is a JWT whose `typ` header is `at+jwt`, or `application/at+jwt`, which is
  the long name of the same type. An ID token, a transaction
  token and an opaque token are refused. Set the access token format of the clients'
  application to JWT.
- The signature matches a key of your organization. The handler keeps the keys in
  `cache.app`.
- The issuer is your organization, and `aud` contains your audience. A token for another
  API of your organization is refused, and so is a token for LumoAuth's own API.
- The token has not expired, and it is not a test token.
- A DPoP-bound token comes with `Authorization: DPoP …` and a `DPoP` proof of this
  request. The proof must be at most 60 seconds old and at most 60 seconds ahead of the
  clock, and its `jti` must have 16 to 512 characters. The handler accepts each proof
  once. It keeps the used proofs in `cache.app`, so every PHP process refuses a proof
  that another process has seen.
- A token that is bound to something other than a DPoP key, such as a client certificate,
  is refused.

The handler never asks the UserInfo endpoint whether a token is valid. A token is not
checked for revocation before it expires. Call `$lumo->auth->introspect()` where that
matters.

| Request | Answer |
|---|---|
| No token | 401 with `WWW-Authenticate: Bearer realm="api"`, from `LumoAuthEntryPoint` |
| A refused token | 401 with `error="invalid_token"`. The scheme is `DPoP` for a DPoP-bound token. |
| A required scope is missing | 403 with `error="insufficient_scope"` and the scope list |
| The keys cannot be read | 503 with `Cache-Control: no-store`. No token is accepted, and Symfony logs the cause. |

The answer to a refused token is always the same text. It does not say which check
failed, and it never contains the token. `LumoAuthAuthenticationFailureHandler` sends the
`DPoP` scheme and the 403. Without it Symfony answers every refusal with 401 and the
`Bearer` scheme, and the token is refused in both cases.

**The user.** `LumoAuthUserProvider` keeps no users. It builds a `LumoAuthUser` from the
verified claims of the token and from nothing else:

```php
$user->getSub();                 // the subject: a user ID, or agent_agt_… for an agent
$user->hasScope('orders:read');  // scopes compare exactly
$user->clientId();
$user->isAgent();                // true only for an agent token
$user->agentId();                // agt_… or null
$user->act();                    // the actor chain of a delegated token, or null
$user->tokenRoles();             // the roles claim of the token
$user->capabilities();
$user->authorizationDetails();
$user->token();                  // the raw token, for calls that your API makes as the caller
```

`getRoles()` stays the list of Symfony roles (`ROLE_USER`). The raw token is left out of
`dump()`, `var_dump()` and serialization. Your own provider works too: it loads the user
by the identifier, and the badge carries the verified claims as attributes.

In a firewall with a session, the user is valid until the access token expires. At the
next request after that, Symfony signs the user out. Use `stateless: true` for an API.

**More options** in `config/packages/lumoauth.yaml`:

```yaml
lumoauth:
    audience: '%env(LUMOAUTH_AUDIENCE)%'
    required_scopes: ['orders:read']    # every request must carry them
    require_dpop: true                  # refuse a token that is not DPoP-bound
    public_origin: 'https://api.example.com'
    resource_metadata: 'https://api.example.com/.well-known/oauth-protected-resource'
```

Set `public_origin` when the application sits behind a proxy and does not see the public
address. The handler then compares the address in a DPoP proof with this origin and the
request path. With trusted proxies configured in Symfony, you do not need it.

Set `resource_metadata` to the address where your API serves its protected resource
metadata (RFC 9728). Every 401 of the entry point and of the failure handler then
carries it, and a client reads there which authorization server issues tokens for your
API:

```text
WWW-Authenticate: Bearer realm="api", resource_metadata="https://api.example.com/.well-known/oauth-protected-resource"
```

The value must be a full `http` or `https` address. Another value throws
`LumoAuthConfigError` when Symfony creates the handler.

**Permissions.** `LumoAuthPermissionVoter` answers `isGranted()` for an attribute in the
form of a LumoAuth permission (lower case with a dot, such as `documents.edit`) and no
subject. It asks LumoAuth with the API key whether the person holds the permission, so
the key needs the `authz:check` scope. It grants only when LumoAuth answers with
`allowed` as the boolean `true`. It abstains on roles, on other attributes and on checks
with a subject. Set `permission_voter: false` to leave it out.

The person is the `sub` claim of the `LumoAuthUser`, also when `user_identifier_claim`
names another claim.

<a id="users-of-your-own-application"></a>
**Users of your own application.** A user of another class, for example from your
database, has no LumoAuth user ID. The voter then denies the permission, does not ask
LumoAuth, and writes a notice to the log. When your application stores the LumoAuth user
ID of its users, write a service that returns it:

```php
use LumoAuth\Symfony\Security\LumoAuthSubjectResolverInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class LumoAuthSubject implements LumoAuthSubjectResolverInterface
{
    public function subjectOf(UserInterface $user): ?string
    {
        return $user instanceof User ? $user->getLumoAuthSub() : null;
    }
}
```

```yaml
lumoauth:
    subject_resolver: App\Security\LumoAuthSubject
```

Return the `sub` that you stored when the user signed in with LumoAuth, and `null` for a
user without one. Do not return a user name, an email address or an ID of your database.

Every vote is one request to LumoAuth. The voter keeps no answer, so a permission that
was revoked stops working at the next check.

When LumoAuth gives no decision, the request does not pass, and the caller does not get
403 as if the person lacked the permission. The voter records the failure on the
request, and `LumoAuthUpstreamFailureListener` answers the denial of a guarded route
(`#[IsGranted]`, `denyAccessUnlessGranted()`, `access_control`):

| What happened at LumoAuth | Answer to the caller |
|---|---|
| The person holds the permission | The request continues |
| The person lacks the permission, LumoAuth does not know the person, or the user has no LumoAuth user ID | 403 |
| No connection, a timeout, a status 5xx or 429 | 503 `temporarily_unavailable`, with `Retry-After` when LumoAuth sent a 429 with a whole number of seconds |
| LumoAuth refused the API key or the request, or its answer could not be read | 502 `server_error` |

Both answers carry `Cache-Control: no-store` and a fixed text. They never hold
LumoAuth's message or status, and the voter writes the cause to the log at warning
level. A client that asks for HTML gets the error page of your application for the
status. Every other client gets a JSON body with `error` and `error_description`. A
502 means that your application must be repaired, for example an API key without the
`authz:check` scope. `is_granted()` in a template, outside a guard, just gets "no". A
configuration error of the SDK (`LumoAuthConfigError`) is thrown, and Symfony answers
500.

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
