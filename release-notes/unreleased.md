# LumoAuth PHP SDK: unreleased changes

These changes are in the repository and not yet in a published version. They move
into the notes of the next release.

## Changes since version 3.0.0

The sections after this one are part of version 3.0.0.

- **Approvals: the default wait lasts longer than the request stays open.** This holds for `require()`, `requestAndWait()` and `wait()`. The wait is
  now the `expires_in` of the request plus 5 seconds, and 125 seconds without one. Without
  `expires_in` it was 90 seconds, so an approval in the last 30 seconds of a default request was never read. A time
  that you set yourself does not change.
- **`AAuth\Signer` covers the query string.** The signature of a request whose URL has a query left out
  `@query`, and a server that follows the AAuth profile refused it. The signature of a URL without
  a query is the same as before.
- **JIT, documentation:** the calls that list pending requests and evaluate a task are calls of a
  reviewer. LumoAuth answers `401` to the credential of an agent. The evaluation does not close
  the task, and LumoAuth does not read `result` and `notes`.
- **`LICENSE` files.** The repository and each of the three packages now hold the text of the MIT
  License, the license that each `composer.json` names. The license did not change.

## Breaking changes

The next release is a major version. Each change has one migration line.

- **`approvals->require()` returns only for an approval.** A denial throws
  `LumoAuthApprovalDeniedError`. An expired request, and a wait that ends before the person
  answers, throw `LumoAuthApprovalTimeoutError`. An answer with another status throws
  `LumoAuthApprovalDeniedError`. Both errors carry the last result as `$e->approval`.
  Before: `$r = $approvals->require(...); if (!$r->isApproved()) { return; }`
  Now: `$approvals->require(...);` and the next line runs only after an approval. To read the
  outcome as a value, call `$r = $approvals->requestAndWait(...)` and test `$r->isApproved()`.
- **`approvals->require()` redeems one use before it returns.** After the approval it asks
  LumoAuth to count one use, and `$result->redemption` holds the answer. A refused or
  failed redemption throws, and the action does not run.
  Before: `require()` returned after the approval, and LumoAuth counted no use.
  Now: `require()` alone is enough for an approval with one use. Pass `redeem: false` for
  an approval with more than one use, and call `redeem()` right before each run.
- **The yes/no helpers read only the boolean `true` as "allowed".** `agents->isAllowed()`,
  `permissions->check()`, `checkAny()`, `checkAll()`, `zanzibar->check()` and
  `abac->isAllowed()` return `false` for an answer without `allowed`, and for a value of
  another type. The Symfony permission voter and the Laravel `lumoauth.permission`
  middleware follow the same rule.
  Before: an answer such as `{"allowed": "yes"}` or `{"allowed": 1}` counted as allowed.
  Now: it counts as denied. No change is needed in code that uses the helpers.
- **A token answer without `access_token` is an error.** `jit->token()`, `pollDeviceToken()`
  and `pollBackchannelToken()` throw `LumoAuthValidationError` for a `200` answer that holds
  no access token.
  Before: the call returned an array without `access_token`.
  Now: no change is needed, unless your code tested for the missing token. Catch the error there.
- **`approvals->create()` and `require()` send `meta` only when you pass it.** They also
  throw `LumoAuthValidationError`, not `LumoAuthError`, when LumoAuth creates a request
  without a token.
  Before: the request body held `"meta": null`.
  Now: the member is absent. No change is needed in application code.
- **The Symfony access token handler and the Laravel `lumoauth.auth` middleware need an
  audience.** Without `lumoauth.audience` (default: `LUMOAUTH_AUDIENCE`) they throw
  `LumoAuthConfigError` when the framework creates them. They no longer ask the UserInfo
  endpoint, which accepts a token that was issued for another API. Every token is verified
  locally, and its `aud` must contain the audience.
  Before: without an audience, any valid access token of the organization was accepted.
  Now: set `LUMOAUTH_AUDIENCE` to the Resource URI of your API, and set the access token
  format of the clients' application to JWT. Clients must ask for the token with that
  `resource`.
