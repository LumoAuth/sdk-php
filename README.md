# LumoAuth PHP SDK

Hand-written, framework-native PHP packages for [LumoAuth](https://lumoauth.dev),
built to the same contract as the JS, Python and Go SDKs
([`sdk-contract`](../sdk-contract)): the same resource namespaces, the same
error taxonomy, the same environment variables, byte-compatible AAuth request
signing.

| Package | Composer name | What it is |
|---|---|---|
| [`packages/lumoauth`](packages/lumoauth) | `lumoauth/lumoauth` | Core SDK: `LumoAuth` client with `permissions`, `zanzibar`, `abac`, `agents`, `approvals`, `jit`, `mcp`, `delegation`, `auth`; AAuth RFC 9421 signing; PSR-18 transport |
| [`packages/symfony-bundle`](packages/symfony-bundle) | `lumoauth/symfony-bundle` | Bundle: configuration, autowired `LumoAuth` service, `access_token` handler for the security component |
| [`packages/laravel`](packages/laravel) | `lumoauth/laravel` | Service provider, `LumoAuth` facade, `lumoauth.permission` middleware |

The generated client `lumoauth/api-client` (every REST endpoint, from
`api-clients/php`) stays separate and is reachable as `$lumo->api()`.

```bash
composer require lumoauth/lumoauth            # plain PHP
composer require lumoauth/symfony-bundle      # Symfony 6.4 / 7
composer require lumoauth/laravel             # Laravel 10 / 11 / 12
```

```php
use LumoAuth\LumoAuth;

$lumo = new LumoAuth(apiKey: getenv('LUMOAUTH_API_KEY'), orgId: 'acme-corp');

if ($lumo->permissions->check('document.edit', userId: $userId)) { … }
$allowed  = $lumo->zanzibar->isViewer('document:readme', 'user:bob');
$decision = $lumo->abac->check('document', 'read', 'doc-123');
$verdict  = $lumo->agents->ask('send_email', ['to' => 'cfo@acme.com']);
```

## Development

This repo is a Composer monorepo. The root `composer.json` installs the core
package through a `path` repository and runs its tests; the framework
packages are validated (`composer validate-packages`) and consumed by apps
through their own Packagist mirrors.

```bash
composer install
vendor/bin/phpunit                       # conformance tests skip when ../sdk-contract is absent
python3 ../sdk-contract/scripts/gen-php-routes.py   # regenerate packages/lumoauth/src/Routes.php
```

Publishing follows `playbooks/sdk-publish-packagist.md`: each package
directory is `git subtree split` to `LumoAuth/lumoauth-php`,
`LumoAuth/symfony-bundle` and `LumoAuth/laravel` and tagged there.
