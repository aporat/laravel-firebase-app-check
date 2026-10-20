<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck;

/**
 * Why a request was not vouched for. Named in the log line and handed to
 * the rejection and reporting hooks, so each cause is groupable and can be
 * answered differently.
 */
enum Failure: string
{
    /** The request named no project, or one that is not configured. */
    case UnknownProject = 'unknown-project';

    /** The request carried no App Check token. */
    case MissingToken = 'missing-token';

    /** The token did not check out: expired, malformed, or minted for another app. */
    case InvalidToken = 'invalid-token';

    /** No verdict could be reached: Firebase unreachable, key fetch failed, credentials rejected. */
    case VerificationError = 'verification-error';

    /**
     * Whether the failure is the caller's doing. A missing or invalid token
     * is; an unknown project or an outage is ours, and is enforced whatever
     * the route's mode.
     */
    public function isCallerFault(): bool
    {
        return match ($this) {
            self::MissingToken, self::InvalidToken => true,
            self::UnknownProject, self::VerificationError => false,
        };
    }

    /**
     * The message a rejected caller gets when nothing more specific is known.
     */
    public function message(): string
    {
        return match ($this) {
            self::UnknownProject => 'This request could not be attributed to an app.',
            self::MissingToken => 'To continue, please update to the latest version of the app and try again.',
            self::InvalidToken => 'The app could not be verified. Please update to the latest version and try again.',
            self::VerificationError => 'The app could not be verified right now. Please try again.',
        };
    }
}
