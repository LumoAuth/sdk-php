# LumoAuth PHP SDK v1.4.0 (`php-v1.4.0`)

**Release Date:** November 6, 2026  
**Tag:** `php-v1.4.0`

## Packages Updated

| Package | Version |
| :--- | :--- |
| `lumoauth/lumoauth` | `1.4.0` |
| `lumoauth/laravel` | `1.4.0` |
| `lumoauth/symfony-bundle` | `1.4.0` |

---

## Highlights & New Features

### Token and Cost Usage Reporting (`lumoauth/lumoauth`)

LumoAuth does not see an agent's model calls. Agents can now report the tokens and cost of their model calls, so that the token and cost limits of the agent's budget (`max_tokens_per_hour`, `max_tokens_per_day`, `max_cost_per_day_usd`, `max_cost_per_month_usd`) count real usage.

- Added `Agents::reportUsage(int $tokens = 0, float $costUsd = 0.0)` (`packages/lumoauth/src/Resource/Agents.php`). It sends `{"tokens", "cost_usd"}` to `POST /orgs/{orgId}/api/v1/agents/me/usage`, registered as the new `Routes::AGENTS_REPORT_USAGE` route (`agents.reportUsage`) in `packages/lumoauth/src/Routes.php`.
- The SDK checks the report before it sends a request. It throws `LumoAuthValidationError` in these cases:
  - `$tokens` is negative.
  - `$costUsd` is negative, `NAN` or infinite.
  - Both values are zero.
- The result is an array with two keys:
  - `recorded`: the tokens and cost that the server added (`['tokens' => int, 'cost_usd' => float]`).
  - `budget`: the agent's budget after the report, in the same shape as `budget()`. `$result['budget']['exhausted']` is `true` when the next metered call (Ask API call, token request or JIT request) gets HTTP 429.
- A report is not a metered call. The server accepts it even when the budget is spent.
- Only agent credentials can report usage. Every `LumoAuth` client has `$lumo->agents->reportUsage()`, but the server answers other tokens and portal test tokens with 403.
- The server limits how often each agent can report (429 `rate_limited`). If your agent calls models often, send fewer, larger reports.

```php
$response = $llm->chat($messages);

$report = $agent->agents->reportUsage(
    tokens: $response->usage->totalTokens,
    costUsd: 0.0042,
);

if ($report['budget']['exhausted'] ?? false) {
    // The next Ask API call, token request or JIT request gets 429.
    throw new \RuntimeException('Budget spent');
}
```

---

## Upgrade Notes

- **`lumoauth/laravel` and `lumoauth/symfony-bundle` have no code changes in this release.** They still require `lumoauth/lumoauth` `^1.0`. If you install the SDK through one of them, `composer update lumoauth/laravel` or `composer update lumoauth/symfony-bundle` alone does not update `lumoauth/lumoauth`. To get `reportUsage()`, run `composer update lumoauth/lumoauth`, or add `--with-dependencies`.
- No breaking changes and no dependency changes in this release.

---

## Documentation & Tests

- Documented `reportUsage()` in the root `README.md` and in the `agents` row of the resource table in `packages/lumoauth/README.md`.
- Added `testAgentsReportUsage` to `packages/lumoauth/tests/ResourcesTest.php`. It covers the request method, path and body, the returned budget, and validation before any request.
- Bumped `LumoAuth::VERSION` in `packages/lumoauth/src/LumoAuth.php` to `'1.4.0'`.

---

## Commit Log (`php-v1.3.0..php-v1.4.0`)

- `5c65591` — `release: lumoauth/*@1.4.0`
- `26395ee` — `feat: add reportUsage method to Agents and update routes and documentation`
- `62763f5` — `Add release notes for LumoAuth PHP SDK v1.3.0 with version updates and improvements`
