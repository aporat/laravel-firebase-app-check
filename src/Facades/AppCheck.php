<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Facades;

use Aporat\FirebaseAppCheck\AppCheckManager;
use Aporat\FirebaseAppCheck\Failure;
use Aporat\FirebaseAppCheck\Projects;
use Aporat\FirebaseAppCheck\Testing\AppCheckFake;
use Aporat\FirebaseAppCheck\Verdict;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Kreait\Firebase\Factory;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * @method static Projects projects()
 * @method static bool hasProject(string $project)
 * @method static Factory project(string $project)
 * @method static AppCheckManager resolveProjectUsing(\Closure $resolver)
 * @method static string|null resolveProject(Request $request)
 * @method static Verdict verify(string $project, string $token)
 * @method static int verifiedTtl(int $exp)
 * @method static void forget(string $project, string $token)
 * @method static AppCheckManager skipWhen(\Closure $callback)
 * @method static bool shouldSkip(Request $request)
 * @method static AppCheckManager rejectUsing(\Closure $callback)
 * @method static Response reject(Request $request, Failure $failure, ?string $message = null)
 * @method static AppCheckManager reportUsing(\Closure $callback)
 * @method static void report(Request $request, Failure $failure, ?string $message = null, ?\Throwable $exception = null)
 *
 * @see AppCheckManager
 *
 * @mixin AppCheckManager
 */
final class AppCheck extends Facade
{
    /**
     * Replace the manager with one that never calls Firebase: every token is
     * accepted unless told otherwise, every project exists, and each
     * verification is recorded for the assertions.
     */
    public static function fake(): AppCheckFake
    {
        $app = self::getFacadeApplication();

        if ($app === null) {
            throw new RuntimeException('The AppCheck facade has no application instance.');
        }

        /** @var AppCheckManager $real */
        $real = $app->make('firebase-app-check');

        $fake = AppCheckFake::from($real);

        $app->instance('firebase-app-check', $fake);
        $app->instance(AppCheckManager::class, $fake);

        self::clearResolvedInstance('firebase-app-check');

        return $fake;
    }

    protected static function getFacadeAccessor(): string
    {
        return 'firebase-app-check';
    }
}
