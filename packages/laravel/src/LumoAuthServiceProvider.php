<?php

declare(strict_types=1);

namespace LumoAuth\Laravel;

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use LumoAuth\Laravel\Http\Middleware\RequirePermission;
use LumoAuth\Laravel\Http\Middleware\RequirePoppySession;
use LumoAuth\LumoAuth;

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

        $this->app->bind(RequirePoppySession::class, static function ($app): RequirePoppySession {
            return new RequirePoppySession($app->make(LumoAuth::class), $app['config']->get('lumoauth.poppy.public_origin'));
        });
    }

    public function boot(): void
    {
        $this->publishes([__DIR__ . '/../config/lumoauth.php' => $this->app->configPath('lumoauth.php')], 'lumoauth-config');

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('lumoauth.permission', RequirePermission::class);
        $router->aliasMiddleware('lumoauth.poppy', RequirePoppySession::class);
    }
}