- **The user of a bearer request holds the verified claims of the token, not the UserInfo
  profile.** `LumoAuthUser::claims()` (Laravel), `getClaims()` (Symfony) and the attributes
  of the Symfony user badge no longer contain `email`, `name` or other profile claims.
  Before: `$request->user()->email` returned the address from UserInfo.
  Now: call `$lumo->auth->userinfo($user->token())` where your API needs the profile.
- **A refused access token gets one answer.** The 401 of both packages says
  `error="invalid_token"` and "The access token is not accepted." for every failed check.
  Before: the answer said "The access token is for another API." or "The access token has
  expired.", and a DPoP refusal used the code `invalid_dpop_proof`.
  Now: read the cause in the log (Laravel: debug level). Clients get no detail.
- **The bearer check accepts a DPoP proof for 60 seconds.** The check of the framework
  packages refuses a proof that is older than 60 seconds. It accepts the `typ` values
  `at+jwt` and `application/at+jwt` in exactly this spelling, and no other value.
  `AccessTokenVerifier` compares `typ` in the same way: it accepted other letter cases
  such as `AT+JWT` before.
  Before: a proof was accepted for 300 seconds.
  Now: clients create one proof per request, as RFC 9449 says.
- **`AccessTokenVerifier` accepts a DPoP proof for 60 seconds by default.** The `iat` of a
  proof may be 60 seconds old and 60 seconds ahead of the clock. `proofMaxAge` raises the
  allowed age up to 300 seconds, and a value above 300 or below 1 throws
  `LumoAuthConfigError`. A larger `clockSkew` no longer widens the window of the proof.
  Before: `new AccessTokenVerifier(...)` accepted a proof that was 300 seconds old, and
  `proofMaxAge: 900` was accepted.
  Now: pass `proofMaxAge: 300` where clients need the earlier window.
- **The `jti` of a DPoP proof has 16 to 512 characters.** The verifier and the bearer
  check of both framework packages refuse a shorter value, a longer value and a value
  that is not a string. A used `jti` is remembered for the allowed age and 60 seconds more.
  Before: every `jti` that was not empty was accepted.
  Now: no change is needed for proofs of a LumoAuth SDK, whose `jti` has 32 characters.
- **Two answers with status 429 have their own error class.** The body code
  `limit_exceeded` throws `LumoAuthLimitExceededError` (`$limit`, `limitId()`), and
  `too_many_pending_approvals` throws `LumoAuthTooManyPendingApprovalsError` (`$scope`,
  `$maxPending`, `$pending`). Both extend `LumoAuthRateLimitError`. `$retryAfter` is the
  `retry_after` of the body, or else the `Retry-After` header.
  Before: both answers threw `LumoAuthRateLimitError`.
  Now: a `catch` for `LumoAuthRateLimitError` still works. Catch the new classes where
  your code needs the limit or the number of pending requests.
- **An MCP server ID and a tool name have at most 80 bytes of UTF-8 text.**
  `mcp->authorizeTool()` and `authorizeMcpTool()` count bytes, as LumoAuth does, and they
  apply the limit to the server ID too.
  A value with a control character, such as a line feed or a tab, is refused too.
  Before: a tool name of 80 characters with letters outside ASCII was sent, and LumoAuth
  refused it. A server ID had no length check.
  Now: such a value throws `LumoAuthValidationError` before any request.
