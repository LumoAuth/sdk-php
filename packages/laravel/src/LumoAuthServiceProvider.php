<?php

declare(strict_types=1);

namespace LumoAuth\Laravel;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use LumoAuth\Error\LumoAuthConfigError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Laravel\Auth\LumoAuthUser;
use LumoAuth\Laravel\Console\CheckCommand;
use LumoAuth\Laravel\Http\Middleware\AuthenticateBearerToken;
use LumoAuth\Laravel\Http\Middleware\RequirePermission;
use LumoAuth\Laravel\Http\Middleware\RequirePoppySession;
use LumoAuth\Laravel\Http\VerifiedRequest;
use LumoAuth\LumoAuth;
use LumoAuth\Resource\AccessTokenCheck;
use LumoAuth\Verify\Psr16KeySetStore;
use LumoAuth\Verify\Psr16ReplayCache;

final class LumoAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/lumoauth.php', 'lumoauth');

        $this->app->singleton(LumoAuth::class, static function ($app): LumoAuth {
            $config = $app['config']->get('lumoauth', []);

            return new LumoAuth(
                // `LUMOAUTH_API_KEY=` in .env is an empty text, and means that no key is set. The secret is the same.
                apiKey: ($config['api_key'] ?? null) === '' ? null : $config['api_key'] ?? null,
                baseUrl: $config['url'] ?? null,
                orgId: $config['org_id'] ?? null,
                clientId: $config['client_id'] ?? null,
                clientSecret: ($config['client_secret'] ?? null) === '' ? null : $config['client_secret'] ?? null,
                customDomain: $config['custom_domain'] ?? null,
            );
        });
        $this->app->alias(LumoAuth::class, 'lumoauth');

        // One check per application. It verifies every token locally and keeps the
        // organization's keys and the used DPoP proofs in Laravel's cache, so that every
        // worker shares them. Without an audience it throws LumoAuthConfigError.
        $this->app->singleton(AccessTokenCheck::class, static function ($app): AccessTokenCheck {
            $config = $app['config']->get('lumoauth', []);
            $keys = null;
            $replay = null;
            if ($app->bound('cache')) {
                try {
                    $cache = $app->make('cache')->store();
                    $keys = new Psr16KeySetStore($cache);
                    $replay = new Psr16ReplayCache($cache, static fn (string $key, int $ttl): bool => $cache->add($key, 1, $ttl) === true);
                } catch (\Throwable) {
                    $keys = $replay = null;
                }
            }

            return new AccessTokenCheck(
                $app->make(LumoAuth::class),
                $config['audience'] ?? null,
                keyStore: $keys,
                requiredScopes: $config['required_scopes'] ?? null,
                requireDpop: ($config['require_dpop'] ?? false) === true,
                replayCache: $replay,
                publicOrigin: $config['public_origin'] ?? null,
                resourceMetadata: $config['resource_metadata'] ?? null,
            );
        });

        $this->app->bind(AuthenticateBearerToken::class, static function ($app): AuthenticateBearerToken {
            return new AuthenticateBearerToken(
                $app->make(AccessTokenCheck::class),
                $app->bound('auth') ? $app->make('auth') : null,
                $app->bound('log') ? $app->make('log') : null,
            );
        });

        // The guard `lumoauth` (`auth:lumoauth`, `Auth::guard('lumoauth')`): an access token
        // for this API gives a LumoAuthUser, and every other request gives no user. Prefer the
        // `lumoauth.auth` middleware for an API: it also answers 401, 403 and 503 with the
        // RFC 6750 WWW-Authenticate header.
        $this->callAfterResolving('auth', static function ($auth, $app): void {
            $auth->viaRequest('lumoauth', static function (Request $request) use ($app): ?LumoAuthUser {
                [, $token] = AccessTokenCheck::credential($request->headers->get('Authorization'));
                if ($token === null) {
                    return null;
                }
                // A missing audience is a configuration error: it is thrown, not read as "no user".
                $check = $app->make(AccessTokenCheck::class);
                try {
                    return new LumoAuthUser(VerifiedRequest::claims($check, $request), $token);
                } catch (LumoAuthConfigError $e) {
                    throw $e;
                } catch (LumoAuthError $e) {
                    if ($check->refusal($e)['status'] === 503 && $app->bound('log')) {
                        $app->make('log')->warning('An access token could not be checked: ' . $e->getMessage());
                    }

                    return null;
                }
            });
        });

        // The middleware logs the cause when LumoAuth gave no decision (503 or 502 for the caller).
        $this->app->bind(RequirePermission::class, static function ($app): RequirePermission {
            return new RequirePermission($app->make(LumoAuth::class), null, $app->bound('log') ? $app->make('log') : null);
        });

        $this->app->bind(RequirePoppySession::class, static function ($app): RequirePoppySession {
            return new RequirePoppySession(
                $app->make(LumoAuth::class),
                $app['config']->get('lumoauth.poppy.public_origin'),
                $app->bound('log') ? $app->make('log') : null,
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/lumoauth.php' => $this->app->configPath('lumoauth.php')], 'lumoauth-config');
        // `php artisan lumoauth:check` reports a missing audience before the first request.
        if ($this->app->runningInConsole() && class_exists(\Illuminate\Console\Command::class)) {
            $this->commands([CheckCommand::class]);
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('lumoauth.permission', RequirePermission::class);
        $router->aliasMiddleware('lumoauth.poppy', RequirePoppySession::class);
        $router->aliasMiddleware('lumoauth.auth', AuthenticateBearerToken::class);

        $config = $this->app['config'];
        if ($config->get('auth.guards.lumoauth') === null) {
            $config->set('auth.guards.lumoauth', ['driver' => 'lumoauth']);
        }
    }
}
