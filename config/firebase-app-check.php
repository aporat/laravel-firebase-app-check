<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Firebase projects
    |--------------------------------------------------------------------------
    |
    | One entry per name a request can resolve to (see `project` below). The
    | credentials are a Firebase Admin SDK service account, given as the path
    | to the key file, the key file's JSON as a string, or the decoded array.
    | A string value instead of an array is an alias: that name is served by
    | the entry it points at, so two apps sharing one Firebase project list
    | the credentials once.
    |
    |   'projects' => [
    |       'default' => ['credentials' => env('FIREBASE_CREDENTIALS')],
    |       'MyAppIOS' => ['credentials' => env('MY_APP_FIREBASE_SERVICE_ACCOUNT_JSON')],
    |       'MyAppAndroid' => 'MyAppIOS',
    |   ],
    |
    */

    'projects' => [
        'default' => [
            'credentials' => env('FIREBASE_CREDENTIALS', env('GOOGLE_APPLICATION_CREDENTIALS')),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Which project a request belongs to
    |--------------------------------------------------------------------------
    |
    | When `header` is set and the request carries it, its value names the
    | project; otherwise `default` does. A multi-app API that identifies the
    | calling app with a header (X-App-Name, say) keys its projects by those
    | values. For finer control, `AppCheck::resolveProjectUsing()` takes a
    | closure that receives the request and returns the name, or null.
    |
    */

    'project' => [
        'header' => env('FIREBASE_APP_CHECK_PROJECT_HEADER'),
        'default' => env('FIREBASE_APP_CHECK_PROJECT', 'default'),
    ],

    /*
    |--------------------------------------------------------------------------
    | The App Check token header
    |--------------------------------------------------------------------------
    |
    | Where the Firebase client SDKs put the token. Change it only if your
    | apps send it somewhere else.
    |
    */

    'header' => 'X-Firebase-AppCheck',

    /*
    |--------------------------------------------------------------------------
    | Soft enforcement
    |--------------------------------------------------------------------------
    |
    | Requests with these methods are served even when their token is missing
    | or invalid; the failure is not reported either. A token can go missing
    | on a genuine install (Play Integrity quota, a device without Play
    | Services, a cold start that raced the asynchronous token fetch), and
    | refusing such a caller a read helps nobody. Every other method stays
    | hard-enforced. A route can opt in regardless of method by taking the
    | middleware as `firebase-app-check:soft`.
    |
    */

    'soft_methods' => ['GET', 'HEAD'],

    /*
    |--------------------------------------------------------------------------
    | Verdict cache
    |--------------------------------------------------------------------------
    |
    | A token is immutable and short-lived, so its verdict is cached and the
    | RSA verification runs once per token rather than once per request.
    | `verified_ttl` caps how long a good token is honoured from cache, in
    | seconds, whatever its own expiry says (App Check tokens can live up to
    | seven days). `failed_ttl` is how long a bad token is remembered: it
    | cannot become valid, but a minute keeps a client that swapped in a new
    | token from stalling. Verdicts are keyed by project, so a token verified
    | for one project never vouches for another. `store` null means the
    | default cache store.
    |
    */

    'cache' => [
        'store' => env('FIREBASE_APP_CHECK_CACHE_STORE'),
        'prefix' => 'firebase-app-check',
        'verified_ttl' => 3600,
        'failed_ttl' => 60,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rejections
    |--------------------------------------------------------------------------
    |
    | The HTTP status of a rejected request. 404 by default, so a caller
    | probing the API cannot tell an attestation failure from a missing
    | route; use 401 or 403 if you would rather be explicit. The body is
    | `{"error": "app_check_failed", "message": "..."}`; replace it with
    | `AppCheck::rejectUsing()`.
    |
    */

    'response' => [
        'status' => 404,
    ],

    /*
    |--------------------------------------------------------------------------
    | Reporting
    |--------------------------------------------------------------------------
    |
    | Every hard rejection is logged once, at this level, on this channel
    | (null for the default). Soft-served failures are not logged: a line
    | per cold start buries the rejections that need eyes. Replace the
    | writer with `AppCheck::reportUsing()`.
    |
    */

    'log' => [
        'channel' => env('FIREBASE_APP_CHECK_LOG_CHANNEL'),
        'level' => 'error',
    ],

    /*
    |--------------------------------------------------------------------------
    | ID-token sign-in
    |--------------------------------------------------------------------------
    |
    | Options for `IdTokenVerifier`: the clock skew tolerated between Firebase
    | and this server, in seconds, and whether to ask Firebase if the token
    | was revoked (one extra API call per sign-in).
    |
    */

    'id_tokens' => [
        'leeway' => 60,
        'check_revoked' => false,
    ],

];