- **A permission guard answers 503 or 502 when LumoAuth gave no decision.** The Symfony
  permission voter and the Laravel `lumoauth.permission` middleware let a request pass
  only for an answer that says `allowed: true`. When LumoAuth cannot answer (no
  connection, a timeout, a status 5xx or 429), the caller gets 503
  `temporarily_unavailable`. When LumoAuth refuses the API key or the request, or its
  answer holds no decision, the caller gets 502 `server_error`. Both answers carry
  `Cache-Control: no-store` and a fixed text, and the cause goes to the log at warning
  level.
  Before, Symfony: the caller got 403 for an outage and for a refused API key, as if the
  person lacked the permission.
  Before, Laravel: the error left the middleware, and Laravel answered 500. An answer
  without `allowed` was a 403.
  Now: 403 means that LumoAuth denied the person, or does not know the person. Clients
  may try again after a 503. A 502 means that the application must be repaired, for
  example an API key without the `authz:check` scope. In Symfony the new
  `LumoAuthUpstreamFailureListener` writes the answer, and the bundle registers it with
  the voter. In Laravel the middleware throws `UpstreamFailureException`. A
  configuration error of the SDK is thrown, and the voter no longer reads it as a denial.
- **`lumoauth.permission` without a permission name is an error.** The Laravel middleware
  throws `LumoAuthConfigError`, and Laravel answers 500.
  Before: `->middleware('lumoauth.permission')` let every signed-in user pass.
  Now: name the permission, for example `lumoauth.permission:document.edit`.
- **`AccessTokenCheck`, `AuthenticateBearerToken` and the Symfony `LumoAuthUser` have new
  constructors.** `AccessTokenCheck::verifiesLocally()`, `refusalText()` and `audienceOf()`
  are removed. `AuthenticateBearerToken` takes the check, not the client and the audience.
  Before: `new AuthenticateBearerToken($lumo, $audience)`.
  Now: resolve the middleware and `AccessTokenCheck` from the container. For your own
  framework, call `(new AccessTokenCheck($lumo, $audience))->authenticate(...)`.
- **Every request to LumoAuth carries a `traceparent` header.**
  Before: an HTTP mock that compared all headers received none.
  Now: the mock receives one more header. Compare the headers that you set.
- **An invalid per-call `traceparent` is not sent.** `agents->ask()` and `isAllowed()` used
  to send the value unchanged. They now send the value of the next source, or start a trace.
  Before: `ask($action, $context, 'bad')` sent `traceparent: bad`.
  Now: check a value with `TraceContext::isValidTraceparent($value)` when you need to know.
- **The client sends its credential only to its own origin.** A request with a full URL
  of another origin throws `LumoAuthValidationError` while it carries the credential. The
  address of a request must be a path with a leading `/`, or a full `http(s)` URL.
  Before: `$lumo->http()->request('GET', 'https://rs.example/x')` sent the API key or the
  token to that server, and `request('GET', 'orgs/acme-corp/x')` was joined to the base URL.
  Now: write the path with a leading `/`. For another server, pass `auth: false` and set
  the `Authorization` header of that server yourself.
- **The SDK follows no redirect.** The Symfony HTTP client that the SDK discovers is set
  up to follow none, and a 3xx answer throws `LumoAuthApiError`.
  Before: a discovered Symfony client followed a redirect, and the `X-API-Key` header went
  with it.
  Now: configure the address that answers without a redirect. A PSR-18 client that you pass
  yourself must not follow redirects, unless it is a Symfony or Guzzle client: the SDK
  sends its requests through these without redirects.
- **`new LumoAuthAgent()` without a credential does not throw.** It loads the stored
  enrollment of the machine. Without one, the first call that needs a token throws
  `LumoAuthConfigError`.
  Before: `new LumoAuthAgent()` threw `LumoAuthConfigError` when no credential was set.
  Now: call `$agent->authenticate()` right after the constructor where your code relied
  on the early error.
