<?php

declare(strict_types=1);

namespace Aporat\FirebaseAppCheck;

use Aporat\FirebaseAppCheck\Exceptions\ProjectNotConfigured;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Config\Repository;
use Kreait\Firebase\Contract\AppCheck;
use Kreait\Firebase\Contract\Auth;
use Kreait\Firebase\Factory;
use Symfony\Component\Cache\Adapter\Psr16Adapter;

/**
 * The Firebase projects under `firebase-app-check.projects`, each resolved
 * to an Admin SDK factory on first use and kept for the life of the
 * process. Credentials may be a key file path, the key file's JSON, or the
 * decoded array; a string entry is an alias for another project.
 */
class Projects
{
    /** @var array<string, Factory> */
    private array $factories = [];

    public function __construct(
        private readonly Repository $config,
        private readonly CacheFactory $cache,
    ) {}

    /**
     * The configured project names, aliases included.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(strval(...), array_keys($this->entries()));
    }

    /**
     * Whether the project is configured with a usable service account.
     */
    public function has(string $project): bool
    {
        try {
            return $this->credentials($project) !== null;
        } catch (ProjectNotConfigured) {
            return false;
        }
    }

    /**
     * The `project_id` of the project's service account, or null when the
     * project is not configured.
     */
    public function projectId(string $project): ?string
    {
        if (! $this->has($project)) {
            return null;
        }

        $id = $this->credentials($project)['project_id'] ?? null;

        return is_scalar($id) ? (string) $id : null;
    }

    /**
     * The project's decoded service account, or null when it has none.
     *
     * @return array<string, mixed>|null
     *
     * @throws ProjectNotConfigured when an alias loops
     */
    public function credentials(string $project): ?array
    {
        $entry = $this->entry($project);

        if ($entry === null) {
            return null;
        }

        $value = $entry['credentials'] ?? null;

        if (is_string($value)) {
            $value = trim($value);

            if ($value === '') {
                return null;
            }

            if (! str_starts_with($value, '{')) {
                if (! is_file($value) || ! is_readable($value)) {
                    return null;
                }

                $value = (string) file_get_contents($value);
            }

            $value = json_decode($value, true);
        }

        if (! is_array($value) || ($value['type'] ?? null) !== 'service_account') {
            return null;
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * An Admin SDK factory for the project, memoised.
     *
     * @throws ProjectNotConfigured
     */
    public function factory(string $project): Factory
    {
        $name = $this->canonical($project);

        if (isset($this->factories[$name])) {
            return $this->factories[$name];
        }

        $credentials = $this->credentials($name);

        if ($credentials === null) {
            throw $this->entry($name) === null
                ? ProjectNotConfigured::missing($project)
                : ProjectNotConfigured::invalidCredentials($project);
        }

        $factory = (new Factory)->withServiceAccount($credentials);

        // Google's public signing keys are cached between requests so token
        // verification does not refetch them every time. The SDK keeps two
        // caches, one for the ID-token certificates and one for the App
        // Check key set, and each falls back to process memory on its own,
        // so both are pointed at the store. Laravel's PSR-6 bridge needs
        // symfony/cache; without it the keys live for the process only.
        if (class_exists(Psr16Adapter::class)) {
            $cache = new Psr16Adapter($this->cache->store($this->cacheStore()));

            $factory = $factory->withVerifierCache($cache)->withKeySetCache($cache);
        }

        return $this->factories[$name] = $factory;
    }

    /**
     * @throws ProjectNotConfigured
     */
    public function appCheck(string $project): AppCheck
    {
        return $this->factory($project)->createAppCheck();
    }

    /**
     * @throws ProjectNotConfigured
     */
    public function auth(string $project): Auth
    {
        return $this->factory($project)->createAuth();
    }

    /**
     * Forget every memoised factory, so a configuration change is picked up.
     */
    public function flush(): void
    {
        $this->factories = [];
    }

    /**
     * The name an alias ultimately points at.
     *
     * @throws ProjectNotConfigured when the alias chain loops
     */
    public function canonical(string $project): string
    {
        $entries = $this->entries();
        $seen = [];

        while (is_string($entries[$project] ?? null)) {
            if (isset($seen[$project])) {
                throw ProjectNotConfigured::aliasLoop($project);
            }

            $seen[$project] = true;
            $project = $entries[$project];
        }

        return $project;
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws ProjectNotConfigured when an alias loops
     */
    private function entry(string $project): ?array
    {
        $entry = $this->entries()[$this->canonical($project)] ?? null;

        if (! is_array($entry)) {
            return null;
        }

        /** @var array<string, mixed> $entry */
        return $entry;
    }

    /**
     * @return array<string, mixed>
     */
    private function entries(): array
    {
        $entries = $this->config->get('firebase-app-check.projects', []);

        return is_array($entries) ? $entries : [];
    }

    private function cacheStore(): ?string
    {
        $store = $this->config->get('firebase-app-check.cache.store');

        return is_string($store) && $store !== '' ? $store : null;
    }
}
