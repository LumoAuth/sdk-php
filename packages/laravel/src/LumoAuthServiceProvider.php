<?php

declare(strict_types=1);

namespace LumoAuth\Laravel;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use LumoAuth\Error\LumoAuthAuthenticationError;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Laravel\Auth\LumoAuthUser;
use LumoAuth\Laravel\Http\Middleware\AuthenticateBearerToken;
use LumoAuth\Laravel\Http\Middleware\RequirePermission;
use LumoAuth\Laravel\Http\Middleware\RequirePoppySession;
use LumoAuth\LumoAuth;
use LumoAuth\Error\LumoAuthTokenError;
use LumoAuth\Resource\AccessTokenCheck;
use LumoAuth\Verify\DpopRequest;
use LumoAuth\Verify\Psr16KeySetStore;

final class LumoAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/lumoauth.php', 'lumoauth');

        $this->app->singleton(LumoAuth::class, static function ($app): LumoAuth {
            $config = $app['config']->get('lumoauth', []);

            return new LumoAuth(
                apiKey: $config['api_key'] ?? null,
                baseUrl: $config['url'] ?? null,
                orgId: $config['org_id'] ?? null,
                clientId: $config['client_id'] ?? null,
                clientSecret: $config['client_secret'] ?? null,
                customDomain: $config['custom_domain'] ?? null,
            );
        });
        $this->app->alias(LumoAuth::class, 'lumoauth');

        // One check per application: with an audience it verifies tokens locally and keeps
        // the organization's keys in Laravel's cache, so a worker does not fetch them per request.
        $this->app->singleton(AccessTokenCheck::class, static function ($app): AccessTokenCheck {
            $store = null;
            if ($app->bound('cache')) {
                try {
                    $store = new Psr16KeySetStore($app->make('cache')->store());
                } catch (\Throwable) {
                    $store = null;
                }
            }

            return new AccessTokenCheck($app->make(LumoAuth::class), $app['config']->get('lumoauth.audience'), keyStore: $store);
        });

        $this->app->bind(AuthenticateBearerToken::class, static function ($app): AuthenticateBearerToken {
            return new AuthenticateBearerToken(
                $app->make(LumoAuth::class),
                $app['config']->get('lumoauth.audience'),
                $app->bound('auth') ? $app->make('auth') : null,
                $app->bound('log') ? $app->make('log') : null,
                $app->make(AccessTokenCheck::class),
            );
        });

        // The guard `lumoauth` (`auth:lumoauth`, `Auth::guard('lumoauth')`): a bearer token
        // that LumoAuth accepts gives a LumoAuthUser. Prefer the `lumoauth.auth` middleware
        // for an API: it also answers 401 with the RFC 6750 WWW-Authenticate header.
        $this->callAfterResolving('auth', static function ($auth, $app): void {
            $auth->viaRequest('lumoauth', static function (Request $request) use ($app): ?LumoAuthUser {
                [$scheme, $token] = AuthenticateBearerToken::credential($request);
                if ($token === null) {
                    return null;
                }
                $check = $app->make(AccessTokenCheck::class);
                try {
                    $dpop = $check->verifiesLocally() ? new DpopRequest($request->getMethod(), $request->fullUrl(), $request->headers->get('DPoP'), $scheme) : null;

                    return new LumoAuthUser($check->check($token, $dpop));
                } catch (LumoAuthAuthenticationError) {
                    return null;
                } catch (LumoAuthTokenError $e) {
                    if ($e->errorCode === 'TOKEN_KEYS_UNAVAILABLE' && $app->bound('log')) {
                        $app->make('log')->warning('A bearer access token could not be checked: ' . $e->getMessage());
                    }

                    return null;
                } catch (LumoAuthError $e) {
                    if ($app->bound('log')) {
                        $app->make('log')->warning('A bearer access token could not be checked: ' . $e->getMessage());
                    }

                    return null;
                }
            });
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
