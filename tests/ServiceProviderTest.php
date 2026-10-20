<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests;

use Aporat\FirebaseAppCheck\AppCheckManager;
use Aporat\FirebaseAppCheck\Auth\IdTokenVerifier;
use Aporat\FirebaseAppCheck\Facades\AppCheck;
use Aporat\FirebaseAppCheck\Http\Middleware\VerifyAppCheckToken;
use Aporat\FirebaseAppCheck\Projects;
use Illuminate\Routing\Router;

final class ServiceProviderTest extends TestCase
{
    public function test_it_binds_the_manager_as_a_singleton(): void
    {
        self::assertTrue($this->app->bound('firebase-app-check'));

        $manager = $this->app->make(AppCheckManager::class);

        self::assertSame($this->app->make('firebase-app-check'), $manager);
        self::assertSame($manager, AppCheck::getFacadeRoot());
        self::assertSame($this->app->make(Projects::class), $manager->projects());
        self::assertSame($this->app->make(IdTokenVerifier::class), $this->app->make(IdTokenVerifier::class));
    }

    public function test_it_merges_the_default_config(): void
    {
        self::assertSame('X-Firebase-AppCheck', config('firebase-app-check.header'));
        self::assertSame(['GET', 'HEAD'], config('firebase-app-check.soft_methods'));
        self::assertSame(3600, config('firebase-app-check.cache.verified_ttl'));
        self::assertSame(60, config('firebase-app-check.cache.failed_ttl'));
        self::assertSame(404, config('firebase-app-check.response.status'));
        self::assertSame(60, config('firebase-app-check.id_tokens.leeway'));
        self::assertFalse(config('firebase-app-check.id_tokens.check_revoked'));
    }

    public function test_it_registers_the_middleware_alias(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        self::assertSame(VerifyAppCheckToken::class, $router->getMiddleware()['firebase-app-check'] ?? null);
    }
}
