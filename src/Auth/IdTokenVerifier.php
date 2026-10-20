<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Auth;

use Aporat\FirebaseAppCheck\Exceptions\IdTokenVerificationFailed;
use Aporat\FirebaseAppCheck\Exceptions\InvalidIdToken;
use Aporat\FirebaseAppCheck\Exceptions\ProjectNotConfigured;
use Aporat\FirebaseAppCheck\Projects;
use Aporat\FirebaseAppCheck\Testing\FakeIdTokenVerifier;
use Illuminate\Contracts\Config\Repository;
use Kreait\Firebase\Exception\Auth\FailedToVerifyToken;
use Kreait\Firebase\Exception\Auth\RevokedIdToken;
use Throwable;

/**
 * Verifies a Firebase Authentication ID token against one of the configured
 * projects and extracts the signed-in identity.
 *
 * Clients sign in by posting the ID token the Firebase SDK gave them rather
 * than a raw uid, email or phone number, so the server can prove the uid
 * belongs to the caller instead of trusting whatever it was sent.
 */
class IdTokenVerifier
{
    public function __construct(
        protected readonly Projects $projects,
        protected readonly Repository $config,
    ) {}

    /**
     * @throws InvalidIdToken when the token is empty, malformed, expired, revoked or issued for another project
     * @throws IdTokenVerificationFailed when the project is not configured or Firebase could not be reached
     */
    public function verify(string $project, string $idToken): Identity
    {
        $idToken = trim($idToken);

        if ($idToken === '') {
            throw new InvalidIdToken('No ID token was given.');
        }

        try {
            $auth = $this->projects->auth($project);
        } catch (ProjectNotConfigured $e) {
            throw new IdTokenVerificationFailed($e->getMessage(), previous: $e);
        }

        try {
            $token = $auth->verifyIdToken($idToken, $this->checkRevoked(), $this->leeway());
        } catch (FailedToVerifyToken|RevokedIdToken $e) {
            throw new InvalidIdToken($e->getMessage(), previous: $e);
        } catch (Throwable $e) {
            throw new IdTokenVerificationFailed($e->getMessage(), previous: $e);
        }

        return Identity::fromClaims($token->claims()->all());
    }

    /**
     * Replace the verifier with one that answers from the given map of
     * token to identity and rejects every other token.
     *
     * @param  array<string, Identity>  $identities
     */
    public static function fake(array $identities = []): FakeIdTokenVerifier
    {
        $fake = new FakeIdTokenVerifier($identities);

        app()->instance(self::class, $fake);

        return $fake;
    }

    /**
     * @return int<0, max>
     */
    protected function leeway(): int
    {
        $leeway = $this->config->get('firebase-app-check.id_tokens.leeway', 60);

        return max(0, is_numeric($leeway) ? (int) $leeway : 60);
    }

    protected function checkRevoked(): bool
    {
        return (bool) $this->config->get('firebase-app-check.id_tokens.check_revoked', false);
    }
}
