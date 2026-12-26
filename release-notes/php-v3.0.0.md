# LumoAuth PHP SDK v3.0.0 (`php-v3.0.0`)

**Release Date:** December 25, 2026  
**Tag:** `php-v3.0.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `3.0.0` |
| `lumoauth/laravel` | `3.0.0` |
| `lumoauth/symfony-bundle` | `3.0.0` |

All three packages have code changes. These notes cover every change since `php-v2.0.0`.

This is a major version. It adds enrollment by code, agent API keys, approvals that are bound to one exact call, transaction tokens and Cross App Access. It also makes approvals, permission checks and requests stricter by default. Read [Upgrade Notes](#upgrade-notes) before you upgrade.

These changes affect the most applications:

- `approvals->require()` returns only for an approval, and it spends one use of that approval.
- The Laravel and Symfony packages need `LUMOAUTH_AUDIENCE` to accept access tokens. They verify every token locally.
- The user of a bearer request holds the claims of the token, without `email`, `name` or other profile claims.
- A permission guard answers `503` or `502` when LumoAuth gave no decision.
- The client sends its credential only to its own origin, and it follows no redirect.

Enrollment, tool-call receipts and the redemption of approvals and JIT grants need a LumoAuth server that has these endpoints. `approvals->require()` redeems by default, so it needs the redemption endpoint too.

---

## Highlights & Fixes

### 1. Enroll an Agent by Code (`lumoauth/lumoauth`)

`LumoAuthAgent::enroll()` gives a machine its agent identity without a secret in an environment file. The machine creates a key pair and shows a link, a code and the fingerprint of the key. A person compares the fingerprint and approves the agent in the portal. The private key never leaves the machine.

```php
use LumoAuth\LumoAuthAgent;

// Once, from the command line
$agent = LumoAuthAgent::enroll(capabilities: ['invoices:read', 'invoices:send']);

// Later, in any process of the same user on this machine
$agent = new LumoAuthAgent();
```

- **Storage:** the enrollment is stored under `~/.lumoauth`, or under `LUMOAUTH_HOME`. The directories have mode `0700` and the files have mode `0600`. Keep the store outside the web root.
- **Where to run it:** run `enroll()` from the command line, as the user that runs the agent. For PHP-FPM, that is the user of the pool.
- **Several agents:** `profile:` or `LUMOAUTH_AGENT_PROFILE` keeps the agents of one organization apart.
- **For your own interface:** `onCode:` receives the link, the code and the fingerprint. `agents->startEnrollment()` and `agents->pollEnrollment()` make the two requests separately.
- **New classes in `LumoAuth\Enrollment`:** `EnrollmentStore`, `StoredEnrollment`, `EnrollmentStart` and `EnrollmentPoll`.

See [Agents](../README.md#agents).

### 2. One Approval, One Action (`lumoauth/lumoauth`)

`approvals->require()` now returns only when the person approved and LumoAuth counted one use of the approval. Every other outcome throws. Pass the tool call as `call`, and the approval is good for that exact call only.

```php
$arguments = ['order_id' => 'order_8841', 'amount' => '50.00', 'currency' => 'USD'];

$agent->approvals->require(
    taskId: 'refund-order-8841',
    reason: 'The customer reported a damaged item in order 8841',
    onBehalfOf: 'ada@acme.com',
    call: ['name' => 'create_refund', 'arguments' => $arguments],
);

