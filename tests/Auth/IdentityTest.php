<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Tests\Auth;

use Aporat\FirebaseAppCheck\Auth\Identity;
use Aporat\FirebaseAppCheck\Exceptions\InvalidIdToken;
use PHPUnit\Framework\TestCase;

final class IdentityTest extends TestCase
{
    public function test_it_maps_uid_email_phone_and_provider_from_claims(): void
    {
        $identity = Identity::fromClaims([
            'sub' => 'hquwvsb2wUN328Jsi9G3O453Wff1',
            'user_id' => 'hquwvsb2wUN328Jsi9G3O453Wff1',
            'email' => ' user@example.com ',
            'email_verified' => true,
            'phone_number' => '+12015551234',
            'firebase' => ['sign_in_provider' => 'apple.com'],
        ]);

        self::assertSame('hquwvsb2wUN328Jsi9G3O453Wff1', $identity->uid);
        self::assertSame('user@example.com', $identity->email);
        self::assertSame('+12015551234', $identity->phoneNumber);
        self::assertSame('apple.com', $identity->signInProvider);
        self::assertTrue($identity->emailVerified());
        self::assertSame('hquwvsb2wUN328Jsi9G3O453Wff1', $identity->claims['user_id']);
    }

    public function test_a_phone_sign_in_leaves_the_email_null(): void
    {
        $identity = Identity::fromClaims([
            'sub' => 'abc',
            'phone_number' => '+12015551234',
            'firebase' => ['sign_in_provider' => 'phone'],
        ]);

        self::assertNull($identity->email);
        self::assertFalse($identity->emailVerified());
        self::assertSame('+12015551234', $identity->phoneNumber);
        self::assertSame('phone', $identity->signInProvider);
    }

    public function test_blank_and_non_string_claims_are_ignored(): void
    {
        $identity = Identity::fromClaims([
            'sub' => 'abc',
            'email' => '',
            'phone_number' => 12015551234,
            'firebase' => 'not-an-array',
        ]);

        self::assertNull($identity->email);
        self::assertNull($identity->phoneNumber);
        self::assertNull($identity->signInProvider);
    }

    public function test_an_unverified_email_is_not_reported_verified(): void
    {
        self::assertFalse(Identity::fromClaims(['sub' => 'abc', 'email' => 'a@b.c', 'email_verified' => 'true'])->emailVerified());
        self::assertFalse(Identity::fromClaims(['sub' => 'abc', 'email' => 'a@b.c'])->emailVerified());
    }

    public function test_a_missing_subject_is_rejected(): void
    {
        $this->expectException(InvalidIdToken::class);

        Identity::fromClaims(['email' => 'user@example.com']);
    }
}
