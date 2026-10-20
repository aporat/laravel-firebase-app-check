<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck;

use Aporat\FirebaseAppCheck\Auth\IdTokenVerifier;
use Aporat\FirebaseAppCheck\Http\Middleware\VerifyAppCheckToken;
use Illuminate\Contracts\Container\Container;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

class FirebaseAppCheckServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/firebase-app-check.php', 'firebase-app-check');

        $this->app->singleton(Projects::class, fn (Container $app): Projects => new Projects(
            $app->make('config'),
            $app->make('cache'),
        ));

        $this->app->singleton('firebase-app-check', fn (Container $app): AppCheckManager => new AppCheckManager(
            $app->make(Projects::class),
            $app->make('config'),
            $app->make('cache'),
            $app->make(LoggerInterface::class),
        ));
        $this->app->alias('firebase-app-check', AppCheckManager::class);

        $this->app->singleton(IdTokenVerifier::class, fn (Container $app): IdTokenVerifier => new IdTokenVerifier(
            $app->make(Projects::class),
            $app->make('config'),
        ));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/firebase-app-check.php' => $this->app->configPath('firebase-app-check.php'),
        ], 'config');

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('firebase-app-check', VerifyAppCheckToken::class);
    }
}
