<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Exceptions;

/**
 * The ID token could not be checked: the project is not configured, or
 * Firebase could not be reached. Ours, not the caller's; answer with a 5xx
 * and let them retry.
 */
final class IdTokenVerificationFailed extends FirebaseAppCheckException {}
