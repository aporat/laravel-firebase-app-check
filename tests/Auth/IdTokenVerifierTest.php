<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests\Auth;

use Aporat\FirebaseAppCheck\Auth\IdTokenVerifier;
use Aporat\FirebaseAppCheck\Exceptions\IdTokenVerificationFailed;
use Aporat\FirebaseAppCheck\Exceptions\InvalidIdToken;
use Aporat\FirebaseAppCheck\Projects;
use Aporat\FirebaseAppCheck\Tests\TestCase;
use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Exception\Auth\ApiConnectionFailed;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Lcobucci\JWT\Token\DataSet;
use Lcobucci\JWT\UnencryptedToken;

final class IdTokenVerifierTest extends TestCase
{
    /** @var list<array{string, bool, int|null}> */
    private array $sdkCalls = [];

    public function test_a_valid_token_yields_its_identity(): void
    {
        $verifier = $this->verifier(fn (): UnencryptedToken => $this->token(['sub' => 'uid-1', 'email' => 'user@example.com']));

        $identity = $verifier->verify('MyApp', 'valid');

        self::assertSame('uid-1', $identity->uid);
        self::assertSame('user@example.com', $identity->email);
        self::assertSame([['valid', false, 60]], $this->sdkCalls);
    }

    public function test_leeway_and_revocation_checks_follow_the_config(): void
    {
        config(['firebase-app-check.id_tokens.leeway' => 5, 'firebase-app-check.id_tokens.check_revoked' => true]);
        $verifier = $this->verifier(fn (): UnencryptedToken => $this->token(['sub' => 'uid-1']));

        $verifier->verify('MyApp', ' valid ');

        self::assertSame([['valid', true, 5]], $this->sdkCalls);
    }

    public function test_an_empty_token_is_invalid_without_calling_firebase(): void
    {
        $verifier = $this->verifier(fn (): UnencryptedToken => $this->token(['sub' => 'uid-1']));

        $this->expectException(InvalidIdToken::class);

        try {
            $verifier->verify('MyApp', '  ');
        } finally {
            self::assertSame([], $this->sdkCalls);
        }
    }

    public function test_a_rejected_or_revoked_token_is_invalid(): void
    {
        foreach ([new FailedToVerifyToken('The token is expired'), new RevokedIdToken($this->token(['sub' => 'uid-1']))] as $exception) {
            $verifier = $this->verifier(function () use ($exception): UnencryptedToken {
                throw $exception;
            });

            try {
                $verifier->verify('MyApp', 'bad');
                self::fail('Expected InvalidIdToken');
            } catch (InvalidIdToken $e) {
                self::assertSame($exception, $e->getPrevious());
            }
        }
    }

    public function test_a_token_without_a_subject_is_invalid(): void
    {
        $verifier = $this->verifier(fn (): UnencryptedToken => $this->token(['email' => 'user@example.com']));

        $this->expectException(InvalidIdToken::class);
        $verifier->verify('MyApp', 'odd');
    }

    public function test_an_outage_is_a_verification_failure(): void
    {
        $verifier = $this->verifier(function (): UnencryptedToken {
            throw new ApiConnectionFailed('Could not reach Firebase.');
        });

        try {
            $verifier->verify('MyApp', 'token');
            self::fail('Expected IdTokenVerificationFailed');
        } catch (IdTokenVerificationFailed $e) {
            self::assertInstanceOf(ApiConnectionFailed::class, $e->getPrevious());
        }
    }

    public function test_an_unconfigured_project_is_a_verification_failure(): void
    {
        /** @var IdTokenVerifier $verifier */
        $verifier = $this->app->make(IdTokenVerifier::class);

        try {
            $verifier->verify('Nope', 'token');
            self::fail('Expected IdTokenVerificationFailed');
        } catch (IdTokenVerificationFailed $e) {
            self::assertStringContainsString("'Nope'", $e->getMessage());
        }
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $claims
     */
    private function token(array $claims): UnencryptedToken
    {
        $token = $this->createStub(UnencryptedToken::class);
        $token->method('claims')->willReturn(new DataSet($claims, ''));

        return $token;
    }

    /**
     * @param  Closure(): UnencryptedToken  $verify
     */
    private function verifier(Closure $verify): IdTokenVerifier
    {
        $auth = $this->createStub(Auth::class);
        $auth->method('verifyIdToken')->willReturnCallback(function (string $token, bool $checkIfRevoked, ?int $leeway) use ($verify): UnencryptedToken {
            $this->sdkCalls[] = [$token, $checkIfRevoked, $leeway];

            return $verify();
        });

        $projects = new class($this->app->make('config'), $this->app->make('cache'), $auth) extends Projects
        {
            public function __construct(Repository $config, CacheFactory $cache, private readonly Auth $auth)
            {
                parent::__construct($config, $cache);
            }

            public function auth(string $project): Auth
            {
                $this->factory($project);

                return $this->auth;
            }
        };

        return new IdTokenVerifier($projects, $this->app->make('config'));
    }
}
