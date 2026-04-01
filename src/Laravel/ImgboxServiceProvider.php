<?php

declare(strict_types=1);

namespace Imgbox\Laravel;

use Illuminate\Support\ServiceProvider;
use Imgbox\Client;

final class ImgboxServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../../config/imgbox.php', 'imgbox');

        $this->app->singleton(Client::class, function ($app): Client {
            /** @var \Illuminate\Contracts\Config\Repository $config */
            $config = $app['config'];

            return new Client(
                null,
                (bool) $config->get('imgbox.logger', false)
            );
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/imgbox.php' => config_path('imgbox.php'),
            ], 'imgbox-config');
        }
    }
}
