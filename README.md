# LumoAuth PHP SDK

The LumoAuth PHP SDK lets a PHP application ask [LumoAuth](https://lumoauth.dev) who may
do what. It checks role-based permissions, relationships (Zanzibar) and attribute-based
policies (ABAC). It also signs users in with OAuth 2.1, and it gives AI agents an
identity with capabilities, human approvals, just-in-time (JIT) permissions and signed
requests (AAuth).

This repository holds three Composer packages:

| Package | Composer name | What it gives you |
|---|---|---|
| [`packages/lumoauth`](packages/lumoauth) | `lumoauth/lumoauth` | The core SDK: the `LumoAuth` client, request signing for AAuth, and the error classes. Works in any PHP 8.1+ application. |
| [`packages/symfony-bundle`](packages/symfony-bundle) | `lumoauth/symfony-bundle` | Symfony configuration, an autowired `LumoAuth` service, and a token handler for the security component. |
| [`packages/laravel`](packages/laravel) | `lumoauth/laravel` | A Laravel service provider, the `LumoAuth` facade and the `lumoauth.permission` route middleware. |

All of the LumoAuth SDKs are built against one shared contract
([`sdk-contract`](../sdk-contract)). They use the same namespaces, the same error
classes and the same environment variables. Their AAuth signatures are also identical
byte for byte.

## Contents

- [Requirements](#requirements)
- [Install](#install)
- [Quick start](#quick-start)
- [Core concepts](#core-concepts)
- [Configuration](#configuration)
- [Guides](#guides)
  - [Check permissions](#check-permissions)
  - [Check relationships (Zanzibar)](#check-relationships-zanzibar)
  - [Check attribute-based policies (ABAC)](#check-attribute-based-policies-abac)
  - [Sign users in](#sign-users-in)
  - [Symfony and Laravel](#symfony-and-laravel)
  - [Agents](#agents)
  - [Human approvals](#human-approvals)
  - [Just-in-time permissions](#just-in-time-permissions)
  - [Delegation and token exchange](#delegation-and-token-exchange)
  - [Tokens for MCP servers](#tokens-for-mcp-servers)
  - [Per-tool checks for MCP servers](#per-tool-checks-for-mcp-servers)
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
| `lumoauth/lumoauth` | PHP 8.1 or later, `ext-json`, and a PSR-18 HTTP client with PSR-17 factories (for example Guzzle). AAuth signing also needs `ext-sodium`. |
| `lumoauth/symfony-bundle` | Symfony 6.4 or 7 |
| `lumoauth/laravel` | Laravel 10, 11 or 12 |

The SDK finds an installed PSR-18 client on its own through `php-http/discovery`.
Guzzle, Symfony HttpClient and other common clients work.

## Install

```bash
composer require lumoauth/lumoauth guzzlehttp/guzzle   # plain PHP
composer require lumoauth/symfony-bundle                # Symfony 6.4 / 7
composer require lumoauth/laravel                       # Laravel 10 / 11 / 12
```

Skip `guzzlehttp/guzzle` when your application already has a PSR-18 client.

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

An AI agent signs in with its own client credentials and then uses its token:

```php
$tokens = (new LumoAuth(orgId: 'acme-corp'))->auth->clientCredentials(
    getenv('AGENT_CLIENT_ID'),
    getenv('AGENT_CLIENT_SECRET'),
);

$agent = new LumoAuth(orgId: 'acme-corp', tokenProvider: fn () => $tokens['access_token']);

$decision = $agent->agents->ask('email:send', ['to' => 'cfo@acme.com']);
if ($decision['allowed'] ?? false) {
    // send the email
}
```

## Core concepts

**Organization.** Each LumoAuth customer is an organization with a short slug, such as
`acme-corp`. Most calls are made inside one organization, so the client needs the slug
as `orgId`. Permission checks and Zanzibar checks are the exception: the server takes the
organization from the credential.

**Base URL.** The hosted service runs in two regions. Use `https://app.lumoauth.dev` for
the US region, which is the default. Use `https://eu.app.lumoauth.dev` for the EU region.

**Credentials.** The client sends one credential with each request. The credential that
you use determines which calls you can make:

| Credential | How you pass it | What it can call |
|---|---|---|
| Organization API key (`lmk_…`) | `apiKey:` or `LUMOAUTH_API_KEY`. The SDK sends it in the `X-API-Key` header. | The permission checks, the Zanzibar checks and the generated admin API. A check without a subject is about the user who created the key. API keys are not accepted on the ABAC, agent, approval or JIT calls. |
| User access token | `tokenProvider:`. The SDK sends it as `Authorization: Bearer`. | Calls made for the signed-in user. Some calls need a scope; see the next table. |
| Agent credential | `tokenProvider:` returning either the agent's access token from the client credentials grant, or an agent API key (`agk_…`). It is sent as `Authorization: Bearer`. | The agent calls (`agents`, `approvals`, `jit`), permission checks and Zanzibar checks. The agent's capabilities determine what it may do. |

When the client has both, a token from `tokenProvider` wins over the API key.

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
needs the `authz:check` scope or the `authz.check` permission. Agent credentials do not
use scopes; the agent's capabilities apply instead.

When a token lacks a scope, the server answers 403 and names the missing scopes. The SDK
throws `LumoAuthPermissionDeniedError` and puts the names in `$requiredScopes`. See
[Errors](#errors).

## Configuration

Every constructor argument is optional. A missing value is read from the environment.

| Argument | Environment variable | Default | Meaning |
|---|---|---|---|
| `apiKey` | `LUMOAUTH_API_KEY` | none | Organization API key, sent as `X-API-Key` |
| `baseUrl` | `LUMOAUTH_URL` | `https://app.lumoauth.dev` | LumoAuth URL for your region |
| `orgId` | `LUMOAUTH_ORG_ID` | none | Organization slug. Calls inside an organization throw `LumoAuthConfigError` without it. |
| `tokenProvider` | none | none | A callable with no arguments that returns a bearer token or `null`. It runs before every request. |
| `httpClient` | none | discovered | A PSR-18 client |
| `requestFactory`, `streamFactory` | none | discovered | PSR-17 factories |

```php
$lumo = new LumoAuth();                                     // everything from the environment
$lumo = new LumoAuth(apiKey: 'lmk_…', orgId: 'acme-corp');  // explicit
$lumo = new LumoAuth(tokenProvider: fn () => $session->get('access_token'));
```

The SDK does not read `AGENT_CLIENT_ID` or `AGENT_CLIENT_SECRET` by itself. The agent
examples in this guide read them with `getenv()`, which keeps the variable names the
same as in the other SDKs.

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
- The caller needs the `authz:check` scope or the `authz.check` permission. An organization
  API key can hold the `authz:check` scope. Without it, LumoAuth answers 403 with the code
  `INSUFFICIENT_PERMISSIONS`.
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

A check about a subject other than the caller needs the `authz:check` scope or the
`authz.check` permission. An organization API key can hold the `authz:check` scope.

`expand()` returns the tree of subjects that hold a relation on an object. The tree
includes subjects that are reached through group membership and namespace rules.
`expand()` needs the `authz.check` permission or the `authz:check` scope.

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
send the client's API key or default token.

### Symfony and Laravel

The framework packages create the `LumoAuth` client from configuration and add
integration with each framework's security layer.

- **Symfony:** the bundle registers `LumoAuth\LumoAuth` for autowiring. It also provides
  `LumoAuthAccessTokenHandler`, which turns a LumoAuth bearer token into a Symfony user.
  See [`packages/symfony-bundle`](packages/symfony-bundle/README.md).
- **Laravel:** the service provider registers `LumoAuth\LumoAuth` as a singleton, adds
  the `LumoAuth` facade and adds the `lumoauth.permission` middleware. The middleware
  checks the signed-in user's LumoAuth user ID, which it reads from a model attribute that
  you configure. See [`packages/laravel`](packages/laravel/README.md).

### Agents

An agent is a non-human client, such as an AI assistant, that acts with its own identity
and capabilities. The PHP SDK has no separate agent class. You create a `LumoAuth` client
whose `tokenProvider` returns the agent's token.

**Get a token.** An agent with a client ID and secret uses the client credentials grant.
The token expires, so request a new one before `expires_in` runs out:

```php
$base = new LumoAuth(orgId: 'acme-corp');
$cache = ['token' => null, 'until' => 0];

$agent = new LumoAuth(orgId: 'acme-corp', tokenProvider: function () use ($base, &$cache): string {
    if ($cache['token'] === null || time() >= $cache['until'] - 30) {
        $t = $base->auth->clientCredentials(getenv('AGENT_CLIENT_ID'), getenv('AGENT_CLIENT_SECRET'));
        $cache = ['token' => $t['access_token'], 'until' => time() + (int) ($t['expires_in'] ?? 300)];
    }

    return $cache['token'];
});
```

An agent API key (`agk_…`) does not expire in this way. Return it from the provider:
`tokenProvider: fn () => getenv('LUMOAUTH_AGENT_KEY')`.

**Ask before acting.** `ask()` returns the decision with a reason and an audit ID.
`isAllowed()` returns only the `bool`.

```php
$decision = $agent->agents->ask('email:send', ['to' => 'cfo@acme.com']);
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

### Human approvals

Before an agent takes an action that is hard to undo, it can ask a person to approve it.
LumoAuth sends a push notification to the person's phone, and the person taps approve or
deny in the LumoAuth mobile app. Approvals need an agent credential.

```php
$result = $agent->approvals->require(
    taskId: 'wire-7741',
    reason: 'Wire $4,500 to vendor INV-7741',
    onBehalfOf: 'ada@acme.com',
    impact: 'high',              // low, medium (default), high or critical
    timeoutS: 120,
);

if ($result->isApproved()) {
    // do the wire transfer
}
```

`require()` sends the request and then polls the status. It polls every `pollIntervalS`
seconds, which is 1.5 by default. It stops when the person answers or when `timeoutS`
seconds pass, which is 90 by default. It returns
an `ApprovalResult` with `status`, `token`, `taskId`, `impact`, `reason`, `respondedAt`
and `approvedBy`. The status is `approved`, `denied` or `expired`. It stays `pending` when
the timeout ends first. `require()` does not throw on a denial; check `isApproved()`.
`approvedBy` is the LumoAuth user ID of the person who approved, as a string. It is `null`
unless the status is `approved`.

To poll yourself, call the steps one by one:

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
    $result = $agent->approvals->require('wire-7741', 'Wire $4,500 to vendor INV-7741', 'ada@acme.com', 'high');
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

$agent->jit->completeTask($task['task_id']);
```

The second argument of `request()` is one RFC 9396 authorization details object, and it
needs a `type`. Low-risk requests are approved at once. High-risk requests stay `pending`
until a person approves them. A request status is `pending`, `approved`, `denied`,
`expired`, `used` or `revoked`. `evaluateTask($taskId, 'completed', $notes)`
records the outcome of a task. People who review JIT requests use `pending()`, which
needs a browser session or a user access token with `jit:approve`. It returns the list of
pending requests. A portal test token is
not accepted on the JIT calls.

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

**Consent helpers.** `delegation->consentUrl()` builds an authorization URL with
`prompt=consent` and `access_type=offline`. `exchangeCode()`, `refreshUserToken()` and
`revoke()` call the matching `auth` methods.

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
API rejects it. When the MCP server requires DPoP, use a DPoP-bound exchange instead.
`getToken()` does not send a DPoP proof.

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
must not contain `/`, `:`, `#` or `*`. A tool name has at most 80 characters. Bad input
throws `LumoAuthValidationError`.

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
  consent first, it returns `authorization_required`, `auth_url` and `request_token`.
- `exchangeCode()` redeems the consent code. The redirect URI must match exactly.
- `refresh($refreshToken, $resourceToken, $agentJwt)` needs a fresh resource token every time.
- `signedRequest()` sends the bearer token and a signature that covers it. It returns
  the PSR-7 response without mapping errors.
- `discoverIssuer()` and `discoverResource($url)` fetch the discovery documents for AAuth.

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

For the full REST API, install the generated client and pass it the configuration from
`api()`. The configuration carries the base URL and the client's credential:

```bash
composer require lumoauth/api-client
```

```php
$users = new \LumoAuth\ApiClient\Api\AdminUsersApi(null, $lumo->api());
```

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
├── LumoAuthValidationError           VALIDATION_ERROR  bad input, caught before the request; $issues
├── LumoAuthConfigError               CONFIG_ERROR   missing orgId, missing ext-sodium, …
├── LumoAuthNetworkError              NETWORK_ERROR  no response (DNS, TLS, timeout)
├── LumoAuthApprovalDeniedError       APPROVAL_DENIED
├── LumoAuthApprovalTimeoutError      APPROVAL_TIMEOUT
├── LumoAuthApprovalNotDeliveredError APPROVAL_NOT_DELIVERED  no push prompt was sent; $reason, $taskId
└── LumoAuthBudgetExceededError       BUDGET_EXCEEDED
```

`LumoAuthApprovalDeniedError`, `LumoAuthApprovalTimeoutError` and
`LumoAuthBudgetExceededError` exist so that the taxonomy matches the other SDKs. The PHP
SDK does not throw them. `approvals->require()` returns the status instead.
`approvals` throws `LumoAuthApprovalNotDeliveredError` when LumoAuth sent no push prompt.
See [Human approvals](#human-approvals).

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
| `expand($object, $relation)` | The tree of subjects with the relation | `authz.check` permission or `authz:check` scope |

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
| `ask($action, $context = null)` | The decision for an action | agent credential or user token |
| `isAllowed($action, $context = null)` | The decision as a `bool` | agent credential or user token |
| `me()` | Identity, capabilities and workspace | agent credential or user token (`authz:read` for capabilities) |
| `info()`, `capabilities()`, `budget()` | Userinfo, capability names, budget policy | agent credential |
| `register($name, $clientId, $description, $capabilities, $jwksUri)` | Registers an agent | user token with `admin:agents:write` |
| `authorizeMcpTool($serverId, $tool)` | The agent's decision for one MCP tool, as `AgentMcpToolDecision` | agent credential |

**`$lumo->approvals`** (org, agent credential)

| Method | What it does |
|---|---|
| `create($taskId, $reason, $onBehalfOf, $impact = 'medium', $meta = null)` | Sends an approval request; `approval_token` is `null` when `status` is `email_fallback_sent` |
| `status($token)` | The current status |
| `wait($token, $pollIntervalS = 1.5, $timeoutS = 90.0)` | Polls until the status is not `pending` |
| `require(…)` | `create()` and `wait()` together; returns `ApprovalResult`, or throws `LumoAuthApprovalNotDeliveredError` when no push prompt was sent |

**`$lumo->jit`** (org)

| Method | What it does | Needs |
|---|---|---|
| `createTask($name, $taskType, $onBehalfOf)` | Starts a task | agent credential |
| `request($taskId, $authorizationDetails, $justification, $ttl = 300)` | Requests permissions | agent credential |
| `status($requestId)`, `token($requestId)` | The request status; the JIT token | agent credential |
| `completeTask($taskId)` | Ends the task and revokes its tokens | agent credential |
| `evaluateTask($taskId, $result, $notes)` | Records the task outcome | agent credential |
| `pending()` | Requests that still need a reviewer's decision | user token with `jit:approve` |

**`$lumo->auth`**

| Method | What it does |
|---|---|
| `authorizationUrl(…)` | Builds the URL for the authorization code flow |
| `exchangeCode(…)`, `refreshToken(…)`, `clientCredentials(…)` | Token grants |
| `tokenExchange(…)` | RFC 8693 token exchange |
| `revoke($token, $hint, $clientId, $clientSecret)` | Revokes a token |
| `userinfo($accessToken = null)` | The OpenID Connect userinfo |

**`$lumo->delegation`**: `consentUrl()`, `exchangeCode()`, `refreshUserToken()`,
`exchange()`, `revoke()`, and the static `parseActorChain()` and `subject()`.
`Delegation::MAX_DELEGATION_DEPTH` is 3.

**`$lumo->mcp`**

| Method | What it does | Needs |
|---|---|---|
| `getToken($serverId, $subjectToken = null)` | A token for one MCP server. `$serverId` is the server's https URL | any token |
| `authorizeTool($serverId, $subjectType, $subjectId, $tool)` | The decision for one tool, as `McpToolDecision`. `$serverId` is the `mcp_…` ID | the MCP server's own token with `mcp:authorize` |

**`LumoAuth`**: `http()`, `api()`, and the constants `DEFAULT_BASE_URL` and `VERSION`.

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
| `LumoAuthRateLimitError` | Too many requests | Wait `retryAfter` seconds and retry |
| `LumoAuthConfigError: orgId is required` | The call runs inside an organization | Pass `orgId` or set `LUMOAUTH_ORG_ID` |
| `LumoAuthConfigError: AAuth signing needs ext-sodium` | `ext-sodium` is missing | Install or enable `ext-sodium` |

## Versioning and compatibility

The packages follow semantic versioning, and releases are tagged on Packagist. The
framework packages require `lumoauth/lumoauth` `^1.0`. This SDK needs version 1.0.0 or
later of the LumoAuth API, as recorded in `sdk-contract/features.json`.

## Development

This repository is a Composer monorepo. The root `composer.json` installs the core
package through a `path` repository and runs its tests. The framework packages are only
validated here. Applications install them from their own Packagist mirrors.

```bash
composer install
vendor/bin/phpunit                                   # the contract tests skip when ../sdk-contract is missing
composer validate-packages                           # composer validate for every package
python3 ../sdk-contract/scripts/gen-php-routes.py    # regenerate packages/lumoauth/src/Routes.php
```

`Routes.php` is generated from `sdk-contract/routes.json`; do not edit it by hand. CI
runs the tests on PHP 8.1, 8.3 and 8.4 with `ext-sodium`. CI also checks that
`Routes.php` matches the contract.

Publishing follows `playbooks/sdk-publish-packagist.md`. Each package directory is split
with `git subtree split` to `LumoAuth/lumoauth-php`, `LumoAuth/symfony-bundle` and
`LumoAuth/laravel`, and it is tagged there.

## Licence

MIT, as declared in each package's `composer.json`.
