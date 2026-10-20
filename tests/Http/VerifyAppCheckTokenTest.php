<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests\Http;

use Aporat\FirebaseAppCheck\Facades\AppCheck;
use Aporat\FirebaseAppCheck\Failure;
use Aporat\FirebaseAppCheck\Http\Middleware\VerifyAppCheckToken;
use Aporat\FirebaseAppCheck\Tests\TestCase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * An App Check token can go missing on a perfectly genuine install. Those
 * callers still get their reads and still cannot write. These pin that
 * split, because getting it backwards either bricks real users or opens
 * writes to unattested callers.
 */
final class VerifyAppCheckTokenTest extends TestCase
{
    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        Log::listen(function (MessageLogged $event): void {
            $this->logged[] = $event;
        });
    }

    /** @return list<list<string>> */
    public static function readMethods(): array
    {
        return [['GET'], ['HEAD']];
    }

    /** @return list<list<string>> */
    public static function writeMethods(): array
    {
        return [['POST'], ['PUT'], ['PATCH'], ['DELETE']];
    }

    // ------------------------------------------------------------------
    // No token
    // ------------------------------------------------------------------

    #[DataProvider('readMethods')]
    public function test_a_read_without_a_token_is_served_and_not_reported(string $method): void
    {
        $response = $this->handle($this->request($method));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(0, $this->logged);
    }

    #[DataProvider('writeMethods')]
    public function test_a_write_without_a_token_is_rejected_and_reported(string $method): void
    {
        $response = $this->handle($this->request($method));

        self::assertSame(404, $response->getStatusCode());
        self::assertCount(1, $this->logged);
        self::assertSame('missing-token', $this->logged[0]->context['failure']);
        self::assertSame('error', $this->logged[0]->level);
    }

    #[DataProvider('writeMethods')]
    public function test_a_soft_route_serves_a_write_without_a_token(string $method): void
    {
        $response = $this->handle($this->request($method), VerifyAppCheckToken::SOFT);

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(0, $this->logged);
    }

    public function test_an_unknown_mode_does_not_soften_a_write(): void
    {
        // Only the exact `soft` parameter opts out; a typo in a route file
        // must not silently open writes to unattested callers.
        $response = $this->handle($this->request('POST'), 'sotf');

        self::assertSame(404, $response->getStatusCode());
    }

    public function test_soft_methods_are_configurable(): void
    {
        config(['firebase-app-check.soft_methods' => ['options']]);

        self::assertSame(404, $this->handle($this->request('GET'))->getStatusCode());
        self::assertSame(200, $this->handle($this->request('OPTIONS'))->getStatusCode());
    }

    // ------------------------------------------------------------------
    // Cached verdicts
    // ------------------------------------------------------------------

    public function test_a_verified_token_is_served_from_cache(): void
    {
        Cache::put($this->verifiedKey('good-token'), true, 60);

        $response = $this->handle($this->carrying($this->request('POST'), 'good-token'));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(0, $this->logged);
    }

    public function test_a_verified_token_cached_for_another_project_is_not_honoured(): void
    {
        // Paired with a failure for *this* project so the request has somewhere
        // definite to land: a 200 here would mean the other entry was honoured.
        Cache::put($this->verifiedKey('shared-token', 'Other'), true, 60);
        Cache::put($this->failedKey('shared-token'), 'The token is expired.', 60);

        $response = $this->handle($this->carrying($this->request('POST'), 'shared-token'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('The token is expired.', $this->body($response)['message']);
    }

    public function test_a_known_bad_token_is_rejected_from_cache_on_a_write(): void
    {
        Cache::put($this->failedKey('bad-token'), 'The token is expired.', 60);

        $response = $this->handle($this->carrying($this->request('POST'), 'bad-token'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('The token is expired.', $this->body($response)['message']);
        self::assertCount(1, $this->logged);
        self::assertSame('invalid-token', $this->logged[0]->context['failure']);
    }

    public function test_a_known_bad_token_on_a_read_is_served_without_relogging(): void
    {
        Cache::put($this->failedKey('bad-token'), 'The token is expired.', 60);

        $response = $this->handle($this->carrying($this->request('GET'), 'bad-token'));

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(0, $this->logged);
    }

    public function test_a_soft_route_serves_a_known_bad_token_on_a_write(): void
    {
        Cache::put($this->failedKey('bad-token'), 'The token is expired.', 60);

        $response = $this->handle($this->carrying($this->request('POST'), 'bad-token'), VerifyAppCheckToken::SOFT);

        self::assertSame(200, $response->getStatusCode());
        self::assertCount(0, $this->logged);
    }

    // ------------------------------------------------------------------
    // Live verdicts, through the fake
    // ------------------------------------------------------------------

    public function test_an_outage_rejects_a_write_with_a_generic_message_and_serves_a_read(): void
    {
        AppCheck::fake()->failing('token', 'Could not reach Firebase: internal detail');

        $write = $this->handle($this->carrying($this->request('POST'), 'token'));

        self::assertSame(404, $write->getStatusCode());
        self::assertSame(Failure::VerificationError->message(), $this->body($write)['message']);
        self::assertSame('verification-error', $this->logged[0]->context['failure']);
        self::assertSame('Could not reach Firebase: internal detail', $this->logged[0]->context['message']);

        self::assertSame(200, $this->handle($this->carrying($this->request('GET'), 'token'))->getStatusCode());
    }

    public function test_a_rejected_token_tells_the_caller_why(): void
    {
        AppCheck::fake()->rejecting('token', 'The token is expired.');

        $response = $this->handle($this->carrying($this->request('DELETE'), 'token'));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('The token is expired.', $this->body($response)['message']);
    }

    public function test_a_verified_token_is_served_and_recorded(): void
    {
        $fake = AppCheck::fake();

        self::assertSame(200, $this->handle($this->carrying($this->request('POST'), 'token'))->getStatusCode());

        $fake->assertVerified('token', 'MyApp');
    }

    // ------------------------------------------------------------------
    // Projects and hooks
    // ------------------------------------------------------------------

    public function test_a_request_naming_no_project_is_rejected_whatever_the_mode(): void
    {
        $request = $this->carrying(Request::create('/account', 'GET'), 'token');

        $response = $this->handle($request, VerifyAppCheckToken::SOFT);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('unknown-project', $this->logged[0]->context['failure']);
    }

    public function test_a_request_naming_an_unconfigured_project_is_rejected_whatever_the_mode(): void
    {
        foreach (['Nope', 'Broken', 'Empty'] as $project) {
            $this->logged = [];
            $request = $this->carrying($this->request('GET', $project), 'token');

            self::assertSame(404, $this->handle($request, VerifyAppCheckToken::SOFT)->getStatusCode(), $project);
            self::assertStringContainsString($project, (string) $this->logged[0]->context['message']);
        }
    }

    public function test_an_alias_resolves_to_its_project(): void
    {
        Cache::put($this->verifiedKey('good-token', 'MyAppAndroid'), true, 60);

        self::assertSame(200, $this->handle($this->carrying($this->request('POST', 'MyAppAndroid'), 'good-token'))->getStatusCode());
    }

    public function test_skip_when_serves_the_request_untouched(): void
    {
        AppCheck::skipWhen(fn (Request $request): bool => $request->headers->get('X-Auth-Version') === '300');

        $request = $this->request('POST');
        $request->headers->set('X-Auth-Version', '300');

        self::assertSame(200, $this->handle($request)->getStatusCode());
        self::assertCount(0, $this->logged);
    }

    public function test_the_token_header_is_configurable(): void
    {
        config(['firebase-app-check.header' => 'X-Attestation']);
        Cache::put($this->verifiedKey('good-token'), true, 60);

        $request = $this->request('POST');
        $request->headers->set('X-Attestation', 'good-token');

        self::assertSame(200, $this->handle($request)->getStatusCode());
    }

    public function test_the_alias_works_on_a_route(): void
    {
        Route::post('/write', fn () => 'ok')->middleware('firebase-app-check');
        Route::post('/launch', fn () => 'ok')->middleware('firebase-app-check:soft');

        $this->postJson('/write', [], ['X-App-Name' => 'MyApp'])->assertNotFound()->assertJsonPath('error', 'app_check_failed');
        $this->postJson('/launch', [], ['X-App-Name' => 'MyApp'])->assertOk();

        AppCheck::fake();

        $this->postJson('/write', [], ['X-App-Name' => 'MyApp', 'X-Firebase-AppCheck' => 'token'])->assertOk();
    }

    // ------------------------------------------------------------------

    private function request(string $method, string $project = 'MyApp'): Request
    {
        $request = Request::create('/account', $method);
        $request->headers->set('X-App-Name', $project);

        return $request;
    }

    private function carrying(Request $request, string $token): Request
    {
        $request->headers->set('X-Firebase-AppCheck', $token);

        return $request;
    }

    private function verifiedKey(string $token, string $project = 'MyApp'): string
    {
        return "firebase-app-check:verified:{$project}:".hash('sha256', $token);
    }

    private function failedKey(string $token, string $project = 'MyApp'): string
    {
        return "firebase-app-check:failed:{$project}:".hash('sha256', $token);
    }

    private function handle(Request $request, ?string $mode = null): HttpResponse
    {
        /** @var VerifyAppCheckToken $middleware */
        $middleware = $this->app->make(VerifyAppCheckToken::class);

        return $middleware->handle($request, fn (): Response => new Response('served', 200), $mode);
    }

    /**
     * @return array<string, mixed>
     */
    private function body(HttpResponse $response): array
    {
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? $decoded : [];
    }
}