- **The agent's environment names start with `LUMOAUTH_`.** The names are
  `LUMOAUTH_AGENT_CLIENT_ID`, `LUMOAUTH_AGENT_CLIENT_SECRET`, `LUMOAUTH_AGENT_PRIVATE_KEY`
  and `LUMOAUTH_AGENT_KEY_ID`. The earlier names `AGENT_CLIENT_ID`, `AGENT_CLIENT_SECRET`,
  `AGENT_PRIVATE_KEY` and `AGENT_KEY_ID` are read when the standard name is unset or empty.
  `LUMO_ORG_ID`, `LUMO_CLIENT_ID` and `LUMO_CLIENT_SECRET` are read in the same way for
  `LUMOAUTH_ORG_ID`, `LUMOAUTH_CLIENT_ID` and `LUMOAUTH_CLIENT_SECRET`.
  Before: `AGENT_CLIENT_SECRET=…`
  Now: `LUMOAUTH_AGENT_CLIENT_SECRET=…`. When both names are set, the standard name wins.
  When their values differ, PHP's error log gets one line for each process or web request.
  It gives the two names and never a value.
- **`isBudgetExhausted()` is false only for a clear answer.** It returns `false` when
  LumoAuth answers with `exhausted` as the boolean `false`, or when the agent has no budget
  policy. Every other answer is `true`.
  Before: an answer without `exhausted` counted as "there is budget".
  Now: no change is needed in code that stops on `true`.
- **An agent API key is never a subject token or an actor token.** `tokenExchange()`,
  `mcp->getToken()`, `mcp->exchange()`, `requestWorkloadGrant()` and
  `delegation->exchange()` throw `LumoAuthConfigError` for a value that starts with `agk_`.
  The HTTP layer checks a second time. It refuses such a value as the `subject_token`, the
  `actor_token` or the `assertion` of any form, and in `Authorization`, `X-API-Key` or a
  form on a request to another server.
  Before: a client with `tokenProvider: fn () => 'agk_…'` sent the key in the form of the
  token request.
  Now: give the agent a private key or a client secret for these calls, or enroll it.
- **The debug form of `LumoAuthAgent` holds no secret.** `print_r($agent)` and
  `var_dump($agent)` show the client ID and the kind of the credential. They show no
  client secret, key or token, and `serialize($agent)` throws `LogicException`.
  Before: `print_r($agent)` printed the client secret.
  Now: no change is needed, unless a test compared the printed form.
- **The Symfony permission voter asks only about a LumoAuth user ID.** It reads the `sub`
  claim of a `LumoAuthUser`. For a user of another class it denies the permission and does
  not ask LumoAuth.
  Before: the voter sent the user identifier of any Symfony user as the LumoAuth user ID.
  Now: when your application has its own user class, set `lumoauth.subject_resolver` to a
  service that implements `LumoAuthSubjectResolverInterface`.
- **An empty credential or subject is an error.** An API key, a client secret, a private
  key, a token, a `userId` or an `onBehalfOf` that is an empty string throws
  `LumoAuthValidationError`. The same is true for a token provider that returns an empty
  string.
  Before: the SDK used the default instead, for example the organization API key or the
  owner of the credential.
  Now: leave the argument out, or pass `null`, to get the default. An empty environment
  variable, and an empty `api_key` or `client_secret` in Symfony and Laravel, still count
  as unset.
- **A credential with a line break or a character outside ASCII is refused.** The client
  throws `LumoAuthConfigError`, and the message does not show the value.
  Before: the HTTP client threw an error that could show the value.
  Now: remove the character, for example with `trim(file_get_contents($file))`.
- **A network error holds no secret.** The message of `LumoAuthNetworkError` names the
  method, the origin and the route, such as `/approvals/{token}/status`, and leaves the
  query out. `getPrevious()` returns a `RuntimeException` with the class name and the
  cleaned message of the HTTP client's exception.
  Before: the message contained the full URL, and `getPrevious()` returned the exception of
  the HTTP client with the request and its credential headers.
  Now: read the reason in the message. Do not test the class of `getPrevious()`.
- **The secret members of an answer object are read through `__get()`.** This is the token,
  grant, assertion, code or `raw` member of `ApprovalResult`, `TransactionToken`,
  `WorkloadGrant`, `IdentityAssertion`, `UserAuthorization`, `DeviceAuthorization`,
  `BackchannelAuthorization`, `PushedAuthorizationRequest` and `DpopRequest`.
  Before: `var_export()`, `json_encode()`, `dump()` and reflection showed these members.
  Now: `$result->token` works as before, and `serialize()` keeps the value for a session. To
  put a value into JSON, name the member in your own array.
