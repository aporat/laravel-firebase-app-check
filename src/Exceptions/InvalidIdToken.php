<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Exceptions;

/**
 * The ID token was rejected: empty, malformed, expired, revoked, issued for
 * another project, or carrying no subject. The caller's doing; answer with
 * a 401 and ask them to sign in again.
 */
final class InvalidIdToken extends FirebaseAppCheckException {}
