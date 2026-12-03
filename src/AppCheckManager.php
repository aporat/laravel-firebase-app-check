<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck;

use Aporat\FirebaseAppCheck\Exceptions\ProjectNotConfigured;
use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kreait\Firebase\Exception\AppCheck\FailedToVerifyAppCheckToken;
use Kreait\Firebase\Exception\AppCheck\InvalidAppCheckToken;
use Kreait\Firebase\Factory;
use LogicException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use UnexpectedValueException;

/**
 * Verifies App Check tokens against the project they claim, with cached
 * verdicts, and carries the hooks the middleware consults: which project a
 * request belongs to, when to skip the check, how to answer a rejection and
 * how to report one.
 */
class AppCheckManager
{
    private ?Closure $projectResolver = null;

    private ?Closure $skipWhen = null;

    private ?Closure $rejecter = null;

    private ?Closure $reporter = null;

    public function __construct(
        protected readonly Projects $projects,
        protected readonly Repository $config,
        protected readonly CacheFactory $cache,
        protected readonly LoggerInterface $logger,
    ) {}

    // ------------------------------------------------------------------
    // Projects
    // ------------------------------------------------------------------

    public function projects(): Projects
    {
        return $this->projects;
    }

    /**
     * Whether a request naming this project can be verified.
     */
    public function hasProject(string $project): bool
    {
        return $this->projects->has($project);
    }

    /**
     * The Admin SDK factory for a project, for whatever else you do with it
     * (deleting a Firebase user, say).
     *
     * @throws ProjectNotConfigured
     */
    public function project(string $project): Factory
    {
        return $this->projects->factory($project);
    }

    /**
     * Decide which project a request belongs to. The closure receives the
     * request and returns the project name, or null when it cannot tell.
     */
    public function resolveProjectUsing(Closure $resolver): static
    {
        $this->projectResolver = $resolver;

        return $this;
    }

    /**
     * The project a request belongs to: the resolver's answer, else the
     * configured header's value, else the configured default.
     */
    public function resolveProject(Request $request): ?string
    {
        if ($this->projectResolver !== null) {
            $resolved = ($this->projectResolver)($request);

            return is_string($resolved) && $resolved !== '' ? $resolved : null;
        }

        $header = $this->config->get('firebase-app-check.project.header');

        if (is_string($header) && $header !== '') {
            $fromHeader = trim((string) $request->headers->get($header, ''));

            if ($fromHeader !== '') {
                return $fromHeader;
            }
        }

        $default = $this->config->get('firebase-app-check.project.default');

        return is_string($default) && $default !== '' ? $default : null;
    }

    // ------------------------------------------------------------------
    // Verification
    // ------------------------------------------------------------------

    /**
     * Verify a token for a project, from cache when the same token was seen
     * before. Both verdicts are cached under the project, since a token is
     * only ever valid for the project that minted it; an outage is not.
     */
    public function verify(string $project, string $token): Verdict
    {
        if ($token === '') {
            return Verdict::invalid('The token is empty.');
        }

        $store = $this->store();
        $hash = hash('sha256', $token);
        $verifiedKey = $this->key('verified', $project, $hash);
        $failedKey = $this->key('failed', $project, $hash);

        if ($store->get($verifiedKey) === true) {
            return Verdict::verified(fromCache: true);
        }

        $cachedFailure = $store->get($failedKey);

        if (is_string($cachedFailure)) {
            return Verdict::invalid($cachedFailure, fromCache: true);
        }

        try {
            $response = $this->projects->appCheck($project)->verifyToken($token);
        } catch (FailedToVerifyAppCheckToken|InvalidAppCheckToken $e) {
            if ($this->isOutage($e)) {
                return Verdict::unavailable($e->getMessage(), $e);
            }

            $store->put($failedKey, $e->getMessage(), $this->failedTtl());

            return Verdict::invalid($e->getMessage(), exception: $e);
        } catch (Throwable $e) {
            return Verdict::unavailable($e->getMessage(), $e);
        }

        $ttl = $this->verifiedTtl($response->token->exp);

        if ($ttl > 0) {
            $store->put($verifiedKey, true, $ttl);
        }

        return Verdict::verified();
    }