- **A path value that is `.` or `..` is an error.** An ID with this value throws
  `LumoAuthValidationError`, which names the parameter.
  Before: the request could go to another address of the API.
  Now: no change is needed for IDs from LumoAuth.
- **A token with another binding is refused.** The verifiers and the bearer check refuse a
  token whose `cnf` claim has no `jkt`, with the code `TOKEN_UNSUPPORTED_BINDING`.
  Before: such a token was accepted as a bearer token.
  Now: issue DPoP-bound tokens or bearer tokens for an API that uses the SDK.
- **The files of an enrollment must be private.** The directory needs mode `0700` and the
  JSON file mode `0600`, and both must belong to the user that runs the agent.
  Before: only the key file was checked.
  Now: run the `chmod` command that the error message shows.
- **A Symfony session with a LumoAuth user ends with the access token.**
  `LumoAuthUserProvider::refreshUser()` throws `UserNotFoundException` after `exp`.
  Before: the user stayed signed in for as long as the session.
  Now: use `stateless: true` for an API, or send the user through sign-in again.
- **The discovered HTTP client has a time limit.** A request ends after 30 seconds. An
  answer may have 32 MiB, and a discovery document or key set 1 MiB.
  Before: there was no limit of the SDK.
  Now: pass your own `httpClient` when a request needs more time.
- **The signing keys are kept for at most 10 minutes.** When LumoAuth cannot be reached,
  the last keys are used until they are one hour old. An RSA key must have 2048 to 8192
  bits.
  Before: a longer lifetime was accepted, and an expired key set was never used.
  Now: no change is needed. A longer lifetime that you pass counts as 10 minutes.
- **Objects that hold a credential cannot be serialized.** `serialize()` of `LumoAuth`,
  `HttpClient`, `ClientAuth`, `SigningKey` or `Signer` throws `LogicException`.
  Before: the text contained the credential.
  Now: create the client in each process from its configuration.

## Approvals

- **`requestAndWait()`** takes the arguments of `require()` and returns the outcome as an
  `ApprovalResult`: `approved`, `denied`, `expired`, or `pending` when the wait ended first.
- **Approval by the agent's owner.** `onBehalfOf` is optional. Without it LumoAuth asks the
  user who is set as the agent's owner. The result has `delivery` and `approvalUrl`, and
  the new `onCreated` argument gives your code the answer of the first step, so that the
  agent can show the link while it waits.
- **`authorizationDetails` and `expiresIn`** on `create()`, `require()` and
  `requestAndWait()`. `authorizationDetails` is one object that states the action as facts,
  and the SDK sends it unchanged. `expiresIn` is the number of seconds that the request
  stays open. `require()` then waits that long.
- **`approvals->redeem($token, callSha256:, amount:, currency:, call:)`** records one use
  of an approval right before the action. It returns an `ApprovalRedemption` only when
  LumoAuth answered 200 and confirmed the use, and it throws otherwise. The SDK never
  repeats the call.
- **Bind an approval to one exact call.** `require()` and `requestAndWait()` take `call`,
  the name and the arguments of the tool call. The SDK computes the digest and sends it
  as `authorization_details.call_sha256`, and `require()` redeems the use with the same
  digest. The result has `callSha256` and `redemption`. The name of a call has 1 to 128
  characters, and the SDK never shortens a name.
- **`LumoAuth\CallDigest`.** `CallDigest::of($name, $arguments)` returns the digest of a
  call: the SHA-256 hash of the RFC 8785 form of the name and the arguments, as LumoAuth
  and every LumoAuth SDK compute it. `canonical()` returns the text that is hashed. Decode
  arguments that arrive as JSON text with `json_decode($json)`, so that `{}` stays an
  object. `ToolCallReceipt::argumentsSha256()` uses the same canonical form.
