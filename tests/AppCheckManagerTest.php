<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests;

use Aporat\FirebaseAppCheck\AppCheckManager;
use Aporat\FirebaseAppCheck\Failure;
use Aporat\FirebaseAppCheck\Outcome;
use Aporat\FirebaseAppCheck\Projects;
use Firebase\JWT\ExpiredException;
use Firebase\JWT\SignatureInvalidException;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Contracts\Cache\Factory;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Kreait\Firebase\AppCheck\DecodedAppCheckToken;
use Kreait\Firebase\AppCheck\VerifyAppCheckTokenResponse;
use Kreait\Firebase\Contract\AppCheck;
use Kreait\Firebase\Exception\AppCheck\ApiConnectionFailed;
use Kreait\Firebase\Exception\AppCheck\FailedToVerifyAppCheckToken;
use Symfony\Component\HttpFoundation\Response;

final class AppCheckManagerTest extends TestCase
{
    private AppCheckManager $manager;

    /** @var list<MessageLogged> */
    private array $logged = [];

    /** @var list<string> tokens the stub SDK saw */
    private array $sdkCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = $this->app->make(AppCheckManager::class);

        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    // ------------------------------------------------------------------
    // Project resolution
    // ------------------------------------------------------------------

    public function test_the_project_comes_from_the_header_then_the_default(): void
    {
        self::assertSame('MyApp', $this->manager->resolveProject($this->request(['X-App-Name' => 'MyApp'])));
        self::assertNull($this->manager->resolveProject($this->request()));

        config(['firebase-app-check.project.default' => 'Other']);
        self::assertSame('Other', $this->manager->resolveProject($this->request()));
        self::assertSame('MyApp', $this->manager->resolveProject($this->request(['X-App-Name' => ' MyApp '])));
    }

    public function test_a_resolver_closure_replaces_header_and_default(): void
    {
        config(['firebase-app-check.project.default' => 'Other']);
        $this->manager->resolveProjectUsing(fn (Request $request): ?string => $request->query('app') === 'x' ? 'MyApp' : null);

        self::assertSame('MyApp', $this->manager->resolveProject(Request::create('/?app=x')));
        self::assertNull($this->manager->resolveProject(Request::create('/?app=y')));
    }

    // ------------------------------------------------------------------
    // Verification and the verdict cache
    // ------------------------------------------------------------------

    public function test_a_good_token_is_verified_once_and_then_served_from_cache(): void
    {
        $this->stubSdk(fn (string $token): VerifyAppCheckTokenResponse => $this->response(time() + 1800));

        $first = $this->manager->verify('MyApp', 'good');
        $second = $this->manager->verify('MyApp', 'good');

        self::assertSame(Outcome::Verified, $first->outcome);
        self::assertFalse($first->fromCache);
        self::assertTrue($second->isVerified());
        self::assertTrue($second->fromCache);
        self::assertSame(['good'], $this->sdkCalls);
    }

    public function test_a_verdict_for_one_project_never_vouches_for_another(): void
    {
        $this->stubSdk(fn (string $token): VerifyAppCheckTokenResponse => $this->response(time() + 1800));

        $this->manager->verify('MyApp', 'good');
        $this->manager->verify('Other', 'good');

        self::assertSame(['good', 'good'], $this->sdkCalls);
    }

    public function test_a_bad_token_is_remembered_and_not_reverified(): void
    {
        $this->stubSdk(function (string $token): VerifyAppCheckTokenResponse {
            throw new FailedToVerifyAppCheckToken('The token is expired.');
        });

        $first = $this->manager->verify('MyApp', 'bad');
        $second = $this->manager->verify('MyApp', 'bad');

        self::assertSame(Outcome::Invalid, $first->outcome);
        self::assertSame('The token is expired.', $first->message);
        self::assertSame(Failure::InvalidToken, $first->failure());
        self::assertInstanceOf(FailedToVerifyAppCheckToken::class, $first->exception);
        self::assertTrue($second->fromCache);
        self::assertSame('The token is expired.', $second->message);
        self::assertSame(['bad'], $this->sdkCalls);
    }

    public function test_an_outage_is_not_cached(): void
    {
        $this->stubSdk(function (string $token): VerifyAppCheckTokenResponse {
            throw new ApiConnectionFailed('Could not reach Firebase.');
        });

        $first = $this->manager->verify('MyApp', 'token');
        $second = $this->manager->verify('MyApp', 'token');

        self::assertSame(Outcome::Unavailable, $first->outcome);
        self::assertSame(Failure::VerificationError, $first->failure());
        self::assertFalse($second->fromCache);
        self::assertSame(['token', 'token'], $this->sdkCalls);
    }

