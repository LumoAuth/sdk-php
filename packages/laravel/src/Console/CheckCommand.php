<?php

declare(strict_types=1);

namespace LumoAuth\Laravel\Console;

use Illuminate\Console\Command;
use LumoAuth\Error\LumoAuthError;
use LumoAuth\Resource\AccessTokenCheck;

/**
 * `php artisan lumoauth:check`: checks the configuration of the bearer check before
 * the application serves a request. Run it in the deployment, after the environment
 * is set. It exits with 1 and says what to set when the audience is missing.
 */
final class CheckCommand extends Command
{
    protected $signature = 'lumoauth:check';
    protected $description = 'Check the LumoAuth configuration of the lumoauth.auth middleware and the lumoauth guard';

    public function handle(): int
    {
        try {
            $check = $this->laravel->make(AccessTokenCheck::class);
        } catch (LumoAuthError $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('The bearer check accepts access tokens for ' . $check->audience . '.');
        if ($check->requiredScopes !== []) {
            $this->line('Every request must carry: ' . implode(' ', $check->requiredScopes));
        }

        return self::SUCCESS;
    }
}
