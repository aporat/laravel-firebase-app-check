<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck;

use Throwable;

/**
 * The result of verifying one App Check token for one project.
 */
final readonly class Verdict
{
    private function __construct(
        public Outcome $outcome,
        public ?string $message,
        public bool $fromCache,
        public ?Throwable $exception,
    ) {}

    public static function verified(bool $fromCache = false): self
    {
        return new self(Outcome::Verified, null, $fromCache, null);
    }

    public static function invalid(string $message, bool $fromCache = false, ?Throwable $exception = null): self
    {
        return new self(Outcome::Invalid, $message, $fromCache, $exception);
    }

    public static function unavailable(string $message, ?Throwable $exception = null): self
    {
        return new self(Outcome::Unavailable, $message, false, $exception);
    }

    public function isVerified(): bool
    {
        return $this->outcome === Outcome::Verified;
    }

    /**
     * The failure a non-verified verdict amounts to.
     */
    public function failure(): ?Failure
    {
        return match ($this->outcome) {
            Outcome::Verified => null,
            Outcome::Invalid => Failure::InvalidToken,
            Outcome::Unavailable => Failure::VerificationError,
        };
    }
}
