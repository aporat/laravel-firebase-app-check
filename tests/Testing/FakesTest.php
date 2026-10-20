<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests\Testing;

use Aporat\FirebaseAppCheck\AppCheckManager;
use Aporat\FirebaseAppCheck\Auth\Identity;
use Aporat\FirebaseAppCheck\Auth\IdTokenVerifier;
use Aporat\FirebaseAppCheck\Exceptions\IdTokenVerificationFailed;
use Aporat\FirebaseAppCheck\Exceptions\InvalidIdToken;
use Aporat\FirebaseAppCheck\Facades\AppCheck;
use Aporat\FirebaseAppCheck\Outcome;
use Aporat\FirebaseAppCheck\Testing\AppCheckFake;
use Aporat\FirebaseAppCheck\Testing\FakeIdTokenVerifier;
use Aporat\FirebaseAppCheck\Tests\TestCase;
use Illuminate\Http\Request;
use PHPUnit\Framework\AssertionFailedError;

final class FakesTest extends TestCase
{
    public function test_the_app_check_fake_replaces_the_manager_everywhere(): void
    {
        $fake = AppCheck::fake();

        self::assertInstanceOf(AppCheckFake::class, $fake);
        self::assertSame($fake, AppCheck::getFacadeRoot());
        self::assertSame($fake, $this->app->make(AppCheckManager::class));
        self::assertSame($fake, $this->app->make('firebase-app-check'));
    }

    public function test_the_app_check_fake_accepts_everything_unless_told_otherwise(): void
    {
        $fake = AppCheck::fake()
            ->rejecting('bad', 'The token is expired.')
            ->failing('down');

        self::assertTrue($fake->hasProject('Anything'));
        self::assertTrue($fake->verify('MyApp', 'whatever')->isVerified());
        self::assertSame(Outcome::Invalid, $fake->verify('MyApp', 'bad')->outcome);
        self::assertSame('The token is expired.', $fake->verify('MyApp', 'bad')->message);
        self::assertSame(Outcome::Unavailable, $fake->verify('MyApp', 'down')->outcome);

        $fake->acceptOnly('good');
        self::assertTrue($fake->verify('MyApp', 'good')->isVerified());
        self::assertSame(Outcome::Invalid, $fake->verify('MyApp', 'whatever')->outcome);
    }

    public function test_the_app_check_fake_records_and_asserts_verifications(): void
    {
        $fake = AppCheck::fake();
        $fake->assertNothingVerified();

        $fake->verify('MyApp', 'token');

        $fake->assertVerified('token');
        $fake->assertVerified('token', 'MyApp');
        $fake->assertNotVerified('token', 'Other');
        $fake->assertNotVerified('other');
        self::assertSame([['project' => 'MyApp', 'token' => 'token']], $fake->verifications());

        $this->expectException(AssertionFailedError::class);
        $fake->assertVerified('other');
    }

    public function test_the_app_check_fake_keeps_the_hooks(): void
    {
        $fake = AppCheck::fake();
        $fake->skipWhen(fn (Request $request): bool => true);

        self::assertTrue($fake->shouldSkip(Request::create('/')));
        self::assertSame('MyApp', $fake->resolveProject(Request::create('/', 'GET', server: ['HTTP_X_APP_NAME' => 'MyApp'])));
    }

    public function test_the_id_token_fake_answers_from_its_map_and_rejects_the_rest(): void
    {
        $identity = new Identity('uid-1', 'user@example.com');
        $fake = IdTokenVerifier::fake(['valid' => $identity]);

        self::assertInstanceOf(FakeIdTokenVerifier::class, $fake);
        self::assertSame($fake, $this->app->make(IdTokenVerifier::class));
        self::assertSame($identity, $fake->verify('MyApp', 'valid'));

        $fake->returning('also', new Identity('uid-2'));
        self::assertSame('uid-2', $fake->verify('MyApp', 'also')->uid);

        $fake->failing('down');

        try {
            $fake->verify('MyApp', 'down');
            self::fail('Expected IdTokenVerificationFailed');
        } catch (IdTokenVerificationFailed) {
        }

        $this->expectException(InvalidIdToken::class);
        $fake->verify('MyApp', 'unknown');
    }

    public function test_the_id_token_fake_records_and_asserts_verifications(): void
    {
        $fake = IdTokenVerifier::fake(['valid' => new Identity('uid-1')]);
        $fake->assertNothingVerified();

        $fake->verify('MyApp', 'valid');

        $fake->assertVerified('valid');
        $fake->assertVerified('valid', 'MyApp');
        self::assertSame([['project' => 'MyApp', 'token' => 'valid']], $fake->verifications());

        $this->expectException(AssertionFailedError::class);
        $fake->assertVerified('valid', 'Other');
    }
}
