# LumoAuth PHP SDK

The LumoAuth PHP SDK lets a PHP application ask [LumoAuth](https://lumoauth.dev) who may
do what. It checks role-based permissions, relationships (Zanzibar) and attribute-based
policies (ABAC). It signs users in with OAuth 2.1, also on devices without a browser and
on another device (CIBA). It checks the tokens that your API receives, locally or by
introspection. It gives AI agents an identity with capabilities, an agent client, human
approvals, just-in-time (JIT) permissions, the token vault and signed requests (AAuth).

This repository holds three Composer packages:

| Package | Composer name | What it gives you |
|---|---|---|
| [`packages/lumoauth`](packages/lumoauth) | `lumoauth/lumoauth` | The core SDK: the `LumoAuth` client, the `LumoAuthAgent` client, the token verifiers, the signers (client assertions, DPoP proofs, request objects), request signing for AAuth, and the error classes. Works in any PHP 8.1+ application. |
| [`packages/symfony-bundle`](packages/symfony-bundle) | `lumoauth/symfony-bundle` | Symfony configuration, an autowired `LumoAuth` service, a token handler for the security component, and the `#[RequirePoppySession]` attribute. |
| [`packages/laravel`](packages/laravel) | `lumoauth/laravel` | A Laravel service provider, the `LumoAuth` facade, and the `lumoauth.permission` and `lumoauth.poppy` route middleware. |

All of the LumoAuth SDKs are built against one shared contract
([`sdk-contract`](../sdk-contract)). They use the same namespaces, the same error
classes and the same environment variables. Their AAuth signatures are also identical
byte for byte.

**Support level: maintained.** The three packages keep the whole API of that contract, and
they get security fixes. New agent features arrive first in the [JS/TS](../sdk-js) and
[Python](../sdk-python) SDKs, which have full support. New helper features arrive here
later, or on request.

## Contents

- [Requirements](#requirements)
- [Install](#install)
- [Quick start](#quick-start)
- [Core concepts](#core-concepts)
  - [Use a custom domain](#use-a-custom-domain)
- [Configuration](#configuration)
- [Guides](#guides)
  - [Check permissions](#check-permissions)
  - [Check relationships (Zanzibar)](#check-relationships-zanzibar)
  - [Check attribute-based policies (ABAC)](#check-attribute-based-policies-abac)
  - [Sign users in](#sign-users-in)
  - [Client authentication: secrets, keys and attestation](#client-authentication-secrets-keys-and-attestation)
  - [Sign in on a device without a browser](#sign-in-on-a-device-without-a-browser)
  - [Ask a person to approve a sign-in on another device (CIBA)](#ask-a-person-to-approve-a-sign-in-on-another-device-ciba)
  - [Check the tokens that your API receives](#check-the-tokens-that-your-api-receives)
  - [Register OAuth clients](#register-oauth-clients)
  - [Symfony and Laravel](#symfony-and-laravel)
  - [Agents](#agents)
  - [Token vault: tokens for outside services](#token-vault-tokens-for-outside-services)
  - [Human approvals](#human-approvals)
  - [Just-in-time permissions](#just-in-time-permissions)
  - [Delegation and token exchange](#delegation-and-token-exchange)
  - [Tokens for MCP servers](#tokens-for-mcp-servers)
  - [Per-tool checks for MCP servers](#per-tool-checks-for-mcp-servers)
  - [Workload Authorization Grant: tokens at another authorization server](#workload-authorization-grant-tokens-at-another-authorization-server)
  - [Transaction tokens for a call chain](#transaction-tokens-for-a-call-chain)
  - [Cross App Access: tokens at another application without a second consent](#cross-app-access-tokens-at-another-application-without-a-second-consent)
  - [Trace context](#trace-context)
  - [Verify requests from personal agents](#verify-requests-from-personal-agents)
  - [AAuth: signed agent requests](#aauth-signed-agent-requests)
  - [Calls that the SDK does not wrap](#calls-that-the-sdk-does-not-wrap)
- [Errors](#errors)
- [API reference](#api-reference)
- [Troubleshooting](#troubleshooting)
- [Versioning and compatibility](#versioning-and-compatibility)
- [Development](#development)
- [Licence](#licence)

## Requirements

| Package | Needs |
|---|---|
| `lumoauth/lumoauth` | PHP 8.1 or later, `ext-json`, and a PSR-18 HTTP client with PSR-17 factories (for example Guzzle). EC and RSA keys (client assertions, DPoP, request objects, local token verification) need `ext-openssl`. AAuth signing and Ed25519 keys need `ext-sodium`. |
| `lumoauth/symfony-bundle` | Symfony 6.4, 7 or 8 |
| `lumoauth/laravel` | Laravel 12 (PHP 8.2 or later) or Laravel 13 (PHP 8.3 or later) |

The SDK finds an installed PSR-18 client on its own through `php-http/discovery`.
Guzzle, Symfony HttpClient and other common clients work.

## Install

```bash
composer require lumoauth/lumoauth guzzlehttp/guzzle   # plain PHP
composer require lumoauth/symfony-bundle                # Symfony 6.4 / 7 / 8
composer require lumoauth/laravel                       # Laravel 12 / 13
```

Skip `guzzlehttp/guzzle` when your application already has a PSR-18 client. Each command
installs the latest version of the package. [Packagist](https://packagist.org/packages/lumoauth/)
lists the versions, and the [`release-notes`](release-notes) folder describes each
release.

## Quick start

This program checks whether the owner of an organization API key holds one permission:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use LumoAuth\LumoAuth;

$lumo = new LumoAuth(
    apiKey: getenv('LUMOAUTH_API_KEY'),   // lmk_…
    orgId: 'acme-corp',
);

if ($lumo->permissions->check('document.edit')) {
    echo "Allowed\n";
}
```

An AI agent uses `LumoAuthAgent`. Enroll the machine once from the command line, as the
user that runs the agent. The call prints a link and a code, and a person approves the
agent in the portal:

```php
// enroll.php: run it once with `LUMOAUTH_ORG_ID=acme-corp php enroll.php`
use LumoAuth\LumoAuthAgent;

LumoAuthAgent::enroll(capabilities: ['email:send']);
```

After that the agent needs no secret in a file. It signs in with the stored key, renews
its token before the token expires, and sends it on every call:

```php
use LumoAuth\LumoAuthAgent;

$agent = new LumoAuthAgent();   // loads the enrollment of this machine

if ($agent->isAllowed('email:send', ['to' => 'cfo@acme.com'])) {
    // send the email
}
```

[Agents](#agents) describes enrollment and the other credentials of an agent.

## Core concepts

**Organization.** Each LumoAuth customer is an organization with a short slug, such as
`acme-corp`. Most calls are made inside one organization, so the client needs the slug
as `orgId`. Permission checks and Zanzibar checks are the exception: the server takes the
organization from the credential.

**Base URL.** The hosted service runs in two regions. Use `https://app.lumoauth.dev` for
the US region, which is the default. Use `https://eu.app.lumoauth.dev` for the EU region.
An organization with its own domain uses that domain instead of a base URL and an
organization slug. See [Use a custom domain](#use-a-custom-domain).

**Credentials.** The client sends one credential with each request. The credential that
you use determines which calls you can make:

| Credential | How you pass it | What it can call |
|---|---|---|
| Organization API key (`lmk_…`) | `apiKey:` or `LUMOAUTH_API_KEY`. The SDK sends it in the `X-API-Key` header. | The permission checks, the Zanzibar checks and the generated admin API. A check without a subject is about the user who created the key. API keys are not accepted on the ABAC, agent, approval or JIT calls. |
| User access token | `tokenProvider:`. The SDK sends it as `Authorization: Bearer`. | Calls made for the signed-in user. Some calls need a scope; see the next table. |
| Agent credential | `LumoAuthAgent`: a stored enrollment, a private key, a client secret or an agent API key (`agk_…`). See [Agents](#agents). The SDK sends the agent's access token, or the API key, as `Authorization: Bearer`. | The agent calls (`agents`, `approvals`, `jit`), permission checks and Zanzibar checks. The agent's capabilities determine what it may do. |
| Application credentials | `clientId:` and `clientSecret:`, or `LUMOAUTH_CLIENT_ID` and `LUMOAUTH_CLIENT_SECRET`. The SDK sends them with HTTP Basic. A `ClientAuth` value passed to one call wins over them. | The `poppy` calls (the application needs the `poppy:verify` scope; see [Verify requests from personal agents](#verify-requests-from-personal-agents)), and the `auth` calls that authenticate an application: device authorization, pushed authorization requests, CIBA and introspection. Without a secret the application is a public client, which sends its client ID only. |

When the client has both an API key and a token, the token from `tokenProvider` wins. The
`poppy` calls send only the application credentials, never the API key or the token.

### Scopes

A user access token carries scopes. These calls need a scope in addition to `openid`:

| Call | Scope that the user access token needs |
|---|---|
| `permissions->list()`, `permissions->listSlugs()` | `authz:read` |
| ABAC checks and attribute reads | `abac:read` |
| ABAC attribute writes | `abac:write` |
| `jit->pending()` (human review) | `jit:approve` |
| `agents->register()` | `admin:agents:write` |
| Permission checks, Zanzibar `check` and `expand`, `agents->ask()`, `agents->me()`, `auth->userinfo()` | none |

The blanket `admin` scope satisfies every row. Asking about a different user or agent
needs the `authz:check` scope. Agent credentials do not
use scopes; the agent's capabilities apply instead.

When a token lacks a scope, the server answers 403 and names the missing scopes. The SDK
throws `LumoAuthPermissionDeniedError` and puts the names in `$requiredScopes`. See
[Errors](#errors).

### Use a custom domain

An organization can serve LumoAuth on its own domain, for example
`https://auth.acme.com`. Pass the domain as `customDomain`, and the client sends every
request to it:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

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
echo $lumo->auth->authorizationUrl('client_…', 'https://app.example.com/callback'), "\n";
// https://auth.acme.com/api/v1/oauth/authorize?response_type=code&client_id=…
```

A custom domain changes four things:

- **The organization ID is not needed.** The domain identifies the organization. When
  you pass `orgId` too, the SDK never puts it in a path.
- **No path has an `/orgs/...` segment.** The platform address
  `/orgs/acme-corp/api/v1/oauth/token` is `/api/v1/oauth/token` on the custom domain. A
  path without that segment, such as `/api/v1/authz/check`, stays the same. The custom
  domain answers 404 to a path with the segment.
- **The issuer is the bare domain.** Access tokens and ID tokens that LumoAuth issues
  through the custom domain name `https://auth.acme.com` in `iss`. `$lumo->issuer()`
  returns that value. On the platform host it returns
  `https://app.lumoauth.dev/orgs/acme-corp/api/v1`.
- **The custom domain wins over `baseUrl`.** When both are set, the SDK does not use the
  base URL for any request. `$lumo->baseUrl` is then the custom domain.

Every namespace follows these rules. The addresses that the SDK builds follow them too:
the sign-in URL of `auth->authorizationUrl()`, and the token endpoint and the signed URL
of `AAuthClient`.

**AAuth has one exception: its issuer.** LumoAuth names the AAuth issuer with the
platform address on every host. `AAuthClient` sends its requests to the custom domain.
AAuth tokens still carry `https://app.lumoauth.dev/orgs/acme-corp/api/v1` as `iss`, and
an agent token addresses that value as its audience. `$aauth->issuer()` returns it. With
a custom domain, the method reads the value from the AAuth issuer metadata document, and
it never builds the value from the domain. `$lumo->issuer()` is the issuer of OAuth and
OpenID Connect only.

The value is a host name or an `https://` origin. The SDK stores it as
`https://auth.acme.com`, in lower case and without a trailing slash. It accepts `http://`
only for `localhost`, `127.0.0.1` and `[::1]`. A value with a path, a query, a fragment
or credentials throws `LumoAuthConfigError` when the client is created. With an empty
value, no custom domain is set.

Without the argument, the client reads `LUMOAUTH_CUSTOM_DOMAIN`. In Symfony, set
`lumoauth.custom_domain`. In Laravel, set `custom_domain` in `config/lumoauth.php` or the
same environment variable.

Two things differ for calls that the SDK does not wrap. For a path that you build
yourself, use `$lumo->http()->orgPath('/some/endpoint')`, which returns the right path
in both forms. The generated client of `api()` cannot use a custom domain. See
[Calls that the SDK does not wrap](#calls-that-the-sdk-does-not-wrap).

## Configuration

Every constructor argument is optional. A missing value is read from the environment.

| Argument | Environment variable | Default | Meaning |
|---|---|---|---|
| `apiKey` | `LUMOAUTH_API_KEY` | none | Organization API key, sent as `X-API-Key` |
| `baseUrl` | `LUMOAUTH_URL` | `https://app.lumoauth.dev` | LumoAuth URL for your region |
| `orgId` | `LUMOAUTH_ORG_ID` | none | Organization slug. Calls inside an organization throw `LumoAuthConfigError` without it, unless `customDomain` is set. |
| `tokenProvider` | none | none | A callable with no arguments that returns a bearer token or `null`. It runs before every request. An empty string throws `LumoAuthValidationError`. |
| `clientId` | `LUMOAUTH_CLIENT_ID` | none | Client ID of a confidential application. Only the `poppy` namespace uses it. |
| `clientSecret` | `LUMOAUTH_CLIENT_SECRET` | none | Client secret of that application |
| `customDomain` | `LUMOAUTH_CUSTOM_DOMAIN` | none | The organization's own domain, such as `auth.acme.com`. It replaces `baseUrl`, and `orgId` is not needed. See [Use a custom domain](#use-a-custom-domain). |
| `httpClient` | none | discovered | A PSR-18 client |
| `requestFactory`, `streamFactory` | none | discovered | PSR-17 factories |

```php
$lumo = new LumoAuth();                                     // everything from the environment
$lumo = new LumoAuth(apiKey: 'lmk_…', orgId: 'acme-corp');  // explicit
$lumo = new LumoAuth(tokenProvider: fn () => $session->get('access_token'));
$lumo = new LumoAuth(apiKey: 'lmk_…', customDomain: 'auth.acme.com');   // a custom domain needs no orgId
```

`LumoAuth` also takes `traceparentProvider`: see [Trace context](#trace-context).

`LumoAuthAgent` reads the same three address values (`LUMOAUTH_URL`, `LUMOAUTH_ORG_ID`,
`LUMOAUTH_CUSTOM_DOMAIN`) and these values of its own:

| Argument | Environment variable | Meaning |
|---|---|---|
| `clientId` | `LUMOAUTH_AGENT_CLIENT_ID` | The agent's ID (`agt_…`). An enrolled agent and an agent with an API key need none. |
| `privateKey` | `LUMOAUTH_AGENT_PRIVATE_KEY` | PEM private key of an agent with the **Private key JWT** identity type |
| `keyId` | `LUMOAUTH_AGENT_KEY_ID` | The `kid` of that key |
| `clientSecret` | `LUMOAUTH_AGENT_CLIENT_SECRET` | The agent's client secret |
| `apiKey` | `LUMOAUTH_AGENT_API_KEY` | The key of an agent with the **API key** identity type (`agk_…`) |
| `profile` | `LUMOAUTH_AGENT_PROFILE` | Name of the stored enrollment. Default `default`. |
| `home` | `LUMOAUTH_HOME` | Directory of the stored enrollments. Default `.lumoauth` in the home directory of the user. |
| `reportUsage` | `LUMOAUTH_REPORT_USAGE` | `1` or `true` switches usage tracking on. Default off. |

`agents->attest()` reads `LUMOAUTH_AGENT_ID` when you pass no agent ID. The bearer check
of the Symfony and Laravel packages reads `LUMOAUTH_AUDIENCE`.

An argument always wins over the environment. Every value has one name, and each name
starts with `LUMOAUTH_`. An earlier name of a value is still read when the standard name
is unset or empty, so an existing deployment keeps working.
[`release-notes/unreleased.md`](release-notes/unreleased.md) lists those earlier names.

**Where the credential goes.** The client sends its API key or token only to the origin
of the base URL, or of the custom domain. The address of a request is a path that starts
with `/`, or a full `http://` or `https://` URL. Any other text throws
`LumoAuthValidationError` before a request is made. A full URL of another origin needs
`auth: false`, and the request then carries nothing of the client. The SDK follows no
redirect: a 3xx answer throws `LumoAuthApiError`. This is also true for a Symfony client
(`Psr18Client` or `HttplugClient`) and a Guzzle client that you pass as `httpClient`. The
SDK works with a copy of your Symfony client, and your own object keeps its settings.
When you pass another PSR-18 client, use one that follows no redirect, because PSR-18 has
no option for it. A client that follows a redirect to another host can send the
`X-API-Key` header and the request body to that host.

**Values that you pass.** Leave an argument out, or pass `null`, to get the default. An
empty API key, client secret, private key, token or subject is an error: it throws
`LumoAuthValidationError`, and the SDK never puts another credential in its place. An empty environment variable still
counts as unset. A credential with a line break or a character outside ASCII throws
`LumoAuthConfigError`, and the message does not show the value.

**Limits of one request.** The HTTP client that the SDK discovers ends a request after 30
seconds, including the time to read the answer. Set the timeout yourself on a client that
you pass. An answer may have 32 MiB, and a discovery document or a key set 1 MiB. A longer
answer throws `LumoAuthNetworkError`.

## Guides

### Check permissions

Use a permission check when your code needs to know whether the caller holds a
permission, such as `document.edit`. Permissions come from the roles that you assign in
LumoAuth.

```php
$canEdit = $lumo->permissions->check('document.edit');

$anyAdmin = $lumo->permissions->checkAny(['billing.manage', 'settings.manage']);
$allBoth  = $lumo->permissions->checkAll(['document.view', 'document.edit']);

$detail = $lumo->permissions->checkDetailed('document.edit', context: ['ip' => $ip]);
$bulk   = $lumo->permissions->checkBulk(['document.view', 'document.edit', 'document.delete']);
```

`check()`, `checkAny()` and `checkAll()` return a `bool`. The `…Detailed()` methods and
`checkBulk()` return the decoded JSON response as an array. A check is about the caller:
the user who owns the token, the agent, or the user who created the API key.

**Check another user or agent.** Every check method takes `userId:` or `agentId:`. A
backend service with an organization API key uses this to ask about a signed-in user.

```php
$canEdit = $lumo->permissions->check('document.edit', userId: $lumoAuthUserId);
$results = $lumo->permissions->checkBulk(['document.view', 'document.edit'], userId: $lumoAuthUserId);
$agentOk = $lumo->permissions->check('tickets.read', agentId: 'agt_c8ed16883d441af8');
```

- `userId:` is the LumoAuth user ID, a UUID. It is the `sub` claim of the user's LumoAuth
  tokens and of `userinfo()`. Your app's own user ID or the email address does not work.
- `agentId:` is the agent ID that starts with `agt_`.
- The credential needs the `authz:check` scope. For an organization API key, add it when
  you create the key. Without it,
  LumoAuth answers 403 with the code `INSUFFICIENT_PERMISSIONS`.
- Every check is one request to LumoAuth. The SDK keeps no answer of a permission check,
  a relation check, an attribute check or the Ask API, so a permission that was revoked
  stops working at the next check.
- An ID that is not in the organization gives 404 with the code `SUBJECT_NOT_FOUND`, which
  the SDK throws as `LumoAuthNotFoundError`.
- Pass `userId:` or `agentId:`, not both. The SDK sends the subject as
  `subject: {"type": "user", "id": …}`.

To list every permission that the caller holds, use `list()` or `listSlugs()`. A user
access token needs the `authz:read` scope for both. An organization API key cannot list
permissions.

```php
$slugs = $lumo->permissions->listSlugs();   // ['document.view', 'document.edit', …]
```

### Check relationships (Zanzibar)

Use a relationship check when access depends on a link between a user and an object,
for example "Bob is a viewer of document 1". Objects and subjects are written as
`namespace:id`.

```php
$canView = $lumo->zanzibar->check('document:readme', 'viewer', 'user:bob');

$lumo->zanzibar->isViewer('document:readme', 'user:bob');
$lumo->zanzibar->isEditor('document:readme', 'user:bob');
$lumo->zanzibar->isOwner('document:readme', 'user:bob');
$lumo->zanzibar->isMember('team:finance', 'user:bob');
$lumo->zanzibar->isAdmin('team:finance', 'user:bob');

$detail = $lumo->zanzibar->checkDetailed('document:readme', 'viewer', 'user:bob');
```

A check about a subject other than the caller needs the `authz:check` scope
on the access token or the organization API key.

`expand()` returns the tree of subjects that hold a relation on an object. The tree
includes subjects that are reached through group membership and namespace rules.
`expand()` needs the `authz:check` scope.

```php
$tree = $lumo->zanzibar->expand('document:readme', 'viewer');
```

### Check attribute-based policies (ABAC)

Use ABAC when a decision depends on attributes of the user, the resource or the request,
such as a department, a classification level or the time of day. ABAC calls run inside
an organization, so the client needs `orgId`. They need a user access token or an agent
credential; a user access token needs `abac:read` for checks and reads, and `abac:write`
for writes.

```php
$decision = $lumo->abac->check('document', 'read', 'doc-123');
// ['allowed' => true, 'reason' => '…', 'matchedPolicies' => […], …]

if ($lumo->abac->isAllowed('document', 'read', 'doc-123')) {
    // show the document
}

$results = $lumo->abac->checkBulk([
    ['resource_type' => 'document', 'resource_id' => 'doc-1', 'action' => 'read'],
    ['resourceType' => 'document', 'resourceId' => 'doc-2', 'action' => 'delete'],
], ['pep' => ['ip' => $request->getClientIp()]]);
// ['results' => [['index' => 0, 'allowed' => true, 'reason' => '…', …], …], 'user_id' => '…']
```

The fourth argument of `check()` and `isAllowed()` is the context. The SDK sends it to
LumoAuth as the policy `environment`.

`checkBulk()` takes up to 100 checks. It accepts camelCase and snake_case keys, and it
sends camelCase. LumoAuth applies one environment to every check in a bulk call, so pass
that environment once as the second argument. If you put a `context` on the entries
instead, every entry must have the same one. Otherwise `checkBulk()` throws
`LumoAuthValidationError` and sends nothing.

A caller without the `policies.view` permission gets only the `id` and `name` of each
policy in `matchedPolicies`.

**Request context.** The server sets `ip`, `userAgent`, `requestMethod` and `requestPath`
from the request that it received, which is the request from your server. When you pass
values under those names, the server keeps them under `pep` instead. To make a policy
depend on the end user's IP address, forward it under `pep` and write the policy against
`pep.ip`:

```php
$lumo->abac->isAllowed('document', 'read', 'doc-123', ['pep' => ['ip' => $request->getClientIp()]]);
```

**Attributes.**

```php
$mine  = $lumo->abac->myAttributes();
$defs  = $lumo->abac->attributeDefinitions('user');   // 'user', 'resource' or 'environment'
$attrs = $lumo->abac->resourceAttributes('document', 'doc-123');

$lumo->abac->setUserAttribute('user_42', 'department', 'finance');
$lumo->abac->setResourceAttribute('document', 'doc-123', 'classification', 'internal');
```

Setting an attribute also needs the `abac.manage` permission.

### Sign users in

The `auth` namespace implements the OAuth 2.1 authorization code flow with PKCE. Your
application redirects the user to LumoAuth and then exchanges the returned code for
tokens.

```php
// 1. Redirect the user to LumoAuth.
$verifier  = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$state     = bin2hex(random_bytes(16));
$_SESSION['pkce'] = [$verifier, $state];

$url = $lumo->auth->authorizationUrl(
    clientId: 'client_…',
    redirectUri: 'https://app.example.com/callback',
    scope: 'openid profile email',
    state: $state,
    codeChallenge: $challenge,          // the method defaults to S256
);
header('Location: ' . $url);

// 2. On the callback, check the state and exchange the code.
[$verifier, $state] = $_SESSION['pkce'];
if (!hash_equals($state, $_GET['state'] ?? '')) {
    http_response_code(400);
    exit;
}
$tokens = $lumo->auth->exchangeCode(
    code: $_GET['code'],
    redirectUri: 'https://app.example.com/callback',
    clientId: 'client_…',
    clientSecret: getenv('LUMOAUTH_CLIENT_SECRET') ?: null,   // confidential clients only
    codeVerifier: $verifier,
);
// ['access_token' => …, 'refresh_token' => …, 'id_token' => …, 'expires_in' => …]
```

Add `authz:read` to the requested scopes when your application lists the user's
permissions or reads roles from `agents->me()`. Add `abac:read` when it runs ABAC checks
as the user.

**Using the user's token.** Pass the access token through `tokenProvider` so that every
call is made as the user:

```php
$asUser = new LumoAuth(orgId: 'acme-corp', tokenProvider: fn () => $_SESSION['access_token']);
$profile = $asUser->auth->userinfo();
```

**Other token calls.**

```php
$fresh = $lumo->auth->refreshToken($refreshToken, 'client_…', $clientSecret);
$lumo->auth->revoke($refreshToken, 'refresh_token', 'client_…', $clientSecret);
$claims = $lumo->auth->userinfo($accessToken);   // with an explicit token
```

The token calls authenticate with the client ID and secret in the form body. They never
send the client's API key or default token. An application with a key instead of a
secret passes `clientAuth:` to `exchangeCode()`, `refreshToken()` and
`clientCredentials()` (see
[Client authentication](#client-authentication-secrets-keys-and-attestation)).

**Fine-grained permissions (RFC 9396).** Pass `authorizationDetails:` to ask for more
than scopes can say, such as one payment. It is a list of objects, and each needs a
`type`. `authorizationUrl()`, `pushAuthorizationRequest()`, `deviceAuthorization()` and
`delegation->consentUrl()` send it as a JSON string; `createRequestObject()` puts it in the
request object as a JSON array. The SDK checks only that each entry is an object with a
`type`; LumoAuth checks the rest.

```php
use LumoAuth\OAuth\AuthorizationDetails;

$url = $lumo->auth->authorizationUrl('client_…', 'https://app.example.com/callback', 'openid', $state,
    codeChallenge: $challenge,
    authorizationDetails: [[
        'type' => 'payment_initiation',
        'actions' => ['initiate'],
        'instructedAmount' => ['currency' => 'EUR', 'amount' => '123.50'],
    ]],
);

// After the code exchange: what LumoAuth granted (every member kept).
$granted = AuthorizationDetails::of($tokens);
```

`AuthorizationDetails::of()` reads the same list from an introspection answer, and
`$claims->authorizationDetails()` from a verified access token. `refreshToken()` and
`exchangeCode()` take `authorizationDetails:` too: a subset of the grant for the new
token, or `[]` for none; without it the token holds the whole grant. A request that LumoAuth
refuses (an unknown type, a member or action that the type does not allow, more than the
grant) throws `LumoAuthApiError` with the code `invalid_authorization_details`; at the
authorization endpoint the callback carries that `error` instead.

**Pushed authorization requests (PAR).** With PAR the application sends the parameters
of the sign-in to LumoAuth first, from its server. The browser then gets an address with
only `client_id` and `request_uri`, so no parameter can be read or changed on the way. An
application with **Require PAR** or a FAPI profile must sign in this way; LumoAuth refuses
a plain authorization request for it with `invalid_request`.

```php
use LumoAuth\OAuth\ClientAuth;

$clientAuth = ClientAuth::secretBasic('client_…', getenv('LUMOAUTH_CLIENT_SECRET'));
$pushed = $lumo->auth->pushAuthorizationRequest([
    'redirect_uri' => 'https://app.example.com/callback',
    'scope' => 'openid profile email',
    'state' => $state,
    'code_challenge' => $challenge,
    'code_challenge_method' => 'S256',
], $clientAuth);                                     // response_type defaults to code

header('Location: ' . $lumo->auth->authorizationUrlForPushedRequest('client_…', $pushed));
// The callback is the same as above: check the state, then exchangeCode().
```

The `request_uri` works once and for `$pushed->expiresIn` seconds. Pass `dpop:` (a
`DpopProofSigner`) to bind the code to a DPoP key; redeem it with the same signer.

**Signed request objects (JAR) and signed responses (JARM).** A FAPI 2 application signs
its authorization parameters as a request object (RFC 9101) and asks for the answer as a
signed JWT (`response_mode=jwt`). Register the public key on the application, with an RS,
PS or ES algorithm.

```php
use LumoAuth\Jose\SigningKey;

$key = SigningKey::fromPem(file_get_contents('/run/secrets/app-key.pem'), 'PS256', kid: 'app-2026-11');
$requestObject = $lumo->auth->createRequestObject([
    'redirect_uri' => 'https://app.example.com/callback',
    'scope' => 'openid profile',
    'state' => $state,
    'code_challenge' => $challenge,
    'code_challenge_method' => 'S256',
    'response_mode' => 'jwt',
], $key, clientId: 'client_…');
$pushed = $lumo->auth->pushAuthorizationRequest(['request' => $requestObject], $clientAuth);

// On the callback, LumoAuth sends one parameter, `response`: check it before you use the code.
$params = $lumo->auth->verifyAuthorizationResponse($_GET['response'], 'client_…', expectedState: $state);
$tokens = $lumo->auth->exchangeCode($params['code'], 'https://app.example.com/callback', 'client_…', codeVerifier: $verifier, clientAuth: $clientAuth);
```

The request object has the header `typ: oauth-authz-req+jwt` and the claims `iss` (the
client ID), `aud` (the issuer), `iat`, `nbf`, `exp` (5 minutes by default, at most 10)
and a random `jti`. `verifyAuthorizationResponse()` checks the signature against the
organization's keys (from its discovery document), `iss`, `aud` (your client ID), `exp`
and the state, and refuses `alg: none`. It returns the response parameters: `code`,
`state` and `iss`, or `error` and `error_description`. A refused response throws
`LumoAuthTokenError` with the code `RESPONSE_INVALID`.

### Client authentication: secrets, keys and attestation

The calls that authenticate an application take a `ClientAuth`. Without one they use the
client ID and secret of the `LumoAuth` client (HTTP Basic), or the client ID alone (a
public client). Each request uses exactly one method.

```php
use LumoAuth\OAuth\ClientAssertionSigner;
use LumoAuth\OAuth\ClientAuth;

ClientAuth::none('client_…');                       // a public client: client_id only
ClientAuth::secretBasic('client_…', $secret);       // HTTP Basic
ClientAuth::secretPost('client_…', $secret);        // client_id and client_secret in the body
ClientAuth::privateKeyJwt('client_…', ClientAssertionSigner::fromPem($pem, kid: 'app-key-1'));
ClientAuth::clientAssertion('client_…', $assertionThatYouSigned);
ClientAuth::attestation('client_…', $attestationJwt, $instanceKey);
```

**Keys instead of secrets (`private_key_jwt`).** `ClientAssertionSigner` signs a new
client assertion (RFC 7523) for every request: header `typ: client-authentication+jwt`
and `kid`, claims `iss` = `sub` = the client ID, `aud` = the organization's issuer alone,
`iat`, `exp` (60 seconds by default, at most 10 minutes) and a random `jti`. LumoAuth
accepts each assertion once, so the SDK signs a new one also when it retries a request
for a DPoP nonce. Algorithms: ES256, ES384, ES512, EdDSA, RS256 to RS512 and PS256 to
PS512.

```php
$signer = ClientAssertionSigner::generate('ES256', kid: 'app-2026-11');
file_put_contents('/run/secrets/app-key.pem', $signer->toPem());   // keep it secret
$jwks = $signer->jwks();                                            // register this on the application or agent
```

`SigningKey` (namespace `LumoAuth\Jose`) is the key itself: `SigningKey::fromPem()`,
`SigningKey::generate()`, `publicJwk()`, `jwks()`, `thumbprint()` and `toPem()`. EC and RSA
keys use `ext-openssl`, Ed25519 keys `ext-sodium`.

**Attestation-based client authentication.** A mobile or agent instance that holds an
attestation from its attester sends two headers: the attestation, and a proof of
possession that it signs with its instance key. `ClientAuth::attestation()` sends both on
the token, PAR, device, CIBA and introspection calls, with a new proof per request, and
`client_id` in the body. The proof has the header `typ: oauth-client-attestation-pop+jwt`
and the claims `iss` (the client ID), `aud` (the issuer), `jti`, `iat`, `exp` and
`challenge` when you pass one. `$lumo->auth->clientAttestationHeaders($attestation,
$instanceKey, $challenge)` returns the two headers for a call that you make yourself.
The application needs attestation-based authentication turned on, with the attester's
issuer and key set.

**DPoP.** `DpopProofSigner` (namespace `LumoAuth\Dpop`) holds one key (ES256 by default)
and signs RFC 9449 proofs: `typ: dpop+jwt`, the public `jwk`, and the claims `jti`, `htm`,
`htu`, `iat`, `ath` (with a token) and `nonce`. It remembers the `DPoP-Nonce` of each
origin. The calls that take `dpop:` (`clientCredentials()`, `exchangeCode()`,
`refreshToken()`, `tokenExchange()`, `pushAuthorizationRequest()`, the polling calls)
send a proof, and LumoAuth binds the tokens to the key (`cnf.jkt`, `token_type: DPoP`).
An answer that asks for a nonce (`use_dpop_nonce`) is retried once with it. Send a bound
token with `$dpop->headers('GET', $url, $accessToken)`.

### Sign in on a device without a browser

The device authorization grant (RFC 8628) signs a person in to a command-line tool, a TV
or an agent on a host without a browser. The program shows a code, the person enters it
on their phone or computer, and the program polls for the tokens. The application needs
the device code grant.

```php
use LumoAuth\Error\LumoAuthApprovalDeniedError;
use LumoAuth\Error\LumoAuthApprovalTimeoutError;
use LumoAuth\OAuth\ClientAuth;

$cli = ClientAuth::none('client_…');        // a public client; a confidential one authenticates
$device = $lumo->auth->deviceAuthorization(['openid', 'profile', 'offline_access'], clientAuth: $cli);
echo "Open {$device->verificationUri} and enter {$device->userCode}\n";
// or show a QR code of $device->verificationUriComplete

try {
    $tokens = $lumo->auth->pollDeviceToken($device, clientAuth: $cli);
} catch (LumoAuthApprovalDeniedError) {
    exit("You denied the sign-in.\n");
} catch (LumoAuthApprovalTimeoutError) {
    exit("The code expired. Run the command again.\n");
}
```

`pollDeviceToken()` waits `interval` seconds (5 by default) before every request. When
LumoAuth answers `slow_down`, it adds 5 seconds. It keeps going on
`authorization_pending` and stops at the end of `expires_in` (or `timeout:`). `access_denied` throws
`LumoAuthApprovalDeniedError`; `expired_token` and the deadline throw
`LumoAuthApprovalTimeoutError`. Pass `cancelled: fn (): bool => …` to stop earlier.
`resource:` (RFC 8707) names the API that the token is for.

### Ask a person to approve a sign-in on another device (CIBA)

With OpenID CIBA an application asks LumoAuth to authenticate a person on their own
device, for example a call centre that signs a caller in. LumoAuth sends the person a push
prompt in the LumoAuth app, or an e-mail with a link to **Sign-in requests**, where they
approve or deny. The application polls for the tokens. It must be a confidential
application with CIBA turned on.

```php
$request = $lumo->auth->backchannelAuthorize(
    ['openid', 'profile'],
    loginHint: 'maya@example.com',      // or idTokenHint: / loginHintToken:, exactly one
    bindingMessage: 'Order 4821',        // shown to the person; say it on the phone too
    requestedExpiry: 300,
    clientAuth: $clientAuth,
);
$tokens = $lumo->auth->pollBackchannelToken($request, clientAuth: $clientAuth);
```

Polling follows the same rules as the device flow, with the grant type
`urn:openid:params:grant-type:ciba`, and throws the same two errors.

### Check the tokens that your API receives

**Verify access tokens locally.** `AccessTokenVerifier` checks a LumoAuth `at+jwt` access
token without a call to LumoAuth per request. It checks the signature against the
organization's keys, which it finds through the discovery document and caches. It checks
`typ`, `iss`, `aud` (your API's resource URI), and `exp` and `nbf` with 60 seconds of
leeway. It refuses test tokens (`token_use=test`). For a DPoP-bound token (`cnf.jkt`) it checks the request's DPoP proof:
the key, `htm`, `htu`, `iat`, `ath`, the nonce when you issue one, and that its `jti` was
not used before. A proof is accepted when its `iat` is at most 60 seconds old and at
most 60 seconds ahead of the clock. `proofMaxAge:` raises the allowed age up to 300
seconds, and a higher value throws `LumoAuthConfigError`. The `jti` must be a string of
16 to 512 characters, and a used `jti` is remembered for the allowed age and 60 seconds
more. A token whose `cnf` claim names no `jkt` is bound in a way that the SDK cannot
check, such as a client certificate. It is refused with `TOKEN_UNSUPPORTED_BINDING`.

The keys are read again after 10 minutes. When LumoAuth cannot be reached, the verifier
uses the last keys until they are one hour old. An RSA key must have 2048 to 8192 bits.

```php
use LumoAuth\Error\LumoAuthTokenError;
use LumoAuth\Verify\AccessTokenVerifier;
use LumoAuth\Verify\DpopRequest;

$verifier = AccessTokenVerifier::forClient($lumo, 'https://api.example.com');
try {
    $claims = $verifier->verify($token, new DpopRequest($method, $publicUrl, $dpopHeader, $scheme));
} catch (LumoAuthTokenError $e) {
    header('WWW-Authenticate: ' . $e->challenge());   // Bearer … or DPoP …, error="invalid_token"
    http_response_code(401);
    exit;
}
$claims->sub;                          // the user, or agent_agt_… for an agent
$claims->hasScope('orders:read');      // scopes compare exactly
$claims->hasCapability('invoices:read');   // agent capabilities match as LumoAuth matches them
$claims->authorizationDetails();           // RFC 9396 details that the token grants
```

`$e->errorCode` says why a token was refused: `TOKEN_EXPIRED`, `TOKEN_WRONG_AUDIENCE`,
`TOKEN_WRONG_ISSUER`, `TOKEN_BAD_SIGNATURE`, `TOKEN_TEST_TOKEN`,
`TOKEN_UNSUPPORTED_BINDING`, `DPOP_REQUIRED`, `DPOP_REPLAYED`, … `TOKEN_KEYS_UNAVAILABLE` means that the keys could not be read (answer
503, not 401). Pass `requireDpop: true` for a resource that accepts only bound tokens.
Under PHP-FPM every request builds its verifier anew, so pass a key store that outlives
the request: `keyStore: new Psr16KeySetStore($cache)` (any PSR-16 cache) or
`new Psr6KeySetStore($pool)` (any PSR-6 pool). The default `InMemoryReplayCache` for DPoP
proofs lives in one process; with several processes, implement `ReplayCache` over a shared
store. A token is not checked for revocation before it expires: introspect it where that
matters.

**Introspection.** `introspect()` asks LumoAuth about any token (RFC 7662), also an
opaque one. An inactive token is an answer, not an error: expired, revoked, unknown, or a
token that was issued to another application and not for an API in your audience. A
public client cannot introspect.

```php
$answer = $lumo->auth->introspect($token, 'access_token', $clientAuth);
if ($answer['active']) {
    // $answer['sub'], $answer['scope'], $answer['client_id'], $answer['exp'], …
}
```

**JIT tokens.** An agent that got a just-in-time approval sends its JIT token next to its
access token. `JitTokenVerifier` checks it locally: `typ: JWT`, an RS, PS or ES signature
by the organization's key, `iss`, `aud` (the organization slug), `jit: true`, `exp`, and
the approval in `permissions.authorization_details`. With `caller:` (the verified access
token of the same request) the approval must belong to the caller: the same `sub`, and
the same agent (the token's `act.sub`, or its `sub`).

```php
use LumoAuth\Verify\JitTokenVerifier;

$approval = JitTokenVerifier::forClient($lumo)->verify($jitToken, caller: $claims);
if (!$approval->covers('payment_initiation', actions: ['refund'], identifier: 'INV-1001')) {
    // 403: ask for an approval of this refund
}
```

A refusal throws `LumoAuthTokenError` with `JIT_TOKEN_INVALID` or
`JIT_TOKEN_NOT_FOR_CALLER`. A JIT token can be used until it expires; it is not checked
for revocation.

**Check a transaction token.** An internal service behind an entry service receives a
transaction token in the `Txn-Token` header. `TransactionTokenVerifier` checks it
locally: the `typ` `txn_token+jwt`, the signature, the issuer, the audience
`<issuer>/txn` and the times. An access token is refused here, and the access token
verifier refuses a transaction token.

```php
use LumoAuth\Verify\TransactionTokenVerifier;

$claims = TransactionTokenVerifier::forClient($lumo)->verify($request->headers->get('Txn-Token'));
$claims->sub;                  // the user of the first request
$claims->purpose;              // 'schedule-meeting'
$claims->hasScope('calendar:read');
$claims->requestingWorkload(); // the entry service that asked for the token
```

A refused token throws `LumoAuthTokenError` with the code `TXN_TOKEN_INVALID`.
[Transaction tokens](#transaction-tokens-for-a-call-chain) describes how the entry
service gets the token.

### Register OAuth clients

Dynamic client registration (RFC 7591) lets an MCP client, an agent or a tool register
itself. Registration is an organization setting. With an initial access token, pass it;
without one the SDK sends the client's API key when it has one (with the
`admin:clients:register` scope), and else no credential (open registration).

```php
$registered = $lumo->auth->registerClient([
    'client_name' => 'Desk tool',
    'redirect_uris' => ['http://127.0.0.1:8765/callback'],
    'application_type' => 'native',
    'grant_types' => ['authorization_code', 'refresh_token'],
], initialAccessToken: getenv('LUMOAUTH_INITIAL_ACCESS_TOKEN') ?: null);
// client_id, client_secret (confidential clients), registration_access_token, registration_client_uri

$stored = $lumo->auth->getClientConfiguration($registered['client_id'], $registered['registration_access_token']);
```

LumoAuth shows the client secret and the registration access token once: store them like
passwords. The configuration that `getClientConfiguration()` returns holds neither.

### Symfony and Laravel

The framework packages create the `LumoAuth` client from configuration and add
integration with each framework's security layer.

- **Symfony:** the bundle registers `LumoAuth\LumoAuth` for autowiring. It also provides
  `LumoAuthAccessTokenHandler`, which turns a LumoAuth access token into a Symfony user.
  See [`packages/symfony-bundle`](packages/symfony-bundle/README.md).
- **Laravel:** the service provider registers `LumoAuth\LumoAuth` as a singleton, adds
  the `LumoAuth` facade and adds the `lumoauth.permission` middleware. The middleware
  checks the signed-in user's LumoAuth user ID, which it reads from a model attribute that
  you configure. The `lumoauth.auth` middleware accepts LumoAuth access tokens.
  See [`packages/laravel`](packages/laravel/README.md).

To accept access tokens, both packages need `LUMOAUTH_AUDIENCE`: the Resource URI of your
API, which a client sends as `resource` when it asks for a token. They verify every token
locally and accept it only when its `aud` contains that value. They check the DPoP proof
of a DPoP-bound token, and they keep the keys and the used proofs in the framework's
cache. Without the audience they throw `LumoAuthConfigError`, and they never ask the
UserInfo endpoint whether a token is valid. The user that your code sees is built from
the verified claims of the token.

```dotenv
LUMOAUTH_AUDIENCE=https://api.example.com
```

```php
Route::get('/orders', ListOrders::class)->middleware('lumoauth.auth:orders:read');   // Laravel
```

Neither package builds sign-in addresses (they protect APIs), so neither has a PAR switch:
call `pushAuthorizationRequest()` in your own sign-in route.

Both packages also protect the routes that personal agents call: Symfony with the
`#[RequirePoppySession]` attribute, and Laravel with the `lumoauth.poppy` middleware. See
[Verify requests from personal agents](#verify-requests-from-personal-agents).

### Agents

An agent is a non-human client, such as an AI assistant, that acts with its own identity
and capabilities.

**Enroll the machine.** An agent needs an identity before it can call LumoAuth.
`LumoAuthAgent::enroll()` gives it one without a secret in a file. Run it once from the
command line, as the operating-system user that runs the agent:

```php
// enroll.php
use LumoAuth\LumoAuthAgent;

$agent = LumoAuthAgent::enroll(capabilities: ['invoices:read', 'invoices:send']);
```

```text
$ LUMOAUTH_ORG_ID=acme-corp php enroll.php
Open this link and approve the agent: https://app.lumoauth.dev/orgs/acme-corp/portal/agents/enroll?code=BCDF-GHJK
Code: BCDF-GHJK
Approve only when the page shows the key fingerprint 0wrS-NmDS-VqtN-9lFD.
```

The call makes a new P-256 key on the machine and sends only its public part. A person
opens the link, compares the fingerprint and approves the capabilities. The call waits
for that answer. A denial throws `LumoAuthApprovalDeniedError`, and a code that expires
throws `LumoAuthApprovalTimeoutError`. After the approval the call stores two files and
returns the agent:

```text
~/.lumoauth/agents/app.lumoauth.dev/acme-corp/default.json      the agent ID and other public values
~/.lumoauth/agents/app.lumoauth.dev/acme-corp/default.key.pem   the private key
```

From then on `new LumoAuthAgent()` loads the enrollment and makes no request for it:

```php
$agent = new LumoAuthAgent();   // LUMOAUTH_ORG_ID chooses the organization
```

Read these points before you use enrollment on a server:

- `enroll()` is a command-line step. Do not call it in a web request: it waits for a
  person, and the web server's user would own the files.
- Run it as the user that runs the agent (for PHP-FPM, the user of the pool). The SDK
  refuses a key file that another user owns, or that other users can read. The error
  names the file and says `chmod 600`.
- Keep the store outside the web root. PHP has no access to the key store of the
  operating system, so the key is a file. The directories get mode `0700` and the files
  `0600`. Set `LUMOAUTH_HOME` (or `home:`) to a directory that the web server never
  serves, when the home directory of the user is not such a place.
- A second call of `enroll()` loads the stored enrollment and makes no request.
  `replace: true` enrolls again with a new key.
- `profile:` (or `LUMOAUTH_AGENT_PROFILE`) keeps several agents of one organization
  apart. `onCode:` shows the link and the code in your own interface: it gets
  `user_code`, `verification_uri`, `verification_uri_complete`, `key_fingerprint` and
  `expires_in`.
- Without an organization, `new LumoAuthAgent()` uses the one stored enrollment of the
  profile. When several organizations have one, it throws `LumoAuthConfigError` and
  lists them.
- An agent without a credential and without an enrollment is created without an error.
  The first call that needs a token throws `LumoAuthConfigError`. The message names
  what the SDK looked for. The agent never starts an enrollment by itself.

An enrolled agent signs in with a signed client assertion, and every token is bound to
a DPoP key that is made for the process. A tool that shows the code in its own interface
can make the two requests itself with `$lumo->agents->startEnrollment($key, $capabilities)`
and `$lumo->agents->pollEnrollment($start)`.

**The other credentials.** An agent that was registered in the portal uses the
credential of its identity type. Pass one of them, never two:

```php
use LumoAuth\LumoAuthAgent;

// Private key JWT: a signed assertion for every token request.
$agent = new LumoAuthAgent(
    clientId: 'agt_0123456789abcdef',
    privateKey: file_get_contents('/run/secrets/agent.pem'),
    keyId: 'agent-2026-11',
    dpop: true,                       // binds every token to a new key
    orgId: 'acme-corp',
);

// Client secret: LUMOAUTH_AGENT_CLIENT_ID and LUMOAUTH_AGENT_CLIENT_SECRET.
$agent = new LumoAuthAgent(orgId: 'acme-corp');

// API key: LUMOAUTH_AGENT_API_KEY, or apiKey:.
$agent = new LumoAuthAgent(apiKey: $key, orgId: 'acme-corp');
```

`LumoAuthAgent` gets the access token with the client credentials grant and renews it 60
seconds before it expires. It sends the token on every call of its namespaces: `agents`,
`jit`, `approvals`, `delegation`, and `$agent->lumo` for the rest. The token lives in
the object: under PHP-FPM each request gets a new token, and in a worker or a
long-running process the token is reused until it expires.

An agent with an API key requests no token. The key is the credential of every request,
and it goes only to LumoAuth as `Authorization: Bearer`. It does not expire, so the SDK
never uses it in place of an access token: `accessToken()`, `getMcpToken()`,
`requestWorkloadGrant()` and `requestTransactionToken()` throw `LumoAuthConfigError`
for such an agent. An API key cannot be combined with `dpop`. A key starts with `agk_`
and has only printable ASCII characters without a space. Another value throws
`LumoAuthConfigError` when the client is created, and the message never shows the value.
The HTTP layer checks a second time: it refuses a key as the `subject_token`, the
`actor_token` or the `assertion` of a token request, and on every request to another
server. `authenticate()` returns an empty array and makes no request. These calls work
with a key: `ask()`, `isAllowed()`, `capabilities()`, `budget()`, the approvals,
`reportToolCalls()`, `reportUsage()`, the JIT task and request calls,
`jit->redeem(grantId: …)`, and `startUserAuthorization()` with its poll.

```php
$agent->ask('invoices:read', ['invoice' => 'INV-1001']);
$agent->hasCapability('invoices:read');   // a local check of the registration, matched as LumoAuth does
$agent->budget();                         // limits, usage and `exhausted`
$agent->isBudgetExhausted();              // false only when LumoAuth says so
$mcp = $agent->getMcpToken('https://mcp.example.com/mcp');            // DPoP-bound when dpop is on
$headers = $agent->dpopHeaders('POST', 'https://mcp.example.com/mcp', $mcp['access_token']);
```

**Report model usage.** LumoAuth does not see the model calls of an agent, so its token
and cost budgets count only what the agent reports. `trackUsage()` adds up the usage and
reports the total for you. It is off until you switch it on with `reportUsage: true` or
`LUMOAUTH_REPORT_USAGE=1`:

```php
$agent = new LumoAuthAgent(reportUsage: true);

$response = $model->complete($prompt);
$agent->trackUsage($response);                 // reads usage.total_tokens and the other common forms
$agent->trackUsage(1840, costUsd: 0.021);      // or the numbers themselves

$agent->flushUsage();                          // at the end of a request or before a worker stops
```

The total goes to LumoAuth when its first usage is 60 seconds old, when it reaches
100000 tokens, on `flushUsage()` and when the agent object is destroyed. The agent keeps
and sends two numbers only, never a prompt or an answer. A report that fails does not
throw from `trackUsage()`: the total is kept and sent later. While tracking is off,
`trackUsage()` keeps nothing and sends nothing. `reportUsage(tokens:, costUsd:)` sends
one report at once, whatever the switch says.

**Report tool calls.** A tool-call receipt tells LumoAuth which tool the agent called
and how the call was decided, so that the audit log holds one entry for each call.
Nothing is reported unless you call `reportToolCalls()`:

```php
use LumoAuth\Resource\ToolCallReceipt;

$recorded = $agent->reportToolCalls([
    new ToolCallReceipt(
        tool: 'github__create_issue',
        serverId: 'github',
        decision: 'approved',
        outcome: 'succeeded',
        durationMs: 840,
        argumentsSha256: ToolCallReceipt::argumentsSha256($arguments),
        actionId: $actionId,                 // the action_id of the LumoAuth decision, when you have one
        taskId: $taskId,
    ),
    ['tool' => 'shell__exec', 'decision' => 'blocked'],   // an array works too
]);
```

A receipt never holds arguments or results. It can hold a SHA-256 digest of the
arguments, which `argumentsSha256()` computes in the same way in every LumoAuth SDK.
The decision is `allowed`, `approved`, `denied`, `refused`, `expired` or `blocked`, and
the outcome is `succeeded`, `failed` or `not_run`. A call that was not allowed has the
outcome `not_run`. The optional fields are `serverId`, `durationMs`, `argumentsSha256`,
`auditId` (the `audit_id` of the Ask answer), `occurredAt`, `errorCode` (a short code,
not a message), `actionId`, `taskId` and `traceparent`. The SDK checks every value and
throws `LumoAuthValidationError` before a request is made. More than 50 receipts go out
as several requests of 50. The call does not retry.

**Ask a user to approve one action.** The agent can ask a user on the user's own device
before it acts for them. `requireUserAuthorization()` sends the request, waits, and
returns only when the user approved and LumoAuth issued a token for that action:

```php
$approved = $agent->requireUserAuthorization(
    ['type' => 'email_access', 'actions' => ['send'], 'identifier' => 'board@acme.com'],
    loginHint: 'ada@acme.com',
    bindingMessage: 'Send Q3 report to board list',
    onPending: fn (?string $text) => $log->info($text ?? 'waiting'),
);

$approved->accessToken;            // the token for this one action; valid for minutes
$approved->authorizationDetails;   // what was approved
```

A denial throws `LumoAuthApprovalDeniedError`, and a request that expires throws
`LumoAuthApprovalTimeoutError`. Name the user with `loginHint` or with `idTokenHint`,
never with both. `startUserAuthorization()` and `pollUserAuthorization()` make the two
steps separately: a poll returns a pending result as a value until the user answers.

**Get a token with workload attestation.** An agent with the **Workload** identity type
has no secret. Its runtime (GitHub Actions, AWS, Azure, Google Cloud, Kubernetes or
SPIFFE) gives the workload an OIDC token, and `attest()` exchanges it for a short-lived
access token of the agent. The request sends no credential of the client.

```php
$base = new LumoAuth(orgId: 'acme-corp');
$t = $base->agents->attest('agt_0123456789abcdef', $oidcToken, scopes: ['orders:read']);
// ['access_token' => '…', 'token_type' => 'Bearer', 'expires_in' => 900, 'scope' => 'orders:read', 'identity' => [...]]
```

LumoAuth accepts each OIDC token once, so fetch a new one from the platform for every
call. `scopes` asks for fewer values than the agent's capabilities. `dpop:` (a
`DpopProofSigner`) binds the token to a key. A refused token throws
`LumoAuthAuthenticationError` with the code `attestation_rejected`.

**Ask before acting.** `ask()` returns the decision with a reason and an audit ID.
`isAllowed()` returns only the `bool`. Pass the W3C `traceparent` of your span as the
third argument: LumoAuth then writes its trace ID on the audit entries of the decision.

```php
$decision = $agent->agents->ask('email:send', ['to' => 'cfo@acme.com'], traceparent: $traceparent);
// ['allowed' => true, 'action' => 'email:send', 'reason' => '…', 'decided_by' => 'capability', 'audit_id' => '…']

if (!$agent->agents->isAllowed('records:delete')) {
    return;
}
```

The same `pep` rule as ABAC applies to the context: `ip`, `userAgent`, `requestMethod`
and `requestPath` describe the request that LumoAuth received.

**Look at the agent itself.**

```php
$me     = $agent->agents->me();             // ['identity' => […], 'capabilities' => […], 'workspace' => […]]
$caps   = $agent->agents->capabilities();   // capability names from userinfo
$budget = $agent->agents->budget();         // the budget policy, or [] when none is set
// LumoAuth does not see your model calls: report their tokens and cost so that
// token and cost limits apply. $report['budget']['exhausted'] means the next call gets 429.
$report = $agent->agents->reportUsage(tokens: 1530, costUsd: 0.0042);
$info   = $agent->agents->info();           // the full userinfo response
```

**Register an agent.** `register()` creates an agent in the organization. It needs a
user access token with the `admin` or `admin:agents:write` scope.

```php
$admin = new LumoAuth(orgId: 'acme-corp', tokenProvider: fn () => $adminAccessToken);

$created = $admin->agents->register(
    name: 'Invoice assistant',
    clientId: 'client_…',
    description: 'Drafts and sends invoices',
    capabilities: ['invoices:read', 'invoices:send'],
);
```

### Token vault: tokens for outside services

An agent that calls an outside API (GitHub, Google, Slack, …) for a person gets the token
from the LumoAuth token vault: the person linked their account once, and allowed this
agent to use it. The agent never sees a refresh token.

```php
$connections = $agent->listConnections();   // connection_id, provider, user_delegated, machine_grant_status, …
$github = $agent->getConnectionToken('conn_…', userId: 'maya@example.com');
// ['access_token' => '…', 'token_type' => 'Bearer', 'expires_at' => '…', 'scopes' => ['repo']]
```

Without `userId` the agent gets the connection's own (machine) token. Use the token at
once, never log it, and ask again when it expires. The refusals are typed:

| Class | Code | Meaning |
|---|---|---|
| `LumoAuthNotFoundError` | `grant_not_found` | Nobody linked an account, or the person is unknown |
| `LumoAuthNotFoundError` | `connection_not_found` | No such connection |
| `LumoAuthPermissionDeniedError` | `agent_not_allowed` | The connection does not allow this agent |
| `LumoAuthPermissionDeniedError` | `delegation_not_allowed` | The person did not allow this agent on their account |
| `LumoAuthPermissionDeniedError` | `delegation_not_permitted` | The agent may not act for users |
| `LumoAuthPermissionDeniedError` | `insufficient_scope` | The token was narrowed with a scope |
| `LumoAuthApiError` (409) | `grant_revoked`, `grant_expired`, `refresh_failed` | The linked account must be linked again |

The calls need the agent's own token, which `LumoAuthAgent` sends. They are also on
`$lumo->agents`.

### Human approvals

Before an agent takes an action that is hard to undo, it can ask a person to approve it.
LumoAuth sends a push notification to the person's phone, and the person taps approve or
deny in the LumoAuth mobile app. Approvals need an agent credential.

```php
$approval = $agent->approvals->require(
    taskId: 'wire-7741',
    reason: 'Wire $4,500 to vendor INV-7741',
    onBehalfOf: 'ada@acme.com',
    impact: 'high',              // low, medium (default), high or critical
);

sendWire();   // runs only after the person approved
```

`require()` returns only when the person approved and LumoAuth counted one use of the
approval. Every other outcome throws, so the line after `require()` never runs after a
denial or a timeout:

| Outcome | What `require()` does |
|---|---|
| The person approved | Redeems one use, then returns an `ApprovalResult` with the status `approved` and the `redemption` |
| The person approved, and LumoAuth refused the use | Throws the error of `redeem()`, such as `LumoAuthApiError` with the code `grant_used` |
| The person denied | Throws `LumoAuthApprovalDeniedError` |
| The request expired, or `timeoutS` passed while it was pending | Throws `LumoAuthApprovalTimeoutError`. `$e->approval->status` is `expired` or `pending` |
| LumoAuth answered with a status that the SDK does not know | Throws `LumoAuthApprovalDeniedError`. The message names the status |
| No prompt reached the person | Throws `LumoAuthApprovalNotDeliveredError` (see below) |
| A call failed | Throws the usual error, such as `LumoAuthApiError` or `LumoAuthNetworkError` |

`require()` sends the request and then polls the status. It polls every `pollIntervalS`
seconds, which is 1.5 by default. It stops when the person answers or when `timeoutS`
seconds pass. The default is 125, or `expiresIn` plus 5 when you pass `expiresIn`: the wait
is a little longer than the request stays open. The `ApprovalResult` has `status`, `token`,
`taskId`, `impact`, `reason`, `respondedAt` and `approvedBy`. `approvedBy` is the LumoAuth
user ID of the person who approved, as a string. The two approval errors carry the last
result as `$e->approval`.

**Bind the approval to one exact call.** Pass the tool call that you are about to make as
`call`, with its name and its arguments. The SDK computes the digest of the call and sends
it as `authorization_details.call_sha256`, so the approval is good for that call only:

```php
$arguments = ['order_id' => 'order_8841', 'amount' => '50.00', 'currency' => 'USD'];

$approval = $agent->approvals->require(
    taskId: 'refund-order-8841',
    reason: 'The customer reported a damaged item in order 8841',
    call: ['name' => 'create_refund', 'arguments' => $arguments],
);

createRefund($arguments);   // the same arguments, after LumoAuth counted the use
```

After the approval, `require()` redeems one use with the same digest before it returns.
`$approval->redemption` holds LumoAuth's answer (`use`, `maxUses`, `usesRemaining`,
`expiresAt`), and `$approval->callSha256` holds the digest. An approval that was used
once cannot cover a second call, and an approval for one call cannot cover another call.
The name of a call has 1 to 128 characters, and the arguments are a JSON object. The SDK
checks both before any request, and it never shortens a name.

`LumoAuth\CallDigest::of($name, $arguments)` is the same computation as a public helper.
Use it where your code redeems in another process than the one that asked:

```php
use LumoAuth\CallDigest;

$digest = CallDigest::of('create_refund', $arguments);   // 64 lower-case hex characters
```

The digest is the SHA-256 hash of the canonical JSON form (RFC 8785) of the name and the
arguments. LumoAuth and every LumoAuth SDK compute the same value for the same call. PHP
needs three rules, because a PHP array is both a list and a map:

- No arguments are the empty object: pass `null` or `[]`.
- Inside the arguments an empty array is the JSON array `[]`. Write an empty object as
  `new \stdClass()`.
- Decode arguments that arrive as JSON text with `json_decode($json)`, not with
  `json_decode($json, true)`. The second form turns `{}` into `[]`, and the digest differs.

A number is read as a double, as in JavaScript, so `3.0` and `3` are the same value.
Write every amount of money as a string. `CallDigest::canonical($name, $arguments)`
returns the text that is hashed, so that you can compare it with another implementation.

Pass `redeem: false` for an approval with more than one use, and for code that runs the
action in another process. `require()` then returns without a redemption, and you call
`redeem()` right before each run.

To read the outcome as a value, call `requestAndWait()`. It takes the same arguments
without `redeem`, and it never redeems a use. It returns the result for the statuses
`approved`, `denied`, `expired` and `pending` (the timeout ended first). You must check
the result, and call `redeem()`, before you act:

```php
$result = $agent->approvals->requestAndWait('wire-7741', 'Wire $4,500 to vendor INV-7741', 'ada@acme.com', 'high');
if (!$result->isApproved()) {
    return;   // denied, expired or still pending
}
$agent->approvals->redeem($result->token);   // throws when LumoAuth does not count the use
sendWire();
```

`isApproved()` is true only for the status `approved`. `requestAndWait()` throws
`LumoAuthValidationError` for a status that the SDK does not know, and it throws the same
errors as `require()` for a prompt that reached nobody and for a failed call.

**Approval by the agent's owner.** Leave `onBehalfOf` out, and LumoAuth asks the user who
is set as the agent's owner. The owner answers in the portal, on the page at
`approval_url`, or in the LumoAuth app. `onCreated` gives you the answer of the first
step, so that the agent can show the link while it waits:

```php
$approval = $agent->approvals->require(
    taskId: 'email-summary-doc-001',
    reason: 'Email the summary of doc-001 to the finance team',
    onCreated: fn (array $created) => print("Approve here: {$created['approval_url']}\n"),
);
```

The result has `delivery` (such as `['inbox', 'push']`) and `approvalUrl`.

**State the action as facts.** `authorizationDetails` is one object that states what the
person approves: `type`, `actions`, `identifier`, `amount`, `currency`, `max_uses`. The
SDK sends it unchanged, so write an amount as a string. With `call`, the SDK adds
`call_sha256` to a copy of your object. `expiresIn` is the number of seconds that the
request stays open, and `require()` then waits that long. When the facts state an amount
and there is no `call`, `require()` redeems the use with that amount and currency:

```php
$approval = $agent->approvals->require(
    taskId: 'refund-order-8841',
    reason: 'The customer reported a damaged item in order 8841',
    onBehalfOf: 'ada@acme.com',
    impact: 'high',
    expiresIn: 300,
    authorizationDetails: ['type' => 'refunds', 'actions' => ['create'], 'identifier' => 'order_8841', 'amount' => '50.00', 'currency' => 'USD'],
);

refund();   // runs only after LumoAuth counted the use for 50.00 USD
```

**Redeem by yourself.** With `redeem: false`, and after `requestAndWait()`, your code
calls `redeem()` right before the action. LumoAuth counts one use and compares what you
send with the approved facts:

```php
$approval = $agent->approvals->require(
    taskId: 'refund-batch-12',
    reason: 'Refund the three orders of batch 12',
    authorizationDetails: ['type' => 'refunds', 'actions' => ['create'], 'max_uses' => 3],
    redeem: false,
);

foreach ($orders as $order) {
    $agent->approvals->redeem($approval->token);
    refund($order);   // runs only after LumoAuth counted this use
}
```

`redeem()` takes the digest as `callSha256`, or the call itself as `call`, and an amount
with its currency. It returns an `ApprovalRedemption` (`use`, `maxUses`, `usesRemaining`,
`expiresAt`) only when LumoAuth answered 200 and confirmed the use. Every other answer
throws, and the action must not run. The error's `errorCode` is LumoAuth's code:
`not_approved`, `call_mismatch`, `amount_mismatch`, `grant_used`, `grant_not_active`,
`limit_exceeded`, `call_required` or `amount_required`. The SDK never repeats a
redemption by itself, because a second request counts a second use.

**Limits on approvals.** LumoAuth answers 429 when a limit stops a request, and the SDK
throws a typed error that carries the facts. Both classes extend
`LumoAuthRateLimitError`, so a `catch` for that class still works. The SDK does not
retry either answer.

| Error | When | What it carries |
|---|---|---|
| `LumoAuthTooManyPendingApprovalsError` | Too many approval requests wait for an answer | `scope`, `maxPending`, `pending`, `retryAfter` |
| `LumoAuthLimitExceededError` | A limit rule of the organization refuses the action | `limit` (the rule, as LumoAuth sent it), `limitId()`, `retryAfter` |

```php
use LumoAuth\Error\LumoAuthLimitExceededError;
use LumoAuth\Error\LumoAuthTooManyPendingApprovalsError;

try {
    $agent->approvals->require('refund-order-8841', 'Refund order 8841', call: $call);
} catch (LumoAuthTooManyPendingApprovalsError $e) {
    // $e->pending of $e->maxPending requests wait. Ask again after $e->retryAfter seconds.
} catch (LumoAuthLimitExceededError $e) {
    // $e->getMessage() names the limit. $e->retryAfter is the number of seconds until it resets.
}
```

To poll yourself, call the steps one by one. `wait()` returns the last status as a value,
so check it:

```php
$created = $agent->approvals->create('wire-7741', 'Wire $4,500 to vendor INV-7741', 'ada@acme.com', 'high');
$status  = $agent->approvals->status($created['approval_token']);
$final   = $agent->approvals->wait($created['approval_token'], pollIntervalS: 2, timeoutS: 60);
```

Sometimes LumoAuth cannot send a push prompt, and the approval cannot happen in this
call:

- The person has no enrolled device. The server emails them a plain notice without an
  approval link and answers 202. The server gives the same answer when the person does not
  exist, so that the endpoint does not reveal which email addresses have accounts.
  `create()` returns `status` set to `email_fallback_sent` and `approval_token` set to
  `null`. There is nothing to poll.
- The person has no enrolled device, and the email could not be sent. The server answers
  428.

`require()` throws `LumoAuthApprovalNotDeliveredError` in both cases. It never treats
them as approved. `create()` throws the same error for a 428. The error's `reason` is
`email_fallback_sent` or `no_enrolled_device`, and `taskId` holds the task ID.

```php
use LumoAuth\Error\LumoAuthApprovalNotDeliveredError;

try {
    $agent->approvals->require('wire-7741', 'Wire $4,500 to vendor INV-7741', 'ada@acme.com', 'high');
} catch (LumoAuthApprovalNotDeliveredError $e) {
    // $e->reason is 'email_fallback_sent' or 'no_enrolled_device'.
    // Ask the person to enroll the LumoAuth app, then try again.
}
```

### Just-in-time permissions

JIT permissions give an agent narrow access for one task and only for a short time. The
agent creates a task, requests the permissions that it needs, and receives a short-lived
token. Completing the task revokes every token issued for it.

```php
$task = $agent->jit->createTask(name: 'Analyse Q4 report', taskType: 'analysis', onBehalfOf: 'ada@acme.com');

$request = $agent->jit->request(
    $task['task_id'],
    ['type' => 'file_access', 'actions' => ['read'], 'identifier' => 'report_q4.pdf'],
    justification: 'Summarise the Q4 report',
    ttl: 300,                       // seconds; capped at Jit::MAX_TTL (900)
);

if ($request['status'] === 'pending') {
    // a person must approve; poll until the status changes
    $request = $agent->jit->status($request['request_id']);
}

if ($request['status'] === 'approved') {
    $token = $agent->jit->token($request['request_id']);   // ['access_token' => …, 'expires_in' => …]
}
// jit->token() throws for a request that is not approved. It never returns an empty token.

$agent->jit->completeTask($task['task_id']);
```

The second argument of `request()` is one RFC 9396 authorization details object, and it
needs a `type`. Low-risk requests are approved at once. High-risk requests stay `pending`
until a person approves them. A request status is `pending`, `approved`, `denied`,
`expired`, `used` or `revoked`. People who review JIT requests use `pending()`, which returns
the list of pending requests, and `evaluateTask($taskId)`, which runs the risk evaluation of a
task now and does not close it. Both need a user access token with `jit:approve`. A portal test token is
not accepted on the JIT calls.

**Redeem a grant before the action.** The code that is about to run the action asks
LumoAuth to count one use of the grant, and it runs the action only after `redeem()`
returned. There are two forms:

```php
// An API that received the JIT token: the token is the credential of the request.
$lumo->jit->redeem(token: $jitToken, call: ['name' => 'create_refund', 'arguments' => $arguments]);

// The agent itself, with the ID of the grant and its own credential.
$agent->jit->redeem(grantId: $grantId, amount: '50.00', currency: 'USD');
```

With `token`, the request carries the JIT token and nothing of your client: no API key,
no client credential and no DPoP proof. Without `token`, `grantId` is required. Pass the
call as `call`, or its digest as `callSha256`. Write an amount as a string with its
currency, because a number has more than one spelling.

`redeem()` returns a `JitRedemption` (`grantId`, `agentId`, `taskId`, `use`, `maxUses`,
`usesRemaining`, `expiresAt`) only when LumoAuth answered 200 and confirmed the use.
Every other answer throws, and the action must not run. The error's `errorCode` is
LumoAuth's code, such as `call_mismatch`, `amount_mismatch`, `grant_used` or
`grant_not_active`. A limit rule throws `LumoAuthLimitExceededError`. The SDK sends one
request and never repeats it, because a second request could count a second use.

**A task inside another task.** When one agent hands a part of its work to another
agent, pass the first task's ID to the second:
`$agent->jit->createTask(name: 'summarize', taskType: 'analysis', parentTaskId: $parentId)`.
LumoAuth records the new task below the parent, so the audit log shows both tasks as one
chain. The answer's `parent_task_id` holds the parent that LumoAuth recorded.

### Delegation and token exchange

Token exchange (RFC 8693) lets an agent act for a user. The agent sends the user's token
as the subject and its own token as the actor. LumoAuth returns a new token whose `act`
claim records the chain of actors.

```php
use LumoAuth\Resource\Auth;
use LumoAuth\Resource\Delegation;

$delegated = $lumo->delegation->exchange(
    subjectToken: $userAccessToken,
    actorToken: $agentAccessToken,
    scopes: ['documents:read'],
    resource: 'https://api.example.com',   // becomes the token's aud
);

$actors = Delegation::parseActorChain($delegated['access_token']);   // outermost actor first
$sub    = Delegation::subject($delegated['access_token']);
```

`parseActorChain()` and `subject()` decode the token without checking its signature. Use
them for display and logging, not for access decisions.

**Choosing the audience.** `resource` is an absolute https URL (RFC 8707), and it becomes
the token's `aud`. LumoAuth does not set `aud` from `audience`. Without `resource`, a token
that an agent receives for a user is bound to the agent's own ID.

**Declaring the token type.** The lower-level `auth->tokenExchange()` lets you declare
the type of each token. The server checks every token against its declared type and
answers a mismatch with `invalid_grant`.

| Constant | Use it for |
|---|---|
| `Auth::ACCESS_TOKEN_TYPE` | An opaque or `at+jwt` access token. This is the default. |
| `Auth::JWT_TOKEN_TYPE` | An `at+jwt` access token, or a workload identity token from another platform |
| `Auth::ID_TOKEN_TYPE` | An OpenID Connect ID token that was issued to the exchanging client |
| `Auth::REFRESH_TOKEN_TYPE` | A refresh token that was issued to the exchanging client. It is refused as the subject when an agent acts for a user. |

```php
$token = $lumo->auth->tokenExchange(
    subjectToken: $idToken,
    subjectTokenType: Auth::ID_TOKEN_TYPE,
    actorToken: $agentAccessToken,
    resource: 'https://api.example.com',
);
```

The subject must still be active. A deactivated or blocked user, or a suspended agent,
gets `invalid_grant`. JIT tokens, logout tokens and other special-purpose tokens are
never accepted as the subject or the actor.

**Exchange as an application.** An agent that sends its own token as `actorToken` needs
no client authentication. A confidential application (with token exchange turned on in
its settings) passes `clientId` with `clientSecret`, sent as HTTP Basic, or in the form
body with `clientAuthMethod: 'client_secret_post'`. A `private_key_jwt` application
passes `clientAuth: ClientAuth::privateKeyJwt('client_…', $signer)`, which signs a new
assertion per request, or `clientAssertion` (a JWT that you signed yourself).

```php
$token = $lumo->auth->tokenExchange(
    subjectToken: $userAccessToken,
    resource: 'https://api.example.com',
    clientId: 'client_…',
    clientSecret: getenv('LUMOAUTH_CLIENT_SECRET'),
);
```

**Consent helpers.** The person consents to an application of your organization, never to
the agent. Pass the application's client ID and one of its registered redirect URIs:

```php
$verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$url = $lumo->delegation->consentUrl('client_…', 'https://app.example.com/callback',
    ['openid', 'documents:read', 'offline_access'], $state, codeChallenge: $challenge);

// On the callback: the application redeems the code (never the agent).
$tokens = $lumo->delegation->exchangeCode($code, 'https://app.example.com/callback',
    'client_…', getenv('APP_CLIENT_SECRET'), codeVerifier: $verifier);
```

Then exchange `$tokens['access_token']` with the agent's token (`delegation->exchange()`).
`refreshUserToken()` and `revoke()` take the application's client ID and secret too:
revoking the person's refresh token ends every delegated token of that grant. Without a
`codeChallenge`, `consentUrl()` adds `prompt=consent` and `access_type=offline`, as in
earlier releases.

### Tokens for MCP servers

`mcp->getToken()` exchanges the client's current token for a token that is bound to one
MCP server:

```php
$token = $agent->mcp->getToken('https://mcp.example.com/mcp');
$token = $agent->mcp->getToken('https://mcp.example.com/mcp', subjectToken: $someOtherToken);
```

The server ID is the MCP server's https URL: the Resource URI that is registered for the
server in LumoAuth. That URL is its RFC 8707 resource identifier. The method sends it as
`resource`, and LumoAuth puts it in the token's `aud`. The MCP server can then check that
the token was issued for it. The method also sends the URL as `audience`, which LumoAuth
ignores.

The token names exactly one MCP server, and it works only at that server. LumoAuth's own
API rejects it. When the MCP server requires DPoP, use `mcp->exchange($serverId, $token,
$dpop)` (or `LumoAuthAgent::getMcpToken()` with `dpop` on): the exchange carries a proof,
LumoAuth answers `token_type: DPoP`, and `$dpop->headers($method, $url, $token)` signs
each request to the MCP server. `getToken()` sends no DPoP proof.

The method checks the server ID before it sends anything. When the ID is not an absolute
`http` or `https` URL, or when it has a fragment, the method throws
`LumoAuthValidationError`. An ID such as `urn:mcp:financial-data` fails this check.
LumoAuth accepts `http` only for localhost and private hosts.

### Per-tool checks for MCP servers

LumoAuth can decide which tools a caller may run on a registered MCP server. There are
two ways to ask.

**From the MCP server.** The MCP server first verifies the caller's token. It then asks
LumoAuth with its own client credentials token, which needs the scope `mcp:authorize`.
The server's client must also be listed in the MCP server's `tool_authorizer_client_ids`.
Never forward the caller's token to LumoAuth. The MCP specification (revision 2026-07-28)
forbids token passthrough.

```php
$base = new LumoAuth(orgId: 'acme-corp');
$own = $base->auth->clientCredentials(getenv('MCP_CLIENT_ID'), getenv('MCP_CLIENT_SECRET'), ['mcp:authorize']);
$lumo = new LumoAuth(orgId: 'acme-corp', tokenProvider: fn () => $own['access_token']);

// $claims holds the caller's verified MCP token.
$isAgent = str_starts_with($claims['sub'], 'agent_');
$decision = $lumo->mcp->authorizeTool(
    serverId: 'mcp_0123456789abcdef01234567',
    subjectType: $isAgent ? 'agent' : 'user',
    subjectId: $claims['sub'],
    tool: 'search_invoices',
);
if (!$decision->allowed) {
    // refuse the tool call
}
```

`$serverId` is the ID of the registered MCP server (`mcp_…`), not its Resource URI. For a
user, the subject ID is the user ID: the `sub` of the MCP token. For an agent, pass the
`sub` as it is (`agent_agt_…`) or the agent ID (`agt_…`). The result is a
`McpToolDecision` with `allowed`, `subjectType`, `subjectId`, `resourceType` (`mcp_tool`)
and `resourceId` (`<serverId>/<tool>`).

**From the agent itself.** An agent can ask about its own access with its own credential:

```php
$decision = $agent->agents->authorizeMcpTool(serverId: 'mcp_0123456789abcdef01234567', tool: 'search_invoices');
if ($decision->allowed) {
    // call the tool
}
```

The result is an `AgentMcpToolDecision` with `allowed`, `agentId`, `resourceType` and
`resourceId`. An unknown or inactive server throws `LumoAuthNotFoundError` with the code
`unknown_server`.

**A deny is a result.** When LumoAuth answers 403 with `"allowed": false`, both methods
return the decision with `allowed` set to `false`. They do not throw. Other errors throw
as usual. `mcp->authorizeTool()` throws `LumoAuthPermissionDeniedError` when the token
lacks `mcp:authorize` (`insufficient_scope`). It throws the same error when the MCP
server does not list the client in `tool_authorizer_client_ids` (`forbidden`).

Both methods check their input before they send anything. The subject type must be `user`
or `agent`. The IDs and the tool name must not be empty. The server ID and the tool name
must not contain `/`, `:`, `#`, `*` or a control character, such as a line feed or a tab.
A space is allowed. Each of the two has at most 80 bytes of UTF-8
text, which is how LumoAuth counts: 40 letters `ä` are 80 bytes. Bad input throws
`LumoAuthValidationError`, and the SDK never shortens a name.

### Workload Authorization Grant: tokens at another authorization server

An agent often needs a token from an authorization server that is not its own, for
example the one in front of a partner's MCP server. With a
[Workload Authorization Grant](https://docs.lumoauth.dev/agents/workload-authorization-grant)
the agent needs no client registration and no secret there. LumoAuth signs a short
statement that names the agent, the grant. The other authorization server trusts your
organization and gives the agent an access token for the grant.

The agent makes two calls:

```php
use LumoAuth\LumoAuthAgent;

$agent = new LumoAuthAgent();   // an enrolled agent, or one with a private key or a secret

// 1. Ask LumoAuth for a grant for that authorization server
$grant = $agent->requestWorkloadGrant('https://auth.tickets.example');

// 2. Present the grant there and get an access token for one resource
$token = $agent->redeemWorkloadGrant(
    $grant,
    'https://tickets.example/mcp',
    tokenEndpoint: 'https://auth.tickets.example/oauth/token',
);
$accessToken = $token['access_token'];
```

Before the first call works, an administrator of your organization does two things in
the portal under **AI Agents → Agents → Agent platforms**. They list the authorization server with
the agents that get a grant for it. They also switch **Issue grants for your own agents**
on.

The first argument of `requestWorkloadGrant()` is the issuer identifier of the other
authorization server. Pass it exactly as it is listed in the portal. A trailing slash
counts. `scopes:` (a list or one string) asks for some of the scopes that are listed for
that server. Without it the grant carries all of them. The call returns a
`LumoAuth\OAuth\WorkloadGrant` with `grant`, `expiresIn`, `scope` and `audience`.

`redeemWorkloadGrant()` sends the grant with one `resource`, the API or MCP server that
the token is for. The grant is the only credential of this call. The SDK sends no client
ID, no secret and no API key with it. `tokenEndpoint:` is the token endpoint of the other
authorization server, an absolute `https` URL. Without it the grant goes to the token
endpoint of your own organization. The call returns the token response as an array.

A grant is valid for a few minutes and works once. The answer never holds a refresh
token. When the access token expires, request a new grant and redeem it.

Four things to know:

- Use the agent's normal token. LumoAuth refuses a grant request that comes with a
  scope-narrowed agent token (an agent with `scopes:`, or `authenticate($scopes)`).
- An agent that was created with `dpop: true` sends a DPoP proof with both calls. The
  access token is then bound to the agent's key when the other server supports DPoP.
  Check `$token['token_type']`, and send the token with `$agent->dpopHeaders()` when it
  is `DPoP`.
- LumoAuth answers `invalid_target` when the authorization server is not listed or the
  agent is not named for it, and `invalid_scope` for a scope that is not listed. Both
  throw `LumoAuthApiError` with that `errorCode`.
- The SDK sends the grant to the token endpoint only. It does not follow a redirect: a
  redirect answer throws `LumoAuthApiError`. [Configuration](#configuration) says what
  this means for a PSR-18 client that you pass.

On a plain client the same calls are
`$lumo->auth->requestWorkloadGrant($subjectToken, $audience)`, which takes the agent's
access token, and `$lumo->auth->redeemWorkloadGrant($grant, $resource)`.

**Your organization as the authorization server.** When your organization accepts the
agents of another platform (the platform is registered under **AI Agents → Agents → Agent
platforms**), an agent of that platform redeems its grant at your token endpoint. With
this SDK that is `$lumo->auth->redeemWorkloadGrant($grant, $resource)` on a client that
is configured for your organization, without `tokenEndpoint:`.

### Transaction tokens for a call chain

A request often passes through several services. The entry service exchanges the token
of the incoming request for a transaction token and sends that token to the services
behind it. The token lasts 300 seconds. It carries the user, the scope, the purpose and
the name of the entry service, so the internal services do not need the user's access
token.

```php
$lumo = new LumoAuth(clientId: 'client_…', clientSecret: getenv('LUMOAUTH_CLIENT_SECRET'), orgId: 'acme-corp');

$txn = $lumo->auth->requestTransactionToken(
    $incomingAccessToken,
    purpose: 'schedule-meeting',
    scopes: ['calendar:read'],       // fewer scopes than the incoming token holds
);

$internal->request('GET', '/slots', ['headers' => ['Txn-Token' => $txn->token]]);
```

A transaction token is not an access token: send it in the `Txn-Token` header, never in
`Authorization`. The subject is an access token by default. Pass
`subjectTokenType: Auth::ID_TOKEN_TYPE` or `Auth::JWT_TOKEN_TYPE` for another kind. A
refresh token is refused. `$agent->requestTransactionToken($incomingToken)` makes the
same call with the agent's own credential. An internal service checks the token with
`TransactionTokenVerifier`: see
[Check the tokens that your API receives](#check-the-tokens-that-your-api-receives).

The organization switches transaction tokens on in its settings. While they are off,
the call throws `LumoAuthApiError` with the code `invalid_request`.

### Cross App Access: tokens at another application without a second consent

A user who signed in to your application with LumoAuth can use another application's
API without a second consent page. Your application exchanges the user's ID token for an
identity assertion (ID-JAG) that names the other application's authorization server.
The assertion is then presented at that server for an access token.

```php
// At the identity provider: the organization that signed the user in.
$assertion = $lumo->auth->requestIdentityAssertion(
    $idToken,
    'https://auth.wiki-app.example.com',     // the issuer of the other authorization server, as it publishes it
    scopes: ['mcp:read'],
    resource: 'https://mcp.wiki-app.example.com',
);

// At the other authorization server, when it is a LumoAuth organization: a client that
// is configured for that organization, with the credentials of your application there.
$wiki = new LumoAuth(clientId: 'client_…', clientSecret: getenv('WIKI_CLIENT_SECRET'), orgId: 'wiki-app');
$tokens = $wiki->auth->redeemIdentityAssertion($assertion);
// ['access_token' => '…', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => 'mcp:read']
```

The audience is sent exactly as you give it, and a trailing slash counts. An assertion
lasts five minutes and works once, so request one each time and do not store it. The
answer of `redeemIdentityAssertion()` holds no refresh token: request a new assertion
when the access token expires. `dpop:` binds the access token to a key. Both calls need
a client credential, and a client without one throws `LumoAuthConfigError` before a
request is made.

### Trace context

Every request to LumoAuth carries a W3C `traceparent` header. LumoAuth writes the trace
ID on its audit entries, so you can find the entries of one piece of work. The SDK takes
the value from the first of these sources that gives a valid one:

1. the `traceparent` argument of a call that has one (`ask()`, `isAllowed()`);
2. the `traceparentProvider` of the client, a function that returns the value;
3. the current span of OpenTelemetry, when the package `open-telemetry/api` is installed;
4. a new trace that the SDK starts.

```php
use LumoAuth\TraceContext;

$trace = TraceContext::newTraceparent();   // one trace for several calls
$lumo = new LumoAuth(traceparentProvider: fn () => $trace);

TraceContext::isValidTraceparent($trace);  // true
TraceContext::traceIdOf($trace);           // the 32 hex characters to search the audit log for
```

One call of the SDK uses one trace ID for all its requests: `require()` for the create
request and every poll, and `enroll()` for the start and every poll. A value that is not
valid is never sent. A `traceparent` header that you set on a request yourself is kept.
`open-telemetry/api` is optional: the SDK does not require it, and it works the same
without it. A request to another server gets no `traceparent` header from the SDK.

### Verify requests from personal agents

A personal agent is an AI assistant that acts for one person, and it sends a
`Poppy-Session` header to your API, as the Personal Agent Protocol defines. The `poppy`
namespace asks LumoAuth to verify that header. The answer says who the request is from:
the personal agent, the user, the Session and the account.

**Set up the application.** These calls do not use the API key or a bearer token. They
authenticate with HTTP Basic as one of your organization's confidential applications.
Under **Applications**, add the `poppy:verify` scope to the allowed scopes of that
application. Then give its client ID and client secret to the client:

```php
use LumoAuth\LumoAuth;

$lumo = new LumoAuth(
    orgId: 'acme-corp',
    clientId: getenv('LUMOAUTH_CLIENT_ID'),
    clientSecret: getenv('LUMOAUTH_CLIENT_SECRET'),
);
```

Without these arguments, the client reads `LUMOAUTH_CLIENT_ID` and
`LUMOAUTH_CLIENT_SECRET`. When they are missing, every `poppy` call throws
`LumoAuthConfigError` and sends nothing.

**Set the public origin.** The personal agent signs each Session header for the address
that it called, for example `https://shop.example.com/api/orders`. Behind a proxy or a
load balancer, your server sees another host. The public origin therefore comes from your
configuration. The SDK never builds the address from the `Host` header or from the
`X-Forwarded-*` headers. The origin may carry a base path, such as
`https://example.com/shop`.

**Symfony.** Configure the bundle, and put `#[RequirePoppySession]` on a controller or on
an action:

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

**Laravel.** Set the values in `.env`, and add the `lumoauth.poppy` middleware to a
route. The scopes that the operation needs follow the colon:

```dotenv
LUMOAUTH_ORG_ID=acme-corp
LUMOAUTH_CLIENT_ID=client_…
LUMOAUTH_CLIENT_SECRET=…
LUMOAUTH_POPPY_PUBLIC_ORIGIN=https://shop.example.com
```

```php
<?php
// routes/api.php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use LumoAuth\Laravel\Http\Middleware\RequirePoppySession;

// A signed-out operation: every verified personal agent may call it.
Route::get('/catalog', function (Request $request) {
    $who = RequirePoppySession::verification($request);

    return [
        'products' => ['stormline-shell-m', 'trail-socks-3'],
        'session' => $who->session->id,           // store a cart under this ID
        'signed_in' => $who->signedIn,
    ];
})->middleware('lumoauth.poppy');

// An account operation: the access token must carry the scope.
Route::get('/orders', function (Request $request) {
    $who = RequirePoppySession::verification($request);

    return ['account' => $who->account->sub, 'agent' => $who->clientId];
})->middleware('lumoauth.poppy:orders:read');
```

Both helpers do the same three things:

- **Verified request.** The action runs, and it gets a `PoppyVerification`.
- **Rejected request.** The action does not run. The personal agent gets the response
  that LumoAuth gave. The helper sends its status, every header and its body, and it adds
  nothing.
- **SDK error.** The action does not run, and nothing is relayed. LumoAuth could not be
  reached, the protocol is switched off for the organization (LumoAuth answers 404), or
  LumoAuth rejected your own application. The personal agent gets `503` with
  `{"error": "temporarily_unavailable", "error_description": "Requests from personal
  agents cannot be verified right now."}` and `Cache-Control: no-store`. The cause is
  logged as a warning (Symfony: the `logger` service; Laravel: the application log).

The helpers send the full path of the request, exactly as the client sent it. This
includes the prefix when the application runs under a path prefix. The helpers never read
the request body. See the
[Symfony bundle](packages/symfony-bundle/README.md#verify-requests-from-personal-agents)
and the [Laravel package](packages/laravel/README.md#verify-requests-from-personal-agents)
for the options of each helper.

**Without a helper.** Call `verifyRequest()` yourself, and relay a rejection with one
line:

```php
use LumoAuth\Error\LumoAuthError;

try {
    $who = $lumo->poppy->verifyRequest(
        method: $_SERVER['REQUEST_METHOD'],
        url: 'https://shop.example.com' . $_SERVER['REQUEST_URI'],   // the origin from your configuration
        headers: getallheaders(),
        requiredScope: 'orders:read',
    );
} catch (LumoAuthError $e) {
    error_log($e->getMessage());   // about your own application: never send it to the personal agent
    http_response_code(502);
    exit;
}

if (!$who->active) {
    $who->response->send();   // the status, the headers and the body that LumoAuth gave
    exit;
}

header('Content-Type: application/json');
echo json_encode(['account' => $who->account->sub, 'agent' => $who->clientId]);
```

Pass all the headers of the request. `verifyRequest()` sends only the five headers that
the protocol reads: `Poppy-Session`, `Poppy-Version`, `Poppy-Extensions`, `Authorization`
and `DPoP`. A cookie or an API key in the request never reaches LumoAuth. The method also
drops the query of the URL.

`verifyRequest()` takes three options:

| Option | Meaning |
|---|---|
| `requiredScope` | The scopes that the operation needs, as a string or a list. Leave it out for a signed-out operation. |
| `resource` | The resource identifier of your service, when it takes only tokens that were issued for it |
| `allowReplay` | `true` accepts a Session header that was verified before. The default is `false`: a header is good for one verification. |

For another framework, use the class that both helpers are built on. `PoppyGuard` takes
the public origin once and then the raw request target of each request:

```php
$guard = $lumo->poppy->guard('https://shop.example.com');   // throws LumoAuthConfigError when the origin is missing

$who = $guard->verify($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], getallheaders(), 'orders:read');
```

For PSR-7 requests, `$guard->verifyPsrRequest($request, 'orders:read')` reads the method,
the request target and the headers. `$who->response->toPsrResponse($responseFactory,
$streamFactory)` builds the response to relay. The static method
`Poppy::buildVerifyBody()` builds the request body without sending it.

**The result.** `verifyRequest()` returns a `PoppyVerification`:

| Property | Meaning |
|---|---|
| `active` | `true` for a verified request, `false` for a rejected one |
| `clientId`, `clientName` | The personal agent. LumoAuth checked the `clientId`. The name is the agent's own claim. |
| `userId` | The agent's stable name for its user. It is not an account. |
| `agentId` | Set when the personal agent runs several agents for one user |
| `session` | A `PoppySession` with `id`, `sid`, `isNew` and `startedAt` |
| `signedIn`, `account` | Whether the request carried a valid access token. `account` is then a `PoppyAccount` with `sub`, `scope`, `scopes`, `aud`, `exp` and `tokenType`. |
| `version`, `extensions` | The `Poppy-Version` of the request, and the extensions that it declares |
| `error`, `errorDescription`, `scope` | Set for a rejected request, for example `invalid_session` |
| `response` | Set for a rejected request: a `PoppyResponse` with `status`, `headers` and `body` |

Use `account->sub` to find account data. Never use `userId` for that, because the
personal agent chose that value.

**Rejections and errors.** A rejection is a result, not an exception. Relay `response`
unchanged. A rejection with a body is JSON. A rejection without a body, such as a 401
with `WWW-Authenticate`, has no `Content-Type`.

An SDK error is never relayed. `verifyRequest()` throws when LumoAuth cannot be reached,
and when LumoAuth rejects your own application with 401, 403, 404 or 429. It also throws
`LumoAuthError` for a 200 answer that is neither a verified result nor a complete
rejection. Such an answer is never returned as verified. In each case, answer the
personal agent with `PoppyGuard::UNAVAILABLE_STATUS` (503) and
`PoppyGuard::UNAVAILABLE_BODY`, as the framework helpers do, and keep the error message
out of the response.

**Look up or end a Session.** Sometimes you must know the state of a Session when the
personal agent sent no request. The main case is a browser that joined the Session.

```php
$status = $lumo->poppy->getSessionStatus($who->clientId, $who->session->sid);
// $status->status is 'active', 'ended' or 'unknown'
if (!$status->isActive()) {
    // drop the browser's cookie
} elseif (!$status->signedIn) {
    // keep the Session, and treat the browser as signed out
}

$ended = $lumo->poppy->endSession($who->clientId, $who->session->sid);   // false: it had ended before
```

`getSessionStatus()` returns a `PoppySessionStatus` with `status`, `userId`, `agentId`,
`account`, `signedIn` and `lastSeenAt`. An unknown Session has the status `unknown`.
`endSession()` throws `LumoAuthNotFoundError` for an unknown Session. Both methods throw
`LumoAuthValidationError` for an empty argument, before they send anything.

The LumoAuth guide explains the checks, the replay rule and the browser join:
[Session verification](https://docs.lumoauth.dev/agents/personal-agent-protocol-verify).

### AAuth: signed agent requests

AAuth gives an agent a key pair. The agent signs each request with its private key
(RFC 9421 HTTP message signatures, Ed25519), so a resource server can check that the
request came from the holder of the key. AAuth needs `ext-sodium`.

```php
use LumoAuth\AAuth\AAuthClient;
use LumoAuth\AAuth\Signer;

[$pem, $jwks] = Signer::generateKeypair();   // store $pem; publish $jwks at your agent's JWKS URL

$aauth = new AAuthClient($pem, $lumo->http(), orgId: 'acme-corp');

$grant = $aauth->requestAuthorization($resourceToken, 'read write', agentToken: $agentJwt);
if ($grant['authorization_required'] ?? false) {
    // send the user to $grant['auth_url'] for consent, then:
    $grant = $aauth->exchangeCode($code, $redirectUri, $agentJwt);
}

$response = $aauth->signedRequest('GET', 'https://rs.example/docs', $grant['access_token']);
```

- `requestAuthorization()` asks for an access token for a resource. When the user must
  consent first, LumoAuth answers with a request token and the consent address instead
  of a token. The method then returns that answer with `authorization_required` true and
  `auth_url` (the consent address). A 401 means that LumoAuth refused the agent token or
  the signature: it throws `LumoAuthAuthenticationError`.
- `exchangeCode()` redeems the consent code. The redirect URI must match exactly.
- `refresh($refreshToken, $resourceToken, $agentJwt)` needs a fresh resource token every time.
- `signedRequest()` sends the bearer token and a signature that covers it. It returns
  the PSR-7 response without mapping errors.
- `discoverIssuer()` and `discoverResource($url)` fetch the discovery documents for AAuth.
- The addresses come from `$lumo->http()`. When `$lumo` has a custom domain, the token
  endpoint is on that domain, the signature covers that URL, and `orgId:` is not needed.
- `issuer()` returns the AAuth issuer: the `iss` of AAuth tokens, and the audience of an
  agent token. It has the platform form, `https://app.lumoauth.dev/orgs/acme-corp/api/v1`,
  also with a custom domain. There the method reads it from the `issuer` member of the
  document that `discoverIssuer()` fetches, and it keeps the value for later calls. To set
  the issuer yourself, pass it as the fourth constructor argument, `issuer:`.

The signatures match the shared test vector in
[`sdk-contract/vectors/aauth-rfc9421.json`](../sdk-contract/vectors/aauth-rfc9421.json).
`Signer` exposes the lower-level pieces: `sign()`, `publicJwk()`, `contentDigest()` and
`signatureBase()`.

### Calls that the SDK does not wrap

`$lumo->http()` returns the client's transport. It adds the credential and maps errors
in the same way as the namespaces do:

```php
$http = $lumo->http();
$data = $http->request('GET', $http->orgPath('/some/endpoint'));
```

`orgPath()` returns `/orgs/acme-corp/api/v1/some/endpoint` on the platform host and
`/api/v1/some/endpoint` on a custom domain. When you write a path yourself for a client
with a custom domain, write it without the `/orgs/...` segment. A path that starts with
the segment of the client's own organization still works: the SDK removes the segment
when the client has that `orgId`. `$http->url($route)` returns the full URL of a route
from `LumoAuth\Routes`.

The address is a path that starts with `/`, or a full URL. The credential of the client
goes only to the origin of its base URL or custom domain. For a request to another
server, pass `auth: false` and set the `Authorization` header of that server yourself.
[Configuration](#configuration) describes the rule.

For the full REST API, install the generated client and create its API classes with
`apiClient()`. The object has the base URL and the credential of the client, and it
follows no redirect. The generated client calls the platform address, and its paths carry
`/orgs/{orgId}`. A client with a custom domain therefore throws `LumoAuthConfigError` from
`apiClient()` and `api()`. Create a second client without `customDomain` for the generated
client: the platform address of an organization keeps working next to its custom domain.

```bash
composer require lumoauth/api-client
```

```php
$users = $lumo->apiClient(\LumoAuth\ApiClient\Api\AdminUsersApi::class);
```

The object keeps the credential of the moment when you create it. In a worker that serves
several users, create a new object for each request. The second argument takes more Guzzle
options, such as `['timeout' => 10]`.

`api()` returns only the configuration object of the generated client, for an API class
that you create yourself: `new AdminUsersApi(null, $lumo->api())`. Earlier versions of
`lumoauth/api-client` follow redirects when you create the class in this way. Update the
package, or use `apiClient()`, which follows none with every version.

## Errors

Every exception that the SDK throws extends `LumoAuth\Error\LumoAuthError`, which extends
`RuntimeException`. Each one has `errorCode`. API errors also have `statusCode` and
`body`, which is the decoded response.

```text
LumoAuthError                         LUMOAUTH_ERROR
├── LumoAuthApiError                  API_ERROR      any other error status
│   ├── LumoAuthAuthenticationError   AUTHENTICATION_ERROR  401: the credential is missing, wrong or expired
│   ├── LumoAuthPermissionDeniedError PERMISSION_DENIED     403: not allowed; $requiredScopes
│   ├── LumoAuthNotFoundError         NOT_FOUND      404
│   └── LumoAuthRateLimitError        RATE_LIMITED   429; $retryAfter in seconds
│       ├── LumoAuthBudgetExceededError BUDGET_EXCEEDED  the body code budget_exceeded (LumoAuth sends it with 429)
│       ├── LumoAuthLimitExceededError  LIMIT_EXCEEDED   the body code limit_exceeded; $limit, limitId()
│       └── LumoAuthTooManyPendingApprovalsError TOO_MANY_PENDING_APPROVALS  the body code too_many_pending_approvals; $scope, $maxPending, $pending
├── LumoAuthValidationError           VALIDATION_ERROR  bad input, caught before the request; $issues
├── LumoAuthConfigError               CONFIG_ERROR   missing orgId, missing ext-sodium, …
├── LumoAuthNetworkError              NETWORK_ERROR  no response (DNS, TLS, timeout)
├── LumoAuthApprovalDeniedError       APPROVAL_DENIED   the person denied an approval, a sign-in or an enrollment
├── LumoAuthApprovalTimeoutError      APPROVAL_TIMEOUT  the request expired or was not approved in time
├── LumoAuthApprovalNotDeliveredError APPROVAL_NOT_DELIVERED  no push prompt was sent; $reason, $taskId
└── LumoAuthTokenError                TOKEN_…, DPOP_…, JIT_TOKEN_…, RESPONSE_INVALID  a token checked locally was refused; challenge()
```

The class of an OAuth refusal follows its error code, whatever the status:
`invalid_client` is `LumoAuthAuthenticationError` (LumoAuth answers 401, older servers
400), and `unauthorized_client` and `access_denied` are `LumoAuthPermissionDeniedError`
(400 at the token endpoint, 403 elsewhere). `$statusCode` stays the status that LumoAuth
sent.

The SDK never retries a request by itself: a 429 throws at once. `$retryAfter` comes from
the `Retry-After` header, as a number of seconds or as an HTTP date (then the seconds until
that date). It is `null` when the answer has no such header.

An answer whose body code is `budget_exceeded` throws `LumoAuthBudgetExceededError`: a
limit of the agent's budget is reached. LumoAuth sends it with 429, and the SDK maps the
code whatever the status. `$retryAfter` is the number of seconds until the spent window
starts again. The class extends `LumoAuthRateLimitError`, so a `catch` for the
rate-limit error catches it too.

Two more body codes have their own class on every endpoint, and both classes extend
`LumoAuthRateLimitError`. `limit_exceeded` throws `LumoAuthLimitExceededError`: a limit
rule of the organization refuses the action. `$limit` is the rule as LumoAuth sent it,
and `limitId()` is its ID. `too_many_pending_approvals` throws
`LumoAuthTooManyPendingApprovalsError` with `$scope`, `$maxPending` and `$pending`. For
both classes `$retryAfter` is the `retry_after` of the body, or else the `Retry-After`
header. The message is the text that LumoAuth sent. See
[Human approvals](#human-approvals).

`pollDeviceToken()` and `pollBackchannelToken()` throw `LumoAuthApprovalDeniedError` for
`access_denied` and `LumoAuthApprovalTimeoutError` for `expired_token` and their deadline.
`approvals->require()` throws `LumoAuthApprovalDeniedError` for a denial and
`LumoAuthApprovalTimeoutError` for an expired request and for a wait that ended.
`approvals` throws `LumoAuthApprovalNotDeliveredError` when LumoAuth sent no push prompt.
See [Human approvals](#human-approvals). `LumoAuthAgent::enroll()` and
`requireUserAuthorization()` throw the same two classes for a denial and for a request
that expired.

When the response body has a `code` or `error` field, `errorCode` takes that value
instead of the default. A 403 for a missing scope, for example, has `errorCode`
`forbidden`. Catch the class, not the code:

```php
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Error\LumoAuthPermissionDeniedError;
use LumoAuth\Error\LumoAuthRateLimitError;

try {
    $slugs = $lumo->permissions->listSlugs();
} catch (LumoAuthPermissionDeniedError $e) {
    if ($e->requiredScopes !== []) {
        // ask the user to sign in again with these scopes, e.g. ['authz:read']
    }
} catch (LumoAuthRateLimitError $e) {
    sleep((int) ceil($e->retryAfter ?? 1));
} catch (LumoAuthError $e) {
    error_log($e->errorCode . ': ' . $e->getMessage());
}
```

`requiredScopes` is empty for a 403 that is not about scopes.

## API reference

Each namespace is a read-only property of `LumoAuth`. "Org" means that the client needs
`orgId`.

**`$lumo->permissions`**

| Method | What it does | Needs |
|---|---|---|
| `check($permission, $context = null, $userId = null, $agentId = null)` | `true` when the caller, or the named user or agent, holds the permission | any credential; `authz:check` for another subject |
| `checkDetailed(…)` | The full decision array | any credential |
| `checkBulk(array $permissions, …)` | One decision per permission | any credential |
| `checkAny(array $permissions, …)`, `checkAll(…)` | `true` when the caller holds any / all of them | any credential |
| `checkAnyDetailed(…)`, `checkAllDetailed(…)` | The full decision arrays | any credential |
| `list()` | Every permission that the caller holds | user token with `authz:read` |
| `listSlugs()` | The permission slugs from `list()` | user token with `authz:read` |

**`$lumo->zanzibar`**

| Method | What it does | Needs |
|---|---|---|
| `check($object, $relation, $subject)` | `true` when the subject has the relation | any credential; `authz:check` when the subject is not the caller |
| `checkDetailed(…)` | The full decision array | as `check()` |
| `isViewer`, `isEditor`, `isOwner`, `isMember`, `isAdmin` | `check()` with that relation | as `check()` |
| `expand($object, $relation)` | The tree of subjects with the relation | `authz:check` scope |

**`$lumo->abac`** (org)

| Method | What it does | Needs |
|---|---|---|
| `check($resourceType, $action, $resourceId = null, $context = null)` | The full decision; `$context` is sent as the `environment` | `abac:read` |
| `isAllowed(…)` | The decision as a `bool` | `abac:read` |
| `checkBulk(array $requests, ?array $environment = null)` | Up to 100 decisions in one request, with one shared environment | `abac:read` |
| `myAttributes()` | The caller's attributes | `abac:read` |
| `resourceAttributes($type, $id)` | A resource's attributes | `abac:read` |
| `attributeDefinitions($type = null)` | The attribute definitions | `abac:read` |
| `setUserAttribute($userId, $slug, $value)` | Sets a user attribute | `abac:write` and `abac.manage` |
| `setResourceAttribute($type, $id, $slug, $value)` | Sets a resource attribute | `abac:write` and `abac.manage` |

**`$lumo->agents`** (org)

| Method | What it does | Needs |
|---|---|---|
| `ask($action, $context = null, $traceparent = null)` | The decision for an action; `$traceparent` is sent as the `traceparent` header | agent credential or user token |
| `isAllowed($action, $context = null, $traceparent = null)` | The decision as a `bool` | agent credential or user token |
| `listConnections()` | The token vault connections that the agent may use | the agent's own token |
| `getConnectionToken($connectionId, $userId = null)` | A live token of the outside service | the agent's own token |
| `me()` | Identity, capabilities and workspace | agent credential or user token (`authz:read` for capabilities) |
| `info()`, `capabilities()`, `budget()` | Userinfo, capability names, budget policy | agent credential |
| `register($name, $clientId, $description, $capabilities, $jwksUri)` | Registers an agent | user token with `admin:agents:write` |
| `attest($agentId, $attestationToken, $scopes = null, $dpop = null)` | Workload attestation: exchanges the workload's OIDC token for an access token of the agent | none (the OIDC token is the proof) |
| `authorizeMcpTool($serverId, $tool)` | The agent's decision for one MCP tool, as `AgentMcpToolDecision` | agent credential |
| `reportUsage($tokens = 0, $costUsd = 0.0)` | One usage report | agent credential |
| `reportToolCalls(array $receipts)` | Sends tool-call receipts (`ToolCallReceipt` objects or arrays) in requests of 50; returns the number that LumoAuth recorded | agent credential |
| `startEnrollment($key, $capabilities, $name = null, $hostLabel = null, $host = 'other', $delegation = false)` | Starts an enrollment by code; returns an `EnrollmentStart` | none |
| `pollEnrollment($enrollment)` | One poll of an enrollment; returns an `EnrollmentPoll` | none |

**`$lumo->approvals`** (org, agent credential)

| Method | What it does |
|---|---|
| `require($taskId, $reason, $onBehalfOf = null, $impact = 'medium', …, $authorizationDetails = null, $expiresIn = null, $onCreated = null, $call = null, $redeem = true)` | Sends an approval request, waits, and redeems one use. Returns an `ApprovalResult` with its `redemption` only when the request was approved and the use was counted. Throws `LumoAuthApprovalDeniedError`, `LumoAuthApprovalTimeoutError` or `LumoAuthApprovalNotDeliveredError` for every other outcome, and the error of `redeem()` for a refused use. `$call` binds the approval to one call. |
| `requestAndWait(…, $call = null)` | The same arguments without `$redeem`. Returns the `ApprovalResult` of any final answer and never redeems; read `isApproved()` and call `redeem()` before you act. |
| `create($taskId, $reason, $onBehalfOf = null, $impact = 'medium', $meta = null, $authorizationDetails = null, $expiresIn = null)` | Sends an approval request; `approval_token` is `null` when `status` is `email_fallback_sent` |
| `status($token)` | The current status |
| `wait($token, $pollIntervalS = 1.5, $timeoutS = 125.0)` | Polls until the status is not `pending` |
| `redeem($token, $callSha256 = null, $amount = null, $currency = null, $call = null)` | Uses one approved request for one call. Returns an `ApprovalRedemption`, and throws when the approval is not redeemed. |

**`$lumo->jit`** (org)

| Method | What it does | Needs |
|---|---|---|
| `createTask($name, $taskType, $onBehalfOf, $parentTaskId = null)` | Starts a task; `$parentTaskId` records it below the task of another agent | agent credential |
| `request($taskId, $authorizationDetails, $justification, $ttl = 300)` | Requests permissions | agent credential |
| `status($requestId)`, `token($requestId)` | The request status; the JIT token | agent credential |
| `redeem($token = null, $grantId = null, $callSha256 = null, $amount = null, $currency = null, $call = null)` | Counts one use of a grant before the action. Returns a `JitRedemption`, and throws when the use is not counted | the JIT token, or an agent credential with `$grantId` |
| `completeTask($taskId)` | Ends the task and revokes its tokens | agent credential |
| `evaluateTask($taskId)` | Runs the risk evaluation of a task now, and does not close it | user token with `jit:approve` |
| `pending()` | Requests that still need a reviewer's decision | user token with `jit:approve` |

**`$lumo->auth`**

| Method | What it does |
|---|---|
| `authorizationUrl(…, $authorizationDetails = null)` | Builds the URL for the authorization code flow; `$authorizationDetails` (RFC 9396) is sent as JSON |
| `exchangeCode(…)`, `refreshToken(…)`, `clientCredentials($clientId, $clientSecret = null, $scopes = null, $resource = null, $clientAuth = null, $dpop = null)` | Token grants. `$resource` (RFC 8707) becomes the token's `aud`; `$clientAuth` replaces the secret; `$dpop` binds the tokens |
| `tokenExchange(…)` | RFC 8693 token exchange; `clientId` with `clientSecret` or `clientAssertion`, or `clientAuth`, authenticates an application; `dpop` binds the token |
| `requestWorkloadGrant($subjectToken, $audience, $scopes = null, $subjectTokenType = Auth::ACCESS_TOKEN_TYPE, $dpop = null)` | Asks LumoAuth for a Workload Authorization Grant that names the agent at another authorization server; `$subjectToken` is the agent's access token. Returns `WorkloadGrant` |
| `redeemWorkloadGrant($assertion, $resource, $scopes = null, $dpop = null, $tokenEndpoint = null)` | Presents a grant at the organization's token endpoint, or at `$tokenEndpoint`, and returns the token response; sends no client credential |
| `requestTransactionToken($subjectToken, $purpose = null, $scopes = null, $subjectTokenType = Auth::ACCESS_TOKEN_TYPE, $clientAuth = null, $dpop = null)` | Exchanges the token of an incoming request for a transaction token; returns a `TransactionToken` |
| `requestIdentityAssertion($idToken, $audience, $scopes = null, $resource = null, $clientAuth = null)` | Exchanges a user's ID token for an identity assertion (ID-JAG) for another authorization server; returns an `IdentityAssertion` |
| `redeemIdentityAssertion($assertion, $scopes = null, $clientAuth = null, $dpop = null)` | Presents an identity assertion at the organization's token endpoint and returns the token response |
| `deviceAuthorization($scopes, $resource, $clientAuth, $clientId, $authorizationDetails)`, `pollDeviceToken($device, …)` | The device authorization grant (RFC 8628) |
| `pushAuthorizationRequest($params, $clientAuth, $dpop, $authorizationDetails)`, `authorizationUrlForPushedRequest($clientId, $pushed)` | Pushed authorization requests (RFC 9126) and their sign-in address |
| `backchannelAuthorize($scopes, $loginHint, $idTokenHint, $loginHintToken, $bindingMessage, $requestedExpiry, $acrValues, $clientAuth)`, `pollBackchannelToken($request, …)` | CIBA for an application, poll mode |
| `introspect($token, $tokenTypeHint, $clientAuth)` | RFC 7662 introspection; `['active' => false]` is an answer |
| `registerClient($metadata, $initialAccessToken)`, `getClientConfiguration($clientId, $registrationAccessToken)` | Dynamic client registration (RFC 7591, RFC 7592 read) |
| `createRequestObject($params, $key, $clientId, $lifetime = 300, $now = null, $authorizationDetails = null)` | A signed request object (JAR, RFC 9101); `authorization_details` as a JSON array claim |
| `verifyAuthorizationResponse($responseJwt, $clientId, $expectedState)` | Checks a JARM response and returns its parameters |
| `clientAttestationHeaders($attestation, $instanceKey, $challenge, $clientId)` | The two headers of attestation-based client authentication |
| `revoke($token, $hint, $clientId, $clientSecret)` | Revokes a token |
| `userinfo($accessToken = null)` | The OpenID Connect userinfo |

**`$lumo->delegation`**: `consentUrl()`, `exchangeCode()`, `refreshUserToken()`,
`exchange()`, `revoke()`, and the static `parseActorChain()` and `subject()`.
`Delegation::MAX_DELEGATION_DEPTH` is 5: a chain holds at most five actors. A deeper
exchange throws `LumoAuthApiError` with status 400, `errorCode` `invalid_request` and a
message that starts with "Delegation chain too deep".

**`$lumo->mcp`**

| Method | What it does | Needs |
|---|---|---|
| `getToken($serverId, $subjectToken = null)` | A token for one MCP server. `$serverId` is the server's https URL | any token |
| `exchange($serverId, $subjectToken = null, $dpop = null)` | The whole token response; with `$dpop` a DPoP-bound token | any token |
| `authorizeTool($serverId, $subjectType, $subjectId, $tool)` | The decision for one tool, as `McpToolDecision`. `$serverId` is the `mcp_…` ID | the MCP server's own token with `mcp:authorize` |

**`$lumo->poppy`** (org, application credentials with `poppy:verify`)

| Method | What it does |
|---|---|
| `verifyRequest($method, $url, $headers, $requiredScope = null, $resource = null, $allowReplay = false)` | Verifies a request from a personal agent. Returns `PoppyVerification`; a rejection has `active` set to `false` and the `response` to relay. |
| `verifyPsrRequest($request, $publicOrigin, $requiredScope = null, $resource = null, $allowReplay = false)` | `verifyRequest()` for a PSR-7 request |
| `guard($publicOrigin)` | A `PoppyGuard` for one public origin, with `verify($method, $target, $headers, …)` and `verifyPsrRequest($request, …)` |
| `getSessionStatus($personalAgent, $sid)` | The state of a Session, as `PoppySessionStatus` |
| `endSession($personalAgent, $sid)` | Ends a Session. Returns `true`, or `false` when it had ended before. |
| `Poppy::buildVerifyBody($publicOrigin, $method, $target, $headers, $requiredScope = null, $resource = null, $allowReplay = false)` | Static, no I/O: the JSON body of the verification call |

`PoppyResponse` relays a rejection: `send()`, `toPsrResponse($responseFactory,
$streamFactory)`, `relayHeaders()`, `content()` and `contentType()`.

**`LumoAuth`**: `http()`, `apiClient($class, $guzzle = [])`, `api()`, `issuer()`, the read-only properties `baseUrl`, `orgId`
and `customDomain`, and the constants `DEFAULT_BASE_URL` and `VERSION`.

**`LumoAuthAgent`**: the static `enroll(capabilities: …, name:, hostLabel:, host:,
delegation:, onCode:, profile:, home:, replace:, …)`, then `authenticate($scopes)`,
`accessToken()`, `tokenType()`, `tokenScopes()`, `ask()`, `isAllowed()`, `info()`,
`capabilities()`, `hasCapability()`, `budget()`, `isBudgetExhausted()`, `reportUsage()`,
`trackUsage($usage, $costUsd = 0.0)`, `flushUsage()`, `close()`,
`reportToolCalls($receipts)`, `authorizeMcpTool()`, `getMcpToken()`,
`requestWorkloadGrant($audience, $scopes = null)`,
`redeemWorkloadGrant($assertion, $resource, $scopes = null, $tokenEndpoint = null)`,
`requestTransactionToken($subjectToken, $purpose = null, $scopes = null)`,
`startUserAuthorization($authorizationDetails, $loginHint, $idTokenHint, $bindingMessage, $requestedExpiry, $requestedTtl)`,
`pollUserAuthorization($request)`, `requireUserAuthorization(…, $onPending)`,
`listConnections()`, `getConnectionToken()`, `clientAssertion()`, `dpopHeaders()`, and the
properties `lumo`, `agents`, `jit`, `approvals`, `delegation`, `dpop`, `enrollment`.

**Agent helpers**: `LumoAuth\Resource\ToolCallReceipt` (`argumentsSha256($arguments)`,
`canonicalJson($arguments)`, `fromArray()`, `toArray()`), `LumoAuth\UsageTracker`
(`tokensFrom($answer)`), `LumoAuth\Enrollment\EnrollmentStore` (`paths()`, `read()`,
`find()`, `fingerprint()`), `LumoAuth\TraceContext` (`newTraceparent()`,
`isValidTraceparent()`, `traceIdOf()`) and `LumoAuth\Env` (`get($name)`).

**Verifiers** (namespace `LumoAuth\Verify`): `AccessTokenVerifier` (`forClient($lumo,
$resource, $requireDpop, $replayCache, $clockSkew, $keyStore, $proofMaxAge)`, `verify($token, $dpop)` →
`AccessTokenClaims`), `JitTokenVerifier` (`forClient($lumo)`, `verify($token, $caller)` →
`JitTokenClaims` with `covers()`), `TransactionTokenVerifier` (`forClient($lumo)`,
`verify($token)` → `TransactionTokenClaims`), `DpopRequest`, `ReplayCache` /
`InMemoryReplayCache` / `Psr6ReplayCache` / `Psr16ReplayCache`,
`KeySetStore` / `Psr16KeySetStore` / `Psr6KeySetStore`.

**Token helpers**: `LumoAuth\OAuth\TransactionToken` (`token`, `expiresIn`,
`issuedTokenType`), `LumoAuth\OAuth\IdentityAssertion` (`assertion`, `expiresIn`,
`scope`, `audience`), `LumoAuth\OAuth\UserAuthorization` (`pending`, `accessToken`,
`authorizationDetails`, `isApproved()`), and the constants
`Auth::TRANSACTION_TOKEN_TYPE`, `Auth::TRANSACTION_TOKEN_TYP`,
`Auth::IDENTITY_ASSERTION_TOKEN_TYPE` and `Auth::IDENTITY_ASSERTION_TYP`.

**RFC 9396**: `LumoAuth\OAuth\AuthorizationDetails` (`of($response)`, `entries($value)`,
`toJson($details)`, `assertValid($details)`).

**Workload Authorization Grant**: `LumoAuth\OAuth\WorkloadGrant` (`grant`, `expiresIn`,
`scope`, `audience`) and the constants `Auth::WORKLOAD_GRANT_TOKEN_TYPE`,
`Auth::WORKLOAD_GRANT_ASSERTION_TYPE`, `Auth::WORKLOAD_GRANT_PROFILE` and
`Auth::JWT_BEARER_GRANT`.

**Signers and keys**: `LumoAuth\OAuth\ClientAuth`, `LumoAuth\OAuth\ClientAssertionSigner`,
`LumoAuth\OAuth\ClientAttestation`, `LumoAuth\Dpop\DpopProofSigner`,
`LumoAuth\Jose\SigningKey`, `LumoAuth\Jose\Jwk` (thumbprints, signature checks),
`LumoAuth\Capabilities` (`covers()`, `anyCovers()`, `normalize()`) and
`LumoAuth\CallDigest` (`of($name, $arguments)`, `canonical($name, $arguments)`,
`canonicalJson($value)`, `isDigest($value)`).

## Troubleshooting

| Symptom | Cause | Fix |
|---|---|---|
| 401 on an ABAC, agent, approval or JIT call with an API key | API keys work only on the admin API, client registration and the authz check calls | Call with a user access token or an agent credential |
| 403 with `requiredScopes === ['authz:read']` on `permissions->list()` | The user token lacks `authz:read`, or the client uses an API key | Request `authz:read` at sign-in and call with the user's token |
| 403 with `requiredScopes` on an ABAC call | The user token lacks `abac:read` or `abac:write` | Request the scope at sign-in |
| `agents->me()` returns an empty `capabilities` list | A user token without `authz:read` | Request `authz:read`, or call with the agent's credential |
| 403 `INSUFFICIENT_PERMISSIONS` on a check with `userId:` or `agentId:` | The caller may not ask about other subjects | Give the API key the `authz:check` scope |
| `LumoAuthNotFoundError` with `SUBJECT_NOT_FOUND` | The ID is not a LumoAuth user or agent in the organization | Pass the LumoAuth user ID (the token's `sub`), not your app's user ID |
| `LumoAuthValidationError` from `abac->checkBulk()` about one environment | The entries carry different contexts | Pass one environment as the second argument |
| `invalid_grant` on token exchange | A token does not match its declared type, the subject is inactive, or the subject is a JIT or logout token | Declare the right `*_TOKEN_TYPE`, and exchange a current access or ID token |
| 400 `invalid_request` when an agent exchanges a refresh token | A refresh token cannot be the subject when an agent acts for a user | Exchange the user's access token or ID token |
| 403 `test_token_not_accepted` from approvals | The agent used a test token from the portal | Use the agent's real credential |
| `LumoAuthApprovalNotDeliveredError` with `reason` `email_fallback_sent` | The person has no enrolled device, so LumoAuth sent an email notice instead of a push prompt | Ask the person to enroll the LumoAuth app |
| `LumoAuthApprovalNotDeliveredError` with `reason` `no_enrolled_device` | No enrolled device, and the email notice failed | Ask the person to enroll the LumoAuth app |
| `LumoAuthValidationError` from `mcp->getToken()` | The server ID is not an https URL, for example `urn:mcp:…` | Pass the MCP server's URL, such as `https://mcp.example.com/mcp` |
| `LumoAuthPermissionDeniedError` (`insufficient_scope` or `forbidden`) from `mcp->authorizeTool()` | The token lacks `mcp:authorize`, or its client is not in the server's `tool_authorizer_client_ids` | Request `mcp:authorize` with the MCP server's own client, and add the client as a tool authorizer |
| `LumoAuthNotFoundError` (`unknown_server`) from `agents->authorizeMcpTool()` | The ID is not an active registered MCP server | Pass the `mcp_…` ID, not the Resource URI |
| `LumoAuthConfigError` about the client ID and the client secret from a `poppy` call | The client has no application credentials | Pass `clientId` and `clientSecret`, or set `LUMOAUTH_CLIENT_ID` and `LUMOAUTH_CLIENT_SECRET` |
| `LumoAuthPermissionDeniedError` (`insufficient_scope`) from a `poppy` call | The application lacks the `poppy:verify` scope | Add `poppy:verify` to the allowed scopes of the application under **Applications** |
| `LumoAuthAuthenticationError` (`invalid_client`) from a `poppy` call | The client ID or secret is wrong, or the application is not a confidential application of the organization | Use the credentials of a confidential application of this organization |
| Every request from a personal agent is rejected with `invalid_session`, and the description names the URL (`htu`) | The public origin is not the address that the personal agent calls | Set the public origin to that address, including a base path |
| `LumoAuthConfigError` from the first call of `new LumoAuthAgent()` | The agent has no credential and no stored enrollment for this organization and profile | Run `LumoAuthAgent::enroll()` once from the command line, or set one credential of the agent |
| `LumoAuthConfigError` that names a key file and `chmod 600` | Another user owns the key file of the enrollment, or other users can read it | Run the agent as the user that enrolled, and give the file mode `0600` |
| `LumoAuthConfigError` that says that the store of the enrollment is open to other users | Other users can read or change the directory or the JSON file of the enrollment | Run the `chmod` command of the message. Enroll again when another user may have used the files. |
| `LumoAuthConfigError` about a line break or a character outside ASCII in a credential | The value was read from a file that ends with a line break, or it was copied with other characters | Remove the character, for example with `trim()` |
| `LumoAuthValidationError` that says that a value is empty | Your code passed an empty API key, client secret, private key, token or subject | Pass the value, or leave the argument out |
| `LumoAuthTokenError` `TOKEN_UNSUPPORTED_BINDING` | The token is bound to a client certificate or to another key that the SDK cannot check | Issue DPoP-bound tokens or bearer tokens for this API |
| `LumoAuthConfigError` from `accessToken()`, `getMcpToken()` or a token exchange of an agent | The agent uses an API key, which is never sent in place of an access token | Give the agent a private key or a client secret, or enroll it |
| `LumoAuthValidationError` about the address of a request | The address is not a path with a leading `/` or a full URL, or it names another server while the request carries the credential | Pass a path, or pass `auth: false` for the other server |
| `LumoAuthRateLimitError` | Too many requests | Wait `retryAfter` seconds and retry |
| `LumoAuthConfigError: orgId is required` | The call runs inside an organization | Pass `orgId` or set `LUMOAUTH_ORG_ID`. With a custom domain, pass `customDomain` instead. |
| `LumoAuthNotFoundError` on every call to an organization's own domain | The client has the domain as `baseUrl`, so its paths carry `/orgs/...` | Pass the domain as `customDomain` or set `LUMOAUTH_CUSTOM_DOMAIN` |
| `LumoAuthConfigError` about the custom domain when the client is created | The value has a path, a query, a fragment or credentials, or it uses `http://` for another host than `localhost` | Pass the host name only, such as `auth.acme.com` |
| `LumoAuthConfigError: AAuth signing needs ext-sodium` | `ext-sodium` is missing | Install or enable `ext-sodium` |
| `LumoAuthConfigError: EC and RSA keys need ext-openssl` | `ext-openssl` is missing | Install or enable `ext-openssl` |
| `invalid_request` "This client requires Pushed Authorization Requests" on the callback | The application has **Require PAR** or a FAPI profile | Push the request with `pushAuthorizationRequest()` and redirect to `authorizationUrlForPushedRequest()` |
| `LumoAuthAuthenticationError` (`invalid_client`) from a token, PAR, device, CIBA or introspection call | The client authentication is wrong, or it is a method that the application may not use (a public client's `client_id` alone for a confidential application) | Pass the `ClientAuth` that the application is registered for |
| `LumoAuthTokenError` `TOKEN_WRONG_AUDIENCE` from `AccessTokenVerifier` | The token was issued for another API, or its `resource` was written differently (a trailing `/` is another resource) | Ask the token with your API's identifier as `resource`, written the same way |
| `LumoAuthTokenError` `TOKEN_MALFORMED` for every token in the framework guard | The application issues opaque access tokens | Set the access token format of the clients' application to JWT, or introspect the tokens |
| `LumoAuthTokenError` `JIT_TOKEN_NOT_FOR_CALLER` | The JIT token belongs to another user or agent, or an agent's own approval came with a call for a user | Send the JIT token with the access token that it was issued for |
| `LumoAuthApprovalTimeoutError` right after `pollDeviceToken()` or `pollBackchannelToken()` | `timeout:` or `expires_in` is shorter than the interval | Pass the answer of `deviceAuthorization()` / `backchannelAuthorize()`, which carries both |

## Versioning and compatibility

The packages follow semantic versioning. Composer installs the latest version of each
package. Packagist lists every version of
[`lumoauth/lumoauth`](https://packagist.org/packages/lumoauth/lumoauth),
[`lumoauth/symfony-bundle`](https://packagist.org/packages/lumoauth/symfony-bundle) and
[`lumoauth/laravel`](https://packagist.org/packages/lumoauth/laravel), and the
[`release-notes`](release-notes) folder describes each release.

The three packages are released together under one version number. Each framework
package requires the core package of the same major version. This SDK needs version
1.0.0 or later of the LumoAuth API, as recorded in `sdk-contract/features.json`.

## Development

This repository is a Composer monorepo. The root `composer.json` installs the core
package through a `path` repository. It also installs Symfony and Laravel as dev
dependencies, so the tests of the framework packages run here against the real
frameworks. Applications install the packages from their own Packagist mirrors.

```bash
composer install
vendor/bin/phpunit                                           # the contract tests skip when ../sdk-contract is missing
composer validate --strict --no-check-all --no-check-lock    # the root manifest
composer validate-packages                                   # composer validate for every package
python3 ../sdk-contract/scripts/gen-php-routes.py            # regenerate packages/lumoauth/src/Routes.php
```

`composer.lock` is not committed, so each PHP version resolves its own tools. PHP 8.1
gets PHPUnit 10 and Symfony 6.4. Later PHP versions get PHPUnit 11 and the newest Symfony
and Laravel that run on them: Symfony 7 on PHP 8.3, Symfony 8 from PHP 8.4, and Laravel 13.

Laravel needs PHP 8.2 or later. On PHP 8.1, remove the dependency before you install,
and do not commit that change:

```bash
composer remove --dev --no-update laravel/framework
composer install
```

The Laravel tests then skip and give this reason. The Symfony tests run on every PHP
version.

`Routes.php` is generated from `sdk-contract/routes.json`; do not edit it by hand. CI
runs the same steps on PHP 8.1, 8.3 and 8.4 with `ext-sodium`. CI also checks that
`Routes.php` matches the contract.

Publishing follows `playbooks/sdk-publish-packagist.md`. Each package directory is split
with `git subtree split` to `LumoAuth/lumoauth-php`, `LumoAuth/symfony-bundle` and
`LumoAuth/laravel`, and it is tagged there.

## Licence

MIT, as declared in each package's `composer.json`.
