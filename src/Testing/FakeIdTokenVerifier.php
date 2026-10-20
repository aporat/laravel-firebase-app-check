<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Testing;

use Aporat\FirebaseAppCheck\Auth\Identity;
use Aporat\FirebaseAppCheck\Auth\IdTokenVerifier;
use Aporat\FirebaseAppCheck\Exceptions\IdTokenVerificationFailed;
use Aporat\FirebaseAppCheck\Exceptions\InvalidIdToken;
use PHPUnit\Framework\Assert;

/**
 * An ID-token verifier that answers from a map of token to identity and
 * rejects every other token, recording each call.
 */
final class FakeIdTokenVerifier extends IdTokenVerifier
{
    /** @var list<array{project: string, token: string}> */
    private array $verifications = [];

    /** @var array<string, string> token => message */
    private array $failing = [];

    /**
     * @param  array<string, Identity>  $identities  token => identity
     */
    public function __construct(private array $identities = [])
    {
        // Deliberately not calling the parent: the fake never reaches Firebase.
    }

    public function returning(string $token, Identity $identity): self
    {
        $this->identities[$token] = $identity;
        unset($this->failing[$token]);

        return $this;
    }

    /**
     * Make the token fail with an outage rather than a rejection.
     */
    public function failing(string $token, string $message = 'Firebase could not be reached.'): self
    {
        $this->failing[$token] = $message;
        unset($this->identities[$token]);

        return $this;
    }

    public function verify(string $project, string $idToken): Identity
    {
        $this->verifications[] = ['project' => $project, 'token' => $idToken];

        if (isset($this->failing[$idToken])) {
            throw new IdTokenVerificationFailed($this->failing[$idToken]);
        }

        return $this->identities[$idToken] ?? throw new InvalidIdToken('The ID token is invalid.');
    }

    /**
     * @return list<array{project: string, token: string}>
     */
    public function verifications(): array
    {
        return $this->verifications;
    }

    public function assertVerified(string $token, ?string $project = null): void
    {
        $verified = false;

        foreach ($this->verifications as $verification) {
            if ($verification['token'] === $token && ($project === null || $verification['project'] === $project)) {
                $verified = true;
            }
        }

        Assert::assertTrue($verified, "The ID token '{$token}' was not verified.");
    }

    public function assertNothingVerified(): void
    {
        Assert::assertSame([], $this->verifications, 'An ID token was verified.');
    }
}
