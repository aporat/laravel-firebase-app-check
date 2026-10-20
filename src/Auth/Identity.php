<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Auth;

use Aporat\FirebaseAppCheck\Exceptions\InvalidIdToken;

/**
 * The identity a verified Firebase ID token carries: the Firebase uid plus
 * whichever contact identifiers the sign-in provider attached, with the
 * full claim set for anything else.
 */
final readonly class Identity
{
    /**
     * @param  array<string, mixed>  $claims
     */
    public function __construct(
        public string $uid,
        public ?string $email = null,
        public ?string $phoneNumber = null,
        public ?string $signInProvider = null,
        public array $claims = [],
    ) {}

    /**
     * Build from the claims of an already-verified ID token. `sub` is the
     * uid; `email` and `phone_number` are present only for providers that
     * supply them (email and password, phone, Apple, Google, ...).
     *
     * @param  array<string, mixed>  $claims
     *
     * @throws InvalidIdToken when the token carries no subject
     */
    public static function fromClaims(array $claims): self
    {
        $uid = self::stringClaim($claims, 'sub');

        if ($uid === null) {
            throw new InvalidIdToken('The ID token carries no subject.');
        }

        $firebase = $claims['firebase'] ?? null;
        $provider = is_array($firebase) ? self::stringClaim($firebase, 'sign_in_provider') : null;

        return new self(
            uid: $uid,
            email: self::stringClaim($claims, 'email'),
            phoneNumber: self::stringClaim($claims, 'phone_number'),
            signInProvider: $provider,
            claims: $claims,
        );
    }

    /**
     * Whether the provider marked the email address as verified.
     */
    public function emailVerified(): bool
    {
        return $this->email !== null && ($this->claims['email_verified'] ?? false) === true;
    }

    /**
     * @param  array<mixed>  $claims
     */
    private static function stringClaim(array $claims, string $name): ?string
    {
        $value = $claims[$name] ?? null;

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}