- **`jit->redeem()`** counts one use of a JIT grant before the action. With `token:` the
  JIT token is the credential, and the request carries nothing of your client. With
  `grantId:` the agent's own credential is used, also for an agent with an API key. It
  returns a `JitRedemption` only when LumoAuth answered 200 and confirmed the use. The
  SDK sends one request and never repeats it.
- A status result has `maxUses`, `usesRemaining` and `redeemableUntil`.

## The generated client

- **`$lumo->apiClient(AdminUsersApi::class)`** returns an API object of the generated
  client with the base URL and the credential of this client. It follows no redirect.
  Use it in place of `new AdminUsersApi(null, $lumo->api())`, which follows redirects with
  earlier versions of `lumoauth/api-client`.
- **`api()` reads the token provider at every call** and returns a new object. Before, a
  worker that served several users kept the token of the first user. Create a new API
  object for each request.

## Bearer tokens in Symfony and Laravel

- **`lumoauth.auth` on a group and on a route.** Laravel accepts a DPoP request that passes
  the middleware twice. Before, the second pass refused the proof as already used.
- **`$request->user('admin')`** returns the user of the guard `admin` in a Laravel route
  with `lumoauth.auth`. Before, it returned the user of the access token.
- **Debug output holds no credential.** `var_dump()`, `dump()` and `dd()` of the client,
  the agent, `ClientAuth`, a private key, the user and the answer objects show no secret and
  no token. The methods that return an array, such as `exchangeCode()`, `tokenExchange()`
  and `mcp->getToken()`, return the token answer as it is: do not dump or log that array.
- **Scopes.** `required_scopes` lists the scopes that every request must carry. Laravel
  routes add their own with `lumoauth.auth:orders:write`. A missing scope gets 403 with
  `error="insufficient_scope"`.
- **`require_dpop`** refuses every token that is not DPoP-bound. **`public_origin`** names
  the public origin of an API behind a proxy, for the address in a DPoP proof.
- **`resource_metadata`** names the address where your API serves its protected resource
  metadata (RFC 9728). Every 401 of the Laravel middleware, of the Symfony entry point
  and of the Symfony failure handler then carries `resource_metadata="<address>"`. In the
  core it is the `resourceMetadata` argument of `AccessTokenCheck` and of
  `AccessTokenCheck::challenge()`.
- **Used DPoP proofs are kept in the framework's cache** (`cache.app`, Laravel's cache), so
  every PHP process refuses a proof that another process has seen. New classes
  `Psr6ReplayCache` and `Psr16ReplayCache`.
- **The user** has `scopes()`, `hasScope()`, `clientId()`, `isAgent()`, `agentId()`,
  `act()`, `tokenRoles()`, `capabilities()`, `authorizationDetails()`, `isDpopBound()` and
  `token()`. The raw token is left out of debug output and serialization.
- **Symfony:** `LumoAuthAccessTokenExtractor` reads `Authorization: Bearer` and
  `Authorization: DPoP`. `LumoAuthAuthenticationFailureHandler` answers with the `DPoP`
  scheme and with 403 for a missing scope.
- **Laravel:** `php artisan lumoauth:check` reports a missing audience before the first
  request.
- **`LumoAuth\Http\UpstreamFailure`** holds the rule for your own guard. `fromError($e)`
  turns an error of a check into the status, the headers and the fixed body for the
  caller, and `reason()` is the line for your log.
- **No answer of a check is kept.** Every permission, relation, attribute and Ask check
  is one request to LumoAuth, in the core client, in the Symfony voter and in the Laravel
  middleware. A permission that was revoked stops working at the next check.

## Agents