    /**
     * Whether a failure the SDK reports as a bad token is really a check
     * that could not run. The SDK wraps whatever went wrong while decoding
     * in the same exception, so a failed fetch of Google's key set (a
     * transport error, a non-200 answer) or a cache store that threw looks
     * like a rejected token. A verdict on the token itself has no cause
     * (the audience or issuer check) or one of the JWT library's own
     * exceptions; anything else is ours, and must not be cached or blamed
     * on the caller.
     */
    protected function isOutage(Throwable $e): bool
    {
        if ($e instanceof InvalidAppCheckToken) {
            return false;
        }

        $cause = $e->getPrevious();

        if ($cause === null) {
            return false;
        }

        if ($cause instanceof ClientExceptionInterface) {
            return true;
        }

        // The key-set fetch reports a non-200 answer as a bare
        // UnexpectedValueException, the class the JWT verdicts extend.
        if ($cause instanceof UnexpectedValueException) {
            return str_starts_with($cause->getMessage(), 'HTTP Error: ');
        }

        return ! $cause instanceof LogicException;
    }

    /**
     * How long a freshly verified token may be served from cache: the
     * configured ceiling, or the token's own remaining life when shorter.
     * The token's hour runs from when it was minted, not from when we first
     * saw it, so a flat ceiling alone would honour a token first seen at
     * minute 55 for nearly twice its lifetime.
     */
    public function verifiedTtl(int $exp): int
    {
        return min($this->intConfig('cache.verified_ttl', 3600), $exp - time());
    }

    /**
     * Forget the cached verdicts for one token.
     */
    public function forget(string $project, string $token): void
    {
        $hash = hash('sha256', $token);

        $this->store()->forget($this->key('verified', $project, $hash));
        $this->store()->forget($this->key('failed', $project, $hash));
    }

    // ------------------------------------------------------------------
    // Enforcement hooks
    // ------------------------------------------------------------------

    /**
     * Serve a request without looking at its token when the closure returns
     * true: an allow-listed API level, a sandbox build, an internal caller.
     */
    public function skipWhen(Closure $callback): static
    {
        $this->skipWhen = $callback;

        return $this;
    }

    public function shouldSkip(Request $request): bool
    {
        return $this->skipWhen !== null && (bool) ($this->skipWhen)($request);
    }

    /**
     * Shape the response a rejected request gets. The closure receives the
     * request, the failure and the message, and returns a response.
     */
    public function rejectUsing(Closure $callback): static
    {
        $this->rejecter = $callback;

        return $this;
    }

    public function reject(Request $request, Failure $failure, ?string $message = null): Response
    {
        $message ??= $failure->message();

        if ($this->rejecter !== null) {
            $response = ($this->rejecter)($request, $failure, $message);

            if ($response instanceof Response) {
                return $response;
            }
        }

        return new JsonResponse([
            'error' => 'app_check_failed',
            'message' => $message,
        ], $this->intConfig('response.status', 404));
    }

    /**
     * Replace the log line a hard rejection writes. The closure receives
     * the request, the failure, the message and the exception, if any.
     */
    public function reportUsing(Closure $callback): static
    {
        $this->reporter = $callback;

        return $this;
    }

    public function report(Request $request, Failure $failure, ?string $message = null, ?Throwable $exception = null): void
    {
        if ($this->reporter !== null) {
            ($this->reporter)($request, $failure, $message, $exception);

            return;
        }

        $level = $this->config->get('firebase-app-check.log.level', 'error');

        $this->logger->log(is_string($level) ? $level : 'error', 'App Check rejected the request', [
            'failure' => $failure->value,
            'project' => $this->resolveProject($request),
            'method' => $request->getMethod(),
            'path' => $request->path(),
            'ip' => $request->ip(),
            'message' => $message,
            'exception' => $exception,
        ]);
    }

    // ------------------------------------------------------------------

    protected function store(): Cache
    {
        $store = $this->config->get('firebase-app-check.cache.store');

        return $this->cache->store(is_string($store) && $store !== '' ? $store : null);
    }

    protected function key(string $kind, string $project, string $hash): string
    {
        $prefix = $this->config->get('firebase-app-check.cache.prefix', 'firebase-app-check');

        return (is_string($prefix) ? $prefix : 'firebase-app-check').":{$kind}:{$project}:{$hash}";
    }

    protected function failedTtl(): int
    {
        return $this->intConfig('cache.failed_ttl', 60);
    }

    private function intConfig(string $key, int $default): int
    {
        $value = $this->config->get("firebase-app-check.{$key}", $default);

        return is_numeric($value) ? (int) $value : $default;
    }
}
