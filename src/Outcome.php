<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck;

enum Outcome: string
{
    /** The token is genuine and belongs to the project. */
    case Verified = 'verified';

    /** The token itself failed: a settled verdict that is cached. */
    case Invalid = 'invalid';

    /** Verification could not run: nothing is cached and the next request tries again. */
    case Unavailable = 'unavailable';
}