- **Enrollment by code.** `LumoAuthAgent::enroll(capabilities: [...])` makes a key on the
  machine, prints a link and a code, and waits until a person approves the agent in the
  portal. It stores the enrollment under `~/.lumoauth` (or `LUMOAUTH_HOME`), with the
  private key in a file of mode `0600`. `new LumoAuthAgent()` loads it and makes no
  request for it. Run `enroll()` from the command line as the user that runs the agent,
  and keep the store outside the web root. `agents->startEnrollment()` and
  `agents->pollEnrollment()` make the two requests separately. New classes in
  `LumoAuth\Enrollment`: `EnrollmentStore`, `StoredEnrollment`, `EnrollmentStart` and
  `EnrollmentPoll`.
- **Agent API key.** `new LumoAuthAgent(apiKey: 'agk_…')`, or `LUMOAUTH_AGENT_API_KEY`.
  The key is the credential of every request, and the agent requests no token. The key
  goes only to LumoAuth. `accessToken()`, `getMcpToken()`, `requestWorkloadGrant()`,
  `requestTransactionToken()` and `dpopHeaders()` throw `LumoAuthConfigError` for such an
  agent, and an API key cannot be combined with `dpop`. A key starts with `agk_` and has
  only printable ASCII characters without a space. Another value throws
  `LumoAuthConfigError` when the client is created, and the message never shows the value.
- **Usage tracking.** `$agent->trackUsage($modelAnswer)` adds up token and cost numbers
  and reports the total to LumoAuth. It is off until you pass `reportUsage: true` or set
  `LUMOAUTH_REPORT_USAGE=1`. `flushUsage()` sends the total at once, and `close()` does
  the same at the end of a process. New class `LumoAuth\UsageTracker`.
- **Tool-call receipts.** `$agent->reportToolCalls($receipts)` and
  `agents->reportToolCalls($receipts)` send one audit entry per tool call. New class
  `LumoAuth\Resource\ToolCallReceipt` with twelve fields, among them `actionId`, `taskId`
  and `traceparent`. `ToolCallReceipt::argumentsSha256()` computes the digest of the
  arguments. A receipt never holds arguments or results.
- **A user's approval of one action.** `startUserAuthorization()`,
  `pollUserAuthorization()` and `requireUserAuthorization()` ask a user on the user's own
  device, and they return a token for that one action. New class
  `LumoAuth\OAuth\UserAuthorization`.
- **Task chains.** `jit->createTask(parentTaskId: …)` records a task below the task of
  the agent that handed the work over.
- `agents->attest()` reads `LUMOAUTH_AGENT_ID` when you pass no agent ID.

## Tokens

- **Transaction tokens.** `auth->requestTransactionToken($incomingToken, purpose:, scopes:)`
  and `$agent->requestTransactionToken(...)` return a `TransactionToken` for the services
  behind an entry service. `LumoAuth\Verify\TransactionTokenVerifier` checks such a token
  locally and returns `TransactionTokenClaims`.
- **Cross App Access.** `auth->requestIdentityAssertion($idToken, $audience)` returns an
  `IdentityAssertion` (ID-JAG), and `auth->redeemIdentityAssertion($assertion)` presents
  it for an access token.
- `ClientAuth::privateKeyJwt()` takes an `audience` for the client assertion.

## Trace context

- `LumoAuth` and `LumoAuthAgent` take `traceparentProvider`, a function that returns the
  W3C `traceparent` of your own trace. Without it the SDK reads the current span of
  OpenTelemetry when `open-telemetry/api` is installed, and it starts a trace otherwise.
  The package is optional and is listed under `suggest`.
- One call of the SDK uses one trace ID for all its requests.
- New class `LumoAuth\TraceContext` with `newTraceparent()`, `isValidTraceparent()` and
  `traceIdOf()`.

## Environment names

- New class `LumoAuth\Env`. `Env::get($name)` reads the standard name first and then the
  earlier names of the same value. The SDK reads the environment only through it.
- New names: `LUMOAUTH_AGENT_API_KEY`, `LUMOAUTH_AGENT_PROFILE`, `LUMOAUTH_HOME`,
  `LUMOAUTH_REPORT_USAGE`, `LUMOAUTH_AGENT_ID` and `LUMOAUTH_AUDIENCE`.