    public function test_a_failed_key_fetch_is_an_outage_not_a_bad_token(): void
    {
        $causes = [
            new ConnectException('Connection refused', new \GuzzleHttp\Psr7\Request('GET', 'https://firebaseappcheck.googleapis.com/v1/jwks')),
            new \UnexpectedValueException('HTTP Error: 503 Service Unavailable for URI "https://firebaseappcheck.googleapis.com/v1/jwks"', 503),
            new \RuntimeException('The cache store is down.'),
        ];

        foreach ($causes as $i => $cause) {
            $this->stubSdk(function (string $token) use ($cause): VerifyAppCheckTokenResponse {
                throw new FailedToVerifyAppCheckToken($cause->getMessage(), previous: $cause);
            });

            $first = $this->manager->verify('MyApp', "token-{$i}");
            $second = $this->manager->verify('MyApp', "token-{$i}");

            self::assertSame(Outcome::Unavailable, $first->outcome, $cause::class);
            self::assertSame(Failure::VerificationError, $first->failure());
            self::assertFalse($second->fromCache);
        }
    }

    public function test_a_token_the_jwt_library_rejects_is_still_a_bad_token(): void
    {
        $causes = [
            new ExpiredException('Expired token'),
            new SignatureInvalidException('Signature verification failed'),
            new \UnexpectedValueException('Wrong number of segments'),
        ];

        foreach ($causes as $i => $cause) {
            $this->stubSdk(function (string $token) use ($cause): VerifyAppCheckTokenResponse {
                throw new FailedToVerifyAppCheckToken($cause->getMessage(), previous: $cause);
            });

            $first = $this->manager->verify('MyApp', "token-{$i}");
            $second = $this->manager->verify('MyApp', "token-{$i}");

            self::assertSame(Outcome::Invalid, $first->outcome, $cause::class);
            self::assertTrue($second->fromCache);
        }
    }

    public function test_an_unconfigured_project_is_an_outage_not_a_bad_token(): void
    {
        $verdict = $this->manager->verify('Nope', 'token');

        self::assertSame(Outcome::Unavailable, $verdict->outcome);
        self::assertStringContainsString("'Nope'", (string) $verdict->message);
    }

    public function test_a_verified_token_is_never_cached_past_its_own_expiry(): void
    {
        // A long-lived token is still capped at the ceiling...
        self::assertSame(3600, $this->manager->verifiedTtl(time() + 86400));

        // ...one most of the way through its hour is not extended back to a full one...
        self::assertEqualsWithDelta(300, $this->manager->verifiedTtl(time() + 300), 1);

        // ...and an expired one yields nothing to cache.
        self::assertLessThanOrEqual(0, $this->manager->verifiedTtl(time() - 1));

        config(['firebase-app-check.cache.verified_ttl' => 120]);
        self::assertSame(120, $this->manager->verifiedTtl(time() + 86400));
    }

    public function test_an_already_expired_token_is_verified_but_not_cached(): void
    {
        $this->stubSdk(fn (string $token): VerifyAppCheckTokenResponse => $this->response(time() - 1));

        self::assertTrue($this->manager->verify('MyApp', 'stale')->isVerified());
        self::assertFalse(Cache::has('firebase-app-check:verified:MyApp:'.hash('sha256', 'stale')));
    }

    public function test_forget_drops_both_verdicts(): void
    {
        $this->stubSdk(fn (string $token): VerifyAppCheckTokenResponse => $this->response(time() + 1800));

        $this->manager->verify('MyApp', 'good');
        $this->manager->forget('MyApp', 'good');
        $this->manager->verify('MyApp', 'good');

        self::assertSame(['good', 'good'], $this->sdkCalls);
    }

    public function test_the_cache_prefix_and_store_are_configurable(): void
    {
        config(['firebase-app-check.cache.prefix' => 'ac', 'firebase-app-check.cache.store' => 'array']);
        $this->stubSdk(fn (string $token): VerifyAppCheckTokenResponse => $this->response(time() + 1800));

        $this->manager->verify('MyApp', 'good');

        self::assertTrue(Cache::store('array')->has('ac:verified:MyApp:'.hash('sha256', 'good')));
    }

