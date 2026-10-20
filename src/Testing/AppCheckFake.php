<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Testing;

use Aporat\FirebaseAppCheck\AppCheckManager;
use Aporat\FirebaseAppCheck\Verdict;
use PHPUnit\Framework\Assert;

/**
 * An App Check manager that never calls Firebase. Every token is accepted
 * unless `rejecting()` or `failing()` says otherwise, every project counts
 * as configured, and each verification is recorded. The hooks (project
 * resolution, skip, reject, report) keep working as configured.
 */
final class AppCheckFake extends AppCheckManager
{
    /** @var array<string, string> token => message */
    private array $rejected = [];

    /** @var array<string, string> token => message */
    private array $unavailable = [];

    /** @var array<string, true> */
    private array $accepted = [];

    /** @var list<array{project: string, token: string}> */
    private array $verifications = [];

    private bool $acceptUnknown = true;

    public static function from(AppCheckManager $manager): self
    {
        return new self($manager->projects, $manager->config, $manager->cache, $manager->logger);
    }

    /**
     * Accept only these tokens; everything else is rejected.
     */
    public function acceptOnly(string ...$tokens): self
    {
        $this->acceptUnknown = false;

        foreach ($tokens as $token) {
            $this->accepted[$token] = true;
            unset($this->rejected[$token], $this->unavailable[$token]);
        }

        return $this;
    }

    public function rejecting(string $token, string $message = 'The token is invalid.'): self
    {
        $this->rejected[$token] = $message;
        unset($this->unavailable[$token]);

        return $this;
    }

    public function failing(string $token, string $message = 'Firebase could not be reached.'): self
    {
        $this->unavailable[$token] = $message;
        unset($this->rejected[$token]);

        return $this;
    }

    public function hasProject(string $project): bool
    {
        return true;
    }

    public function verify(string $project, string $token): Verdict
    {
        $this->verifications[] = ['project' => $project, 'token' => $token];

        if (isset($this->unavailable[$token])) {
            return Verdict::unavailable($this->unavailable[$token]);
        }

        if (isset($this->rejected[$token])) {
            return Verdict::invalid($this->rejected[$token]);
        }

        if (! $this->acceptUnknown && ! isset($this->accepted[$token])) {
            return Verdict::invalid('The token is invalid.');
        }

        return Verdict::verified();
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
        Assert::assertTrue(
            $this->wasVerified($token, $project),
            $project === null
                ? "The App Check token '{$token}' was not verified."
                : "The App Check token '{$token}' was not verified for project '{$project}'."
        );
    }

    public function assertNotVerified(string $token, ?string $project = null): void
    {
        Assert::assertFalse($this->wasVerified($token, $project), "The App Check token '{$token}' was verified.");
    }

    public function assertNothingVerified(): void
    {
        Assert::assertSame([], $this->verifications, 'An App Check token was verified.');
    }

    private function wasVerified(string $token, ?string $project): bool
    {
        foreach ($this->verifications as $verification) {
            if ($verification['token'] === $token && ($project === null || $verification['project'] === $project)) {
                return true;
            }
        }

        return false;
    }
}