createRefund($arguments);   // runs only after LumoAuth counted the use
```

- **Read the outcome as a value:** `requestAndWait()` takes the same arguments without `redeem`. It returns `approved`, `denied`, `expired` or `pending`, and it never redeems a use.
- **Ask the owner:** leave `onBehalfOf` out, and LumoAuth asks the owner of the agent. The result has `delivery` and `approvalUrl`. `onCreated` receives the first answer before the wait starts, so that the agent can show the link.
- **State the facts:** `authorizationDetails` holds the type, the actions, the amount and the currency of the action. `expiresIn` is the number of seconds that the request stays open.
- **Redeem by yourself:** `approvals->redeem($token, callSha256:, amount:, currency:, call:)` spends one use right before the action and returns an `ApprovalRedemption`. A refusal throws with a code such as `grant_used`, `call_mismatch` or `amount_mismatch`. The SDK never repeats the call.
- **JIT grants:** `jit->redeem(token: …)` and `jit->redeem(grantId: …)` do the same for a just-in-time grant and return a `JitRedemption`.
- **`LumoAuth\CallDigest`:** `CallDigest::of($name, $arguments)` returns the SHA-256 digest of a call, and `CallDigest::canonical()` returns the text that is hashed. Decode arguments that arrive as JSON text with `json_decode($json)`, so that `{}` stays an object.
- **Limits:** `LumoAuthLimitExceededError` and `LumoAuthTooManyPendingApprovalsError` are new classes for status 429. Both extend `LumoAuthRateLimitError`.
- A status result now has `maxUses`, `usesRemaining` and `redeemableUntil`.

See [Human approvals](../README.md#human-approvals) and [Just-in-time permissions](../README.md#just-in-time-permissions).

### 3. Accept Access Tokens in Laravel and Symfony (`lumoauth/laravel`, `lumoauth/symfony-bundle`)

Both packages now verify every access token locally. They check the token type, the signature, the issuer, the audience, the expiry and the DPoP proof of a bound token.

```php
Route::get('/orders', ListOrders::class)->middleware('lumoauth.auth:orders:read');   // Laravel
```

- **Audience:** `LUMOAUTH_AUDIENCE` is the Resource URI of your API, and it is required.
- **Scopes:** `required_scopes` lists the scopes that every request must carry. A Laravel route adds its own, as in the example. A missing scope gets `403` with `error="insufficient_scope"`.
- **DPoP:** `require_dpop` refuses every token that is not DPoP-bound. `public_origin` names the public origin of an API behind a proxy.
- **Used proofs:** they are kept in `cache.app` or in Laravel's cache, so every PHP process refuses a proof that another process has accepted. The new classes `Psr6ReplayCache` and `Psr16ReplayCache` do this for your own verifier.
- **Protected resource metadata (RFC 9728):** `resource_metadata` is the address of that document. Every `401` challenge then carries it.
- **The user:** it has `scopes()`, `hasScope()`, `clientId()`, `isAgent()`, `agentId()`, `act()`, `tokenRoles()`, `capabilities()`, `authorizationDetails()`, `isDpopBound()` and `token()`.
- **Symfony:** `LumoAuthAccessTokenExtractor` reads `Authorization: Bearer` and `Authorization: DPoP`. `LumoAuthAuthenticationFailureHandler` answers with the `DPoP` scheme for a bound token, and with `403` for a missing scope.
- **Laravel:** `php artisan lumoauth:check` reports a missing audience before the first request.
- **Fixed in Laravel:** a DPoP request passes when `lumoauth.auth` is on a group and again on a route of that group. The second pass refused the proof as already used.
- **Fixed in Laravel:** `$request->user('admin')` returns the user of the guard `admin` on a route with `lumoauth.auth`. It returned the user of the access token.

See the [Laravel README](../packages/laravel/README.md#accept-bearer-tokens-from-lumoauth) and the [Symfony README](../packages/symfony-bundle/README.md#accept-bearer-tokens-from-lumoauth).

### 4. Clear Answers During an Outage (`lumoauth/laravel`, `lumoauth/symfony-bundle`)

The Laravel `lumoauth.permission` middleware and the Symfony permission voter now separate a denial from a check that failed:

| Answer | Meaning |
| :--- | :--- |
| `403` | LumoAuth denied the person, or does not know the person. |
| `503` `temporarily_unavailable` | LumoAuth could not answer: no connection, a timeout, a status 5xx or 429. Clients may try again. |
| `502` `server_error` | LumoAuth refused the API key or the request, or its answer held no decision. The application must be repaired. |

The `502` and `503` answers carry `Cache-Control: no-store` and a fixed text. The cause goes to your log at warning level. `LumoAuth\Http\UpstreamFailure` applies the same rule in a guard of your own.

### 5. More for Agents (`lumoauth/lumoauth`)

- **Agent API keys:** `new LumoAuthAgent(apiKey: 'agk_…')`, or `LUMOAUTH_AGENT_API_KEY`. The key goes only to LumoAuth. Calls that need an access token throw `LumoAuthConfigError` for such an agent, for example `accessToken()` and `getMcpToken()`.
- **Model usage:** `$agent->trackUsage($modelAnswer)` adds up token and cost numbers and reports the total to LumoAuth. `flushUsage()` reports at once. Tracking is off until you pass `reportUsage: true` or set `LUMOAUTH_REPORT_USAGE=1`.
- **Tool-call receipts:** `$agent->reportToolCalls($receipts)` sends one receipt for each tool call to the audit log. A `ToolCallReceipt` can hold a digest of the arguments, and it never holds arguments or results.
- **User authorization:** `$agent->requireUserAuthorization($authorizationDetails, loginHint: …)` asks a named user to approve one action. It returns a token for that action, and only after an approval. `startUserAuthorization()` and `pollUserAuthorization()` make the two steps separately.
- **Tasks:** `jit->createTask(parentTaskId: …)` names the task of the agent that handed the work over.
- **Workload attestation:** `agents->attest()` reads `LUMOAUTH_AGENT_ID` when you pass `null` as the agent ID.

### 6. Transaction Tokens and Cross App Access (`lumoauth/lumoauth`)

- **Transaction tokens:** `auth->requestTransactionToken($incomingToken, purpose:, scopes:)` and `$agent->requestTransactionToken()` exchange the token of an incoming request for one that lasts 300 seconds. An internal service checks it locally with `LumoAuth\Verify\TransactionTokenVerifier`.
- **Cross App Access:** `auth->requestIdentityAssertion($idToken, $audience)` exchanges the user's ID token for an identity assertion (ID-JAG) for another authorization server. `auth->redeemIdentityAssertion($assertion)` presents an assertion for an access token.
- **Client assertions:** `ClientAuth::privateKeyJwt()` takes an `audience`.

See [Transaction tokens for a call chain](../README.md#transaction-tokens-for-a-call-chain) and [Cross App Access](../README.md#cross-app-access-tokens-at-another-application-without-a-second-consent).

### 7. Trace Context (`lumoauth/lumoauth`)

Every request to LumoAuth carries a W3C `traceparent` header, and LumoAuth writes the trace ID on its audit entries. The value comes from the `traceparent` argument of the call, then from `traceparentProvider`, then from the current OpenTelemetry span, and otherwise from a new trace. One call of the SDK uses one trace ID for all its requests.

`open-telemetry/api` is optional and is listed under `suggest`. The new class `LumoAuth\TraceContext` has `newTraceparent()`, `isValidTraceparent()` and `traceIdOf()`.

### 8. Safer Defaults for Requests and Keys (`lumoauth/lumoauth`)

- **Destinations:** the credential goes only to the origin of the base URL or the custom domain. The SDK follows no redirect.
- **Input checks:** empty credentials, empty subjects and unusable path values throw before any request.
- **Logs:** `var_dump()`, `dump()` and `dd()` of clients, keys, users and answer objects show no secret and no token. The messages of network errors hold none either. Methods that return an array, such as `exchangeCode()`, still return the token answer as it is, so do not log that array.
- **Signing keys:** cached keys are read again after 10 minutes. When LumoAuth cannot be reached, the last keys are used until they are one hour old.
- **Limits:** a Guzzle or Symfony client that the SDK discovers ends a request after 30 seconds. A discovery document or a key set may have 1 MiB, and every other answer 32 MiB.
- **Permission checks:** the SDK keeps no answer. A permission that was revoked stops working at the next check.

### 9. The Generated Client (`lumoauth/lumoauth`)

`$lumo->apiClient(AdminUsersApi::class)` returns an API object of the generated client, with the base URL and the credential of your client. It follows no redirect. Use it in place of `new AdminUsersApi(null, $lumo->api())`.

`api()` now reads the token provider at every call and returns a new object. A worker that served several users kept the token of the first user before. Create a new API object for each request.

---

## Upgrade Notes

### Before you install

- **Update the packages together.** `lumoauth/laravel` 3.0.0 and `lumoauth/symfony-bundle` 3.0.0 require `lumoauth/lumoauth` `^3.0`. A constraint such as `"^2.0"` in your own `composer.json` blocks the update, so change it to `^3.0` for every LumoAuth package that you list. Then run one of these commands:

  ```bash
  composer update lumoauth/lumoauth
  composer update lumoauth/lumoauth lumoauth/laravel -W
  composer update lumoauth/lumoauth lumoauth/symfony-bundle -W
  ```

- The requirements for PHP, Laravel and Symfony have not changed since 2.0.0. There are no new required dependencies.
- `LumoAuth::VERSION` is now `'3.0.0'`.

### Bearer tokens in Laravel and Symfony

- **Set `LUMOAUTH_AUDIENCE`.** Without it, the `lumoauth.auth` middleware, the `lumoauth` guard and the Symfony token handler throw `LumoAuthConfigError`. Clients must ask for the token with that value as `resource`. Set the access token format of the clients' application to JWT, because opaque tokens are refused. An application that uses only the API client needs no audience.
- **Load the profile yourself.** The user holds the verified claims of the token, not the UserInfo profile. `$request->user()->email` is no longer there.

  ```php
  $profile = $lumo->auth->userinfo($request->user()->token());
  ```

- **Update the Symfony firewall.** Add the new extractor and the new failure handler:

  ```yaml
  access_token:
      token_handler: LumoAuth\Symfony\Security\LumoAuthAccessTokenHandler
      token_extractors: LumoAuth\Symfony\Security\LumoAuthAccessTokenExtractor
      failure_handler: LumoAuth\Symfony\Security\LumoAuthAuthenticationFailureHandler
  ```

- **Read the cause of a refusal in your log.** Every refused token gets the same `401` with `error="invalid_token"`. The two packages no longer send the code `invalid_dpop_proof`.
- **Expect the end of a Symfony session with the access token.** In a firewall with a session, the user is signed out after `exp`. Use `stateless: true` for an API.
- **Resolve `AuthenticateBearerToken` and `AccessTokenCheck` from the container.** Their constructors changed, and so did the constructor of the Symfony `LumoAuthUser`. `AccessTokenCheck::verifiesLocally()`, `refusalText()` and `audienceOf()` are removed. In your own framework, call `(new AccessTokenCheck($lumo, $audience))->authenticate(...)`.

### Permission guards

- **Handle `502` and `503`.** Check monitoring rules and clients that expect only `403` (Symfony) or `500` (Laravel) when a check fails.
- **Name a permission.** `->middleware('lumoauth.permission')` without a name throws `LumoAuthConfigError`. Write `lumoauth.permission:document.edit`.
- **Symfony applications with their own user class need a resolver.** The voter asks only about the `sub` of a `LumoAuthUser`, and it denies the permission for every other user. Set `lumoauth.subject_resolver` to a service that implements `LumoAuthSubjectResolverInterface` and returns the LumoAuth user ID.
- **Only the boolean `true` means allowed.** `agents->isAllowed()`, `permissions->check()`, `checkAny()`, `checkAll()`, `zanzibar->check()` and `abac->isAllowed()` treat every other answer as a denial. Code that uses these helpers needs no change.

### Approvals

- **Remove your own check and redemption after `approvals->require()`.** A denial throws `LumoAuthApprovalDeniedError`. An expired request, or a wait that ends first, throws `LumoAuthApprovalTimeoutError`. Both carry the last result as `$e->approval`.

  ```php
  // Before
  $r = $agent->approvals->require($taskId, $reason, $email);
  if (!$r->isApproved()) {
      return;
  }

  // Now: throws for every other outcome
  $agent->approvals->require($taskId, $reason, $email);

  // Or read the outcome as a value, and redeem before the action
  $r = $agent->approvals->requestAndWait($taskId, $reason, $email);
  if (!$r->isApproved()) {
      return;
  }
  $agent->approvals->redeem($r->token);
  ```

- **Pass `redeem: false` for an approval with more than one use.** Then call `redeem()` right before each run.
- **Catch `LumoAuthValidationError` for a request without a token.** `create()` and `require()` threw `LumoAuthError` before. They also no longer send `meta: null`.

### Agents

- **Catch a missing credential at the first call.** `new LumoAuthAgent()` without a credential no longer throws. It loads a stored enrollment, and without one the first call that needs a token throws `LumoAuthConfigError`. Call `$agent->authenticate()` after the constructor to get the error early.
- **Do not use an agent API key as a token.** `tokenExchange()`, `mcp->getToken()`, `mcp->exchange()`, `requestWorkloadGrant()` and `delegation->exchange()` throw `LumoAuthConfigError` for a value that starts with `agk_`. Enroll the agent, or give it a private key or a client secret.
- **`isBudgetExhausted()` returns `false` only for a clear answer.** LumoAuth must answer `exhausted: false`, or the agent must have no budget policy.
- **Shorten long MCP names.** A tool name and a server ID may have at most 80 bytes of UTF-8 text and no control characters.
- **Validate a `traceparent` yourself if you need to.** `ask()` and `isAllowed()` no longer send an invalid value. They use the next source.

### Requests and tokens

- **Start request paths with `/`.** `$lumo->http()->request('GET', 'orgs/acme-corp/x')` now throws `LumoAuthValidationError`.
- **Pass `auth: false` for a request to another server.** Set the `Authorization` header of that server yourself. A full URL of another origin throws while the request carries the client's credential.
- **Set the base URL to the address that answers.** A redirect, for example from `http://` to `https://`, throws `LumoAuthApiError`. A PSR-18 client that you pass must not follow redirects. The SDK takes care of this for Symfony and Guzzle clients.
- **Pass your own `httpClient` when a request needs more than 30 seconds.**
- **Leave unset values out.** An empty API key, client secret, private key, token, `userId` or `onBehalfOf` throws `LumoAuthValidationError`. An empty environment variable still counts as unset, and so does an empty `api_key` or `client_secret` in the framework configuration.
- **Trim a secret that you read from a file.** A credential with a line break or a character outside ASCII throws `LumoAuthConfigError`.
- **Do not pass `.` or `..` as an ID.** Both throw `LumoAuthValidationError`.
- **Catch an error for a missing token.** `jit->token()`, `pollDeviceToken()` and `pollBackchannelToken()` throw `LumoAuthValidationError` when the answer has no `access_token`.
- **Do not test the class of `getPrevious()` on a `LumoAuthNetworkError`.** It is now a `RuntimeException` with a cleaned message. Read the reason in the message of the error.
- **Create clients in each process.** `serialize()` of `LumoAuth`, `LumoAuthAgent`, `HttpClient`, `ClientAuth`, `SigningKey` or `Signer` throws `LogicException`.
- **Name the secret member when you build JSON.** `json_encode()` and `var_export()` of an answer object, such as `ApprovalResult` or `WorkloadGrant`, leave out its token. `$result->token` works as before, and `serialize()` keeps the value.
- **Update tests that compare all headers.** Requests now have a `traceparent` header.

