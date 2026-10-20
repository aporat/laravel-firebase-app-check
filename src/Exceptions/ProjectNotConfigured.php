<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Exceptions;

/**
 * The named project has no entry under `firebase-app-check.projects`, or
 * its credentials are not a Firebase service account.
 */
final class ProjectNotConfigured extends FirebaseAppCheckException
{
    public static function missing(string $project): self
    {
        return new self("No Firebase project named '{$project}' is configured.");
    }

    public static function invalidCredentials(string $project): self
    {
        return new self("The credentials configured for Firebase project '{$project}' are not a service account key.");
    }

    public static function aliasLoop(string $project): self
    {
        return new self("The alias for Firebase project '{$project}' points back at itself.");
    }
}
