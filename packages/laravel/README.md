# lumoauth/laravel

The LumoAuth package for Laravel 12 and 13. It adds four things:

- A service provider that registers `LumoAuth\LumoAuth` as a singleton.
- The `LumoAuth` facade.
- The `lumoauth.permission` route middleware.
- The `lumoauth.poppy` route middleware, which verifies the requests that personal agents
  send to your API.

The package builds on the core SDK, [`lumoauth/lumoauth`](../lumoauth/README.md). That
package documents the namespaces, credentials, scopes and errors.

**Support level: maintained.** The package and the core SDK keep the whole API of the shared
SDK contract, and they get security fixes. New agent features arrive first in the
[JS/TS](https://github.com/lumoauth/sdk-js) and [Python](https://github.com/lumoauth/sdk-python)
SDKs, which have full support. New helper features arrive here later, or on request.

Laravel 12 needs PHP 8.2 or later, and Laravel 13 needs PHP 8.3 or later. The package does
not support Laravel 11 and earlier: they get no security fixes any more, and Composer refuses
to install versions with known security advisories.

## Install

```bash
composer require lumoauth/laravel
php artisan vendor:publish --tag=lumoauth-config   # optional; the environment variables work without it
```

The first command installs the latest version.
[Packagist](https://packagist.org/packages/lumoauth/laravel) lists the versions.

Package discovery registers the service provider and the facade alias.

The SDK sends its requests through a PSR-18 client and finds one by itself. A Laravel
application already has `guzzlehttp/guzzle`, which is such a client, so nothing else is
needed. In an application without it, run `composer require guzzlehttp/guzzle`.

## Configuration

```dotenv
LUMOAUTH_URL=https://app.lumoauth.dev
LUMOAUTH_ORG_ID=acme-corp
LUMOAUTH_API_KEY=lmk_…
```

| Key in `config/lumoauth.php` | Environment variable | Default |
|---|---|---|
| `url` | `LUMOAUTH_URL` | `https://app.lumoauth.dev` (EU: `https://eu.app.lumoauth.dev`) |
| `org_id` | `LUMOAUTH_ORG_ID` | none; not needed with `custom_domain` |
| `custom_domain` | `LUMOAUTH_CUSTOM_DOMAIN` | none; the organization's own domain, such as `auth.acme.com`. It replaces `url`. See [Use a custom domain](#use-a-custom-domain). |
| `api_key` | `LUMOAUTH_API_KEY` | none; sent as `X-API-Key` |
| `user_subject_attribute` | `LUMOAUTH_USER_SUBJECT_ATTRIBUTE` | `lumoauth_sub`; the user model attribute that holds the LumoAuth user ID |
| `audience` | `LUMOAUTH_AUDIENCE` | none; the Resource URI of your API, such as `https://api.example.com`. `lumoauth.auth` and the `lumoauth` guard need it, and accept only a token whose `aud` contains it. See [Accept bearer tokens from LumoAuth](#accept-bearer-tokens-from-lumoauth). |
| `required_scopes` | none | `[]`; scopes that every request to `lumoauth.auth` must carry |
| `require_dpop` | none | `false`; `true` refuses every access token that is not DPoP-bound |
| `public_origin` | none | `null`; the public origin of your API, for an application behind a proxy |
| `resource_metadata` | none | `null`; the address where your API serves its protected resource metadata (RFC 9728). Every 401 of `lumoauth.auth` then names it. |
| `client_id` | `LUMOAUTH_CLIENT_ID` | none; the client ID of a confidential application whose allowed scopes include `poppy:verify` |
| `client_secret` | `LUMOAUTH_CLIENT_SECRET` | none; the client secret of that application |
| `poppy.public_origin` | `LUMOAUTH_POPPY_PUBLIC_ORIGIN` | none; the address that personal agents call, such as `https://shop.example.com`. The `lumoauth.poppy` middleware needs it. |

## Use a custom domain

An organization can serve LumoAuth on its own domain, for example
`https://auth.acme.com`. Set the domain instead of `LUMOAUTH_URL` and `LUMOAUTH_ORG_ID`:

```dotenv
LUMOAUTH_CUSTOM_DOMAIN=auth.acme.com
LUMOAUTH_API_KEY=lmk_…
```

With a custom domain:

- The client sends every request to the domain, and `url` is not used.
- The organization ID is not needed, and no path has an `/orgs/...` segment.
- The issuer of OAuth and OpenID Connect is the bare domain, `https://auth.acme.com`.
  `$lumo->issuer()` returns it.
- The `lumoauth.permission` and `lumoauth.poppy` middleware call the domain too.

A value with a path, a query, a fragment or credentials throws `LumoAuthConfigError`
when Laravel creates the client. If you published `config/lumoauth.php` before this
option existed, the package still reads `LUMOAUTH_CUSTOM_DOMAIN`.

## Use the client

Inject `LumoAuth\LumoAuth` anywhere that the container resolves classes. The container
also binds it as `lumoauth`.

```php
use LumoAuth\LumoAuth;

final class DocumentController
{
    public function __construct(private readonly LumoAuth $lumo) {}

    public function update(Request $request, string $id)
    {
        abort_unless($this->lumo->permissions->check('document.edit'), 403);
        // …
    }
}
```

The SDK exposes its namespaces as properties, and a facade forwards only method calls.
To reach a namespace through the facade, get the client first:

```php
use LumoAuth\Laravel\Facades\LumoAuth;

LumoAuth::getFacadeRoot()->permissions->check('document.edit');
```

The configured client uses the organization API key. A permission check with that key is
about the user who created the key. To check a signed-in user, pass the user's LumoAuth
user ID as `userId:`. The API key needs the `authz:check` scope for this:

```php
$this->lumo->permissions->check('document.edit', userId: $request->user()->lumoauth_sub);
```

The LumoAuth user ID is a UUID: the `sub` claim of the user's LumoAuth tokens. Your app's
own user ID does not work. Store the `sub` on the user model when the user signs in with
LumoAuth, for example in a `lumoauth_sub` column. You can also call LumoAuth with the
user's own access token:

```php
$asUser = new \LumoAuth\LumoAuth(orgId: 'acme-corp', tokenProvider: fn () => session('lumoauth_access_token'));
$asUser->permissions->check('document.edit');
```

## Accept bearer tokens from LumoAuth

For an API, the `lumoauth.auth` middleware authenticates the request with a LumoAuth
access token. It accepts a token only when the token was issued for your API.

**Set the audience first.** The audience is the Resource URI of your API: the value that
a client sends as `resource` when it asks for a token. LumoAuth writes it into the `aud`
claim of the token.

```dotenv
LUMOAUTH_AUDIENCE=https://api.example.com
```

```php
use Illuminate\Http\Request;

Route::middleware('lumoauth.auth')->group(function () {
    Route::get('/me', fn (Request $request) => ['sub' => $request->user()->sub()]);
    Route::post('/orders', CreateOrder::class)->middleware('lumoauth.auth:orders:write');
    Route::put('/documents/{id}', UpdateDocument::class)->middleware('lumoauth.permission:documents.edit');
});
```

The middleware and the `lumoauth` guard need the audience. Without it they throw
`LumoAuthConfigError` when Laravel creates them, and the message says what to set. No
setting switches the audience check off. Run `php artisan lumoauth:check` in your
deployment: it reports a missing audience before the first request arrives. An
application that uses only the API client does not need the audience.

The middleware verifies each token locally, with no call to LumoAuth per request. It
checks these things:

- The token is a JWT whose `typ` header is `at+jwt`, or `application/at+jwt`, which is
  the long name of the same type. An ID token, a transaction
  token and an opaque token are refused. Set the access token format of the clients'
  application to JWT.
- The signature matches a key of your organization. The middleware keeps the keys in
  Laravel's cache.
- The issuer is your organization, and `aud` contains your audience. A token for another
  API of your organization is refused, and so is a token for LumoAuth's own API.
- The token has not expired, and it is not a test token.
- A DPoP-bound token comes with `Authorization: DPoP …` and a `DPoP` proof of this
  request. The proof must be at most 60 seconds old and at most 60 seconds ahead of the
  clock, and its `jti` must have 16 to 512 characters. The middleware accepts each
  proof once. It keeps the used proofs in Laravel's cache, so every worker refuses a
  proof that another worker has seen.
- A token that is bound to something other than a DPoP key, such as a client certificate,
  is refused.

You can put the middleware on a group and again on a route of the group, as in the example.
It checks the token and the proof once for each request, and the scopes each time.

The middleware never asks the UserInfo endpoint whether a token is valid. A token is not
checked for revocation before it expires. Call `$lumo->auth->introspect()` where that
matters.

| Request | Answer |
|---|---|
| No token | 401 with `WWW-Authenticate: Bearer realm="api"` |
| A refused token | 401 with `error="invalid_token"`. The scheme is `DPoP` for a DPoP-bound token. |
| A required scope is missing | 403 with `error="insufficient_scope"` and the scope list |
| The keys cannot be read | 503 `temporarily_unavailable`. No token is accepted, and the cause is logged. |
| The token is accepted | `$request->user()` is a `LumoAuth\Laravel\Auth\LumoAuthUser` and the request continues |

The answer to a refused token is always the same text. It does not say which check
failed, and it never contains the token. The cause goes to the log at debug level.

**Scopes.** `lumoauth.auth:orders:write` requires the scope `orders:write` on that route.
List several scopes with commas. `required_scopes` in `config/lumoauth.php` lists the
scopes that every route requires. Scopes compare exactly.

**The user.** `$request->user()` and `$request->user('lumoauth')` return the user of the
token. With the name of another guard, such as `$request->user('admin')`, you get the user
of that guard. `LumoAuthUser` is built from the verified claims of the token and from
nothing else:

```php
$user = $request->user();
$user->sub();                    // the subject: a user ID, or agent_agt_… for an agent
$user->hasScope('orders:read');
$user->clientId();
$user->isAgent();                // true only for an agent token
$user->agentId();                // agt_… or null
$user->act();                    // the actor chain of a delegated token, or null
$user->tokenRoles();             // the roles claim of the token
$user->capabilities();
$user->authorizationDetails();
$user->token();                  // the raw token, for calls that your API makes as the caller
```

The attribute `lumoauth_sub` is the `sub` claim, which `lumoauth.permission` reads, so
the two middlewares work together. The raw token is left out of `dd()`, `var_dump()` and
serialization.

The package also registers the guard `lumoauth` (`auth:lumoauth`,
`Auth::guard('lumoauth')`) with the same check. Laravel's own `auth` middleware answers
without the `WWW-Authenticate` header and may redirect to a login route, so prefer
`lumoauth.auth` for an API.

**More options** in `config/lumoauth.php`: `require_dpop` set to `true` refuses every
token that is not DPoP-bound. Set `public_origin` (such as `https://api.example.com`)
when the application sits behind a proxy and does not see the public address. The
middleware then compares the address in a DPoP proof with this origin and the request
path. With trusted proxies configured in Laravel, you do not need it.

Set `resource_metadata` to the address where your API serves its protected resource
metadata (RFC 9728), such as `https://api.example.com/.well-known/oauth-protected-resource`.
Every 401 of the middleware then carries it, and a client reads there which
authorization server issues tokens for your API:

```text
WWW-Authenticate: Bearer realm="api", resource_metadata="https://api.example.com/.well-known/oauth-protected-resource"
```

The value must be a full `http` or `https` address. Another value throws
`LumoAuthConfigError` when Laravel creates the middleware.

## Route middleware

```php
Route::put('/documents/{id}', UpdateDocument::class)
    ->middleware('lumoauth.permission:document.edit,document.view');
```

The middleware requires every listed permission. It checks the signed-in user's
LumoAuth user ID, and it never uses your app's own user ID. It reads that ID from the user
model attribute that `user_subject_attribute` names, `lumoauth_sub` by default.

| Situation | Response |
|---|---|
| Nobody is signed in | 401 |
| The user has no LumoAuth user ID | 403 |
| LumoAuth does not know the ID (`SUBJECT_NOT_FOUND`) | 403 |
| A listed permission is missing | 403 |
| Every listed permission is granted | The request continues |
| LumoAuth could not answer: no connection, a timeout, a status 5xx or 429 | 503 `temporarily_unavailable`, with `Retry-After` when LumoAuth sent a 429 with a whole number of seconds |
| LumoAuth refused the API key or the request, or its answer could not be read | 502 `server_error` |

Every request is one request to LumoAuth. The middleware keeps no answer, so a
permission that was revoked stops working at the next request.

The last two rows mean that LumoAuth gave no decision. The request does not pass, and
the caller never gets LumoAuth's own status. The middleware throws
`LumoAuth\Laravel\Http\UpstreamFailureException`, an HTTP exception with
`Cache-Control: no-store` and a fixed text. It never holds LumoAuth's message, and the
middleware writes the cause to the log at warning level. A client that asks for HTML
gets your error page for the status, such as `errors/503.blade.php`. Every other
client gets a JSON body with `error` and `error_description`.

The configured API key needs the `authz:check` scope. Without it LumoAuth refuses the
question, and the caller gets 502: your application must be repaired, not the caller's
request. A configuration error of the SDK (`LumoAuthConfigError`) is thrown as it is,
and Laravel answers 500.

When the ID lives somewhere else, set a resolver in a service provider's `boot()` method:

```php
use LumoAuth\Laravel\Http\Middleware\RequirePermission;

RequirePermission::resolveSubjectUsing(fn ($user) => $user->identities()->where('provider', 'lumoauth')->value('subject'));
```

## Verify requests from personal agents

A personal agent is an AI assistant that acts for one person, and it sends a
`Poppy-Session` header to your API, as the Personal Agent Protocol defines. The
`lumoauth.poppy` middleware asks LumoAuth to verify that header before the route runs. The
route then gets the personal agent, the user, the Session and the account of the request.

The package authenticates these calls as one of your organization's confidential
applications. The application needs the `poppy:verify` scope among its allowed scopes.
Set its credentials and the public origin of your API:

```dotenv
LUMOAUTH_ORG_ID=acme-corp
LUMOAUTH_CLIENT_ID=client_…
LUMOAUTH_CLIENT_SECRET=…
LUMOAUTH_POPPY_PUBLIC_ORIGIN=https://shop.example.com
```

If you published `config/lumoauth.php` before this feature, the package still reads these
variables. Publish the file again to see the new keys.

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

**Parameters.** Every middleware parameter is a scope that the operation needs. Two
parameters have another meaning: `resource=<identifier>` and `allow_replay`. Separate
parameters with commas. `RequirePoppySession::using()` builds the same string from named
arguments:

```php
Route::post('/orders/{id}/return', ReturnOrder::class)
    ->middleware('lumoauth.poppy:orders:read,orders:write');

Route::post('/mcp', McpEndpoint::class)->middleware(RequirePoppySession::using(
    requiredScope: 'orders:write',
    resource: 'https://mcp.shop.example.com/mcp',   // only tokens that were issued for this service
    allowReplay: true,                              // accept a Session header that was verified before
));
```

| Situation | What happens |
|---|---|
| LumoAuth verifies the request | The route runs. `RequirePoppySession::verification($request)` returns the `PoppyVerification`. The result is also in the request attribute `lumoauth.poppy`. |
| LumoAuth rejects the request | The route does not run. The personal agent gets the response that LumoAuth gave: its status, every header and its body. |
| The SDK throws an error | The route does not run, and nothing is relayed. The personal agent gets `503` `temporarily_unavailable` with `Cache-Control: no-store`, and the cause is logged as a warning in the application log. This happens when LumoAuth cannot be reached, when the protocol is switched off for the organization (404), and when LumoAuth rejects your own application with 401, 403 or 429. |
| `poppy.public_origin` is missing or malformed | The middleware throws `LumoAuthConfigError` when Laravel creates it, and Laravel answers 500 |

- **The public origin comes from configuration.** The middleware builds the URL from
  `poppy.public_origin` and the path of the request as the client sent it
  (`getRequestUri()`). It never uses the `Host` header or the `X-Forwarded-*` headers. The
  path includes every route prefix.
- **Only the protocol's headers are sent to LumoAuth:** `Poppy-Session`, `Poppy-Version`,
  `Poppy-Extensions`, `Authorization` and `DPoP`. The middleware never reads the request
  body.
- **One verification for each request.** A Session header is good for one verification.
  Pass the `PoppyVerification` on to your own services.

To verify a request yourself, call the core SDK and relay a rejection with
`PoppyRefusalResponse`:

```php
use LumoAuth\Laravel\Http\PoppyRefusalResponse;
use LumoAuth\LumoAuth;

Route::post('/orders/{id}/return', function (Request $request, LumoAuth $lumo, string $id) {
    $who = $lumo->poppy->guard(config('lumoauth.poppy.public_origin'))->verify(
        $request->getRealMethod(),
        $request->getRequestUri(),
        $request->headers->all(),
        requiredScope: 'orders:write',
    );
    if (!$who->active) {
        return PoppyRefusalResponse::from($who);
    }
    // …
});
```

The core SDK also looks up and ends Sessions: `$lumo->poppy->getSessionStatus()` and
`$lumo->poppy->endSession()`. See the
[full guide](../../README.md#verify-requests-from-personal-agents) and the LumoAuth
documentation: [Session verification](https://docs.lumoauth.dev/agents/personal-agent-protocol-verify).

## Upgrading from 1.0.x

The `lumoauth.permission` middleware now checks the user's LumoAuth user ID. Version
1.0.x sent your app's own user ID (`getAuthIdentifier()`) as `userId:`. LumoAuth does not
know that ID. The check then failed with `SUBJECT_NOT_FOUND`, or it asked about a
different subject.

What changed:

- The middleware reads the LumoAuth user ID from the user model attribute that
  `user_subject_attribute` names. The default is `lumoauth_sub`. Set
  `LUMOAUTH_USER_SUBJECT_ATTRIBUTE` to use another attribute.
- When that attribute is empty, the middleware answers 403. It never falls back to your
  app's user ID.
- When the ID lives somewhere else, call `RequirePermission::resolveSubjectUsing()`. See
  [Route middleware](#route-middleware).

A user passes the middleware only after your app has stored the user's LumoAuth user ID.
To upgrade, add a column, and store the `sub` claim when the user signs in.

**1. Add the column.**

```php
<?php
// database/migrations/2026_10_26_000000_add_lumoauth_sub_to_users_table.php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('lumoauth_sub')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['lumoauth_sub']);
            $table->dropColumn('lumoauth_sub');
        });
    }
};
```

**2. Store the `sub` claim in the sign-in callback.** The example uses the SDK's
authorization code flow with PKCE. It reads `sub` from the userinfo response. Put your
OAuth client's ID and secret in `config/services.php` under `lumoauth`.

```php
// routes/web.php
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use LumoAuth\LumoAuth;

Route::get('/auth/lumoauth', function (LumoAuth $lumo) {
    $state = Str::random(40);
    $verifier = Str::random(64);
    session(['lumoauth_state' => $state, 'lumoauth_verifier' => $verifier]);

    return redirect()->away($lumo->auth->authorizationUrl(
        clientId: config('services.lumoauth.client_id'),
        redirectUri: route('lumoauth.callback'),
        scope: 'openid profile email',
        state: $state,
        codeChallenge: rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
    ));
});

Route::get('/auth/lumoauth/callback', function (Request $request, LumoAuth $lumo) {
    abort_unless(hash_equals((string) session()->pull('lumoauth_state'), (string) $request->query('state')), 400);

    $tokens = $lumo->auth->exchangeCode(
        code: (string) $request->query('code'),
        redirectUri: route('lumoauth.callback'),
        clientId: config('services.lumoauth.client_id'),
        clientSecret: config('services.lumoauth.client_secret'),
        codeVerifier: (string) session()->pull('lumoauth_verifier'),
    );
    $claims = $lumo->auth->userinfo($tokens['access_token']);

    // Find the user by the LumoAuth user ID first. Match an existing account by email
    // only when LumoAuth has verified that email.
    $user = User::firstWhere('lumoauth_sub', $claims['sub']);
    if ($user === null && ($claims['email_verified'] ?? false)) {
        $user = User::firstWhere('email', $claims['email']);
    }
    abort_if($user === null, 403, 'No account for this LumoAuth user.');

    $user->forceFill(['lumoauth_sub' => $claims['sub']])->save();
    Auth::login($user);
    session(['lumoauth_access_token' => $tokens['access_token']]);

    return redirect()->intended('/');
})->name('lumoauth.callback');
```

Existing users get their LumoAuth user ID on their next sign-in. Until then, the
middleware answers 403 for them.

## More

- Core SDK guide: [`lumoauth/lumoauth`](../lumoauth/README.md)
- Full guide and troubleshooting: [sdk-php README](../../README.md)

## Licence

MIT