### Local token verification

- **Check the clocks of DPoP callers.** `AccessTokenVerifier` accepts a proof for 60 seconds, not 300. Pass `proofMaxAge: 300` where clients need the earlier window. A higher value throws `LumoAuthConfigError`. The Laravel and Symfony check always uses 60 seconds.
- **Use a `jti` of 16 to 512 characters in DPoP proofs.** Proofs of the LumoAuth SDKs already do.
- **Check the `typ` of tokens that you make in tests.** Only `at+jwt` and `application/at+jwt` in this exact spelling are accepted.
- **Do not send tokens that are bound to a client certificate.** A token whose `cnf` has no `jkt` is refused with `TOKEN_UNSUPPORTED_BINDING`, because the SDK cannot check the binding.
- **Replace RSA keys below 2048 or above 8192 bits.** The SDK refuses them.
- **Expect a new read of the keys every 10 minutes.** A longer lifetime that you pass counts as 10 minutes.

### Environment names

The agent's variables now start with `LUMOAUTH_`. The earlier names still work when the new name is not set or is empty. If both are set and differ, the SDK uses the new name and writes one line to PHP's error log, without the values.

| Earlier name | Name now |
| :--- | :--- |
| `AGENT_CLIENT_ID` | `LUMOAUTH_AGENT_CLIENT_ID` |
| `AGENT_CLIENT_SECRET` | `LUMOAUTH_AGENT_CLIENT_SECRET` |
| `AGENT_PRIVATE_KEY` | `LUMOAUTH_AGENT_PRIVATE_KEY` |
| `AGENT_KEY_ID` | `LUMOAUTH_AGENT_KEY_ID` |

