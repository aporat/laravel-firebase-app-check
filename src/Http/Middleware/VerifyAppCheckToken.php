<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck\Http\Middleware;

use Aporat\FirebaseAppCheck\AppCheckManager;
use Aporat\FirebaseAppCheck\Failure;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies the App Check token on the request against the project the
 * request belongs to.
 *
 * Enforcement is soft or hard. Soft means a missing or failed token is
 * still served, and not reported: a token can go missing on a genuine
 * install (Play Integrity quota exhaustion, a device without Play Services,
 * a cold start that raced the asynchronous token fetch), and none of those
 * is something the user can fix. Reads are soft by default (`soft_methods`);
 * any route can opt in with `firebase-app-check:soft`, meant for the launch
 * path, whose POSTs are the first thing an app sends on a cold start. Every
 * other request is hard: a bad or missing token is rejected and reported.
 *
 * A request that names no project, or a project with no credentials, is
 * rejected whatever the mode: that is a configuration problem, not an
 * attestation one, and serving it would hide the misconfiguration.
 */
class VerifyAppCheckToken
{
    /**
     * Middleware parameter that softens a route whatever its method:
     * `firebase-app-check:soft`.
     */
    public const string SOFT = 'soft';

    public function __construct(
        private readonly AppCheckManager $appCheck,
        private readonly Repository $config,
    ) {}

    /**
     * @param  string|null  $mode  `soft` to serve the request on any attestation failure regardless of method.
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        if ($this->appCheck->shouldSkip($request)) {
            return $next($request);
        }

        $project = $this->appCheck->resolveProject($request);

        if ($project === null || ! $this->appCheck->hasProject($project)) {
            $this->appCheck->report($request, Failure::UnknownProject, $project === null ? 'The request named no project.' : "Project '{$project}' is not configured.");

            return $this->appCheck->reject($request, Failure::UnknownProject);
        }

        $soft = $mode === self::SOFT || in_array($request->getMethod(), $this->softMethods(), true);

        $token = trim((string) $request->headers->get($this->header(), ''));

        if ($token === '') {
            if ($soft) {
                return $next($request);
            }

            $this->appCheck->report($request, Failure::MissingToken);

            return $this->appCheck->reject($request, Failure::MissingToken);
        }

        $verdict = $this->appCheck->verify($project, $token);

        if ($verdict->isVerified()) {
            return $next($request);
        }

        if ($soft) {
            return $next($request);
        }

        /** @var Failure $failure */
        $failure = $verdict->failure();

        $this->appCheck->report($request, $failure, $verdict->message, $verdict->exception);

        // A failed token's own message ("The token is expired.") is safe to
        // show and tells the app what to fix; an outage's is not the caller's
        // business.
        return $this->appCheck->reject($request, $failure, $failure === Failure::InvalidToken ? $verdict->message : null);
    }

    private function header(): string
    {
        $header = $this->config->get('firebase-app-check.header', 'X-Firebase-AppCheck');

        return is_string($header) && $header !== '' ? $header : 'X-Firebase-AppCheck';
    }

    /**
     * @return list<string>
     */
    private function softMethods(): array
    {
        $methods = $this->config->get('firebase-app-check.soft_methods', ['GET', 'HEAD']);

        if (! is_array($methods)) {
            return ['GET', 'HEAD'];
        }

        $upper = [];

        foreach ($methods as $method) {
            if (is_string($method) && $method !== '') {
                $upper[] = strtoupper($method);
            }
        }

        return $upper;
    }
}