    // ------------------------------------------------------------------
    // Rejection and reporting
    // ------------------------------------------------------------------

    public function test_the_default_rejection_is_a_404_json_body(): void
    {
        $response = $this->manager->reject($this->request(), Failure::MissingToken);

        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame([
            'error' => 'app_check_failed',
            'message' => Failure::MissingToken->message(),
        ], $response->getData(true));

        config(['firebase-app-check.response.status' => 403]);
        self::assertSame(403, $this->manager->reject($this->request(), Failure::InvalidToken, 'The token is expired.')->getStatusCode());
    }

    public function test_a_rejecter_closure_shapes_the_response(): void
    {
        $this->manager->rejectUsing(fn (Request $request, Failure $failure, string $message): Response => new Response("{$failure->value}: {$message}", 418));

        $response = $this->manager->reject($this->request(), Failure::InvalidToken, 'nope');

        self::assertSame(418, $response->getStatusCode());
        self::assertSame('invalid-token: nope', $response->getContent());
    }

    public function test_the_default_report_is_one_log_line_with_the_failure_in_context(): void
    {
        config(['firebase-app-check.log.level' => 'warning']);

        $this->manager->report($this->request(['X-App-Name' => 'MyApp'], 'POST'), Failure::InvalidToken, 'The token is expired.');

        self::assertCount(1, $this->logged);
        self::assertSame('warning', $this->logged[0]->level);
        self::assertSame('invalid-token', $this->logged[0]->context['failure']);
        self::assertSame('MyApp', $this->logged[0]->context['project']);
        self::assertSame('POST', $this->logged[0]->context['method']);
        self::assertSame('The token is expired.', $this->logged[0]->context['message']);
    }

    public function test_a_reporter_closure_replaces_the_log_line(): void
    {
        $seen = [];
        $this->manager->reportUsing(function (Request $request, Failure $failure, ?string $message) use (&$seen): void {
            $seen[] = [$failure, $message];
        });

        $this->manager->report($this->request(), Failure::MissingToken);

        self::assertSame([[Failure::MissingToken, null]], $seen);
        self::assertCount(0, $this->logged);
    }

    public function test_skip_when_is_consulted_with_the_request(): void
    {
        self::assertFalse($this->manager->shouldSkip($this->request()));

        $this->manager->skipWhen(fn (Request $request): bool => $request->headers->has('X-Internal'));

        self::assertTrue($this->manager->shouldSkip($this->request(['X-Internal' => '1'])));
        self::assertFalse($this->manager->shouldSkip($this->request()));
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<string, string>  $headers
     */
    private function request(array $headers = [], string $method = 'GET'): Request
    {
        $request = Request::create('/account', $method);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }

    private function response(int $exp): VerifyAppCheckTokenResponse
    {
        return new VerifyAppCheckTokenResponse('1:123:ios:abc', DecodedAppCheckToken::fromArray([
            'app_id' => '1:123:ios:abc',
            'aud' => ['projects/123', 'projects/test-project'],
            'exp' => $exp,
            'iat' => $exp - 3600,
            'iss' => 'https://firebaseappcheck.googleapis.com/123',
            'sub' => '1:123:ios:abc',
        ]));
    }

    /**
     * Swap the registry for one whose SDK App Check client runs the given
     * closure, recording every token it is handed.
     *
     * @param  \Closure(string): VerifyAppCheckTokenResponse  $verify
     */
    private function stubSdk(\Closure $verify): void
    {
        $sdk = $this->createStub(AppCheck::class);
        $sdk->method('verifyToken')->willReturnCallback(function (string $token) use ($verify): VerifyAppCheckTokenResponse {
            $this->sdkCalls[] = $token;

            return $verify($token);
        });

        $projects = new class($this->app->make('config'), $this->app->make('cache'), $sdk) extends Projects
        {
            public function __construct(
                Repository $config,
                Factory $cache,
                private readonly AppCheck $sdk,
            ) {
                parent::__construct($config, $cache);
            }

            public function appCheck(string $project): AppCheck
            {
                // Keep the real "is it configured" behaviour: an unknown
                // project still throws before any SDK call.
                $this->factory($project);

                return $this->sdk;
            }
        };

        $this->app->instance(Projects::class, $projects);
        $this->app->forgetInstance('firebase-app-check');
        $this->app->forgetInstance(AppCheckManager::class);
        $this->manager = $this->app->make(AppCheckManager::class);
    }
}