`LUMO_ORG_ID`, `LUMO_CLIENT_ID` and `LUMO_CLIENT_SECRET` are accepted in the same way for the names with `LUMOAUTH_`.

New names are `LUMOAUTH_AGENT_API_KEY`, `LUMOAUTH_AGENT_PROFILE`, `LUMOAUTH_HOME`, `LUMOAUTH_REPORT_USAGE` and `LUMOAUTH_AGENT_ID`.

---

## Documentation & Tests

- Updated `README.md` and the README of all three packages. New sections describe transaction tokens, Cross App Access and trace context.
- Added 16 test classes. They cover enrollment, approvals, redemption, call digests, receipts, usage tracking, trace context, environment names, request addresses and outage answers, among other things.
- At the tag, the suite has 492 tests (7960 assertions). All pass and none is skipped on PHP 8.5 with PHPUnit 11.5.
- CI pins its GitHub Actions to commit hashes.
- Added the release notes for 2.0.0 (`release-notes/php-v2.0.0.md`).

---

## Commit Log (`php-v2.0.0..php-v3.0.0`)

- `0663556` — `release: lumoauth/*@3.0.0`
- `dcc4763` — `fix(tests): ensure tearDown handles skipped tests correctly`
- `21ecd15` — `feat: add php-http/httplug as a dependency`
- `42abd87` — `feat: Enhance token verification and permission handling`
- `fe6a909` — `feat(security): add LumoAuthAuthenticationFailureHandler for custom failure responses`
- `431fba4` — `Merge branch 'main' of github-lumo:LumoAuth/sdk-php`
- `a87310e` — `release: add release notes for LumoAuth PHP SDK v2.0.0 with updates on Workload Authorization Grant and framework support`
- `3cfc9a3` — `Merge pull request #8 from LumoAuth/release/php-2.0.0`
