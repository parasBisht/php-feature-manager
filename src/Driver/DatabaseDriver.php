<?php
declare(strict_types=1);

namespace FeatureManager\Driver;

use FeatureManager\Contract\CacheStoreInterface;
use FeatureManager\Contract\FeatureDriverInterface;

/**
 * DatabaseDriver
 *
 * PDO-backed feature flag driver with optional cache layer.
 *
 * Works with any database PDO supports (MySQL, PostgreSQL, SQLite, SQL Server).
 * The upsert strategy uses a SELECT → INSERT/UPDATE pattern for portability
 * across all PDO adapters without dialect-specific syntax.
 *
 * Usage:
 *   Feature::useDriver(new DatabaseDriver($pdo));
 *
 * With cache (e.g. a PSR-16 adapter or custom CacheStoreInterface):
 *   Feature::useDriver(new DatabaseDriver($pdo, $cache, 'features', 300));
 *
 * Framework-specific adapters (CakePHP, Laravel, Symfony) should implement
 * CacheStoreInterface as a thin wrapper around their native cache facade.
 */
class DatabaseDriver implements FeatureDriverInterface
{
    /** @var \PDO */
    private $pdo;

    /** @var CacheStoreInterface|null */
    private $cache;

    /** @var string */
    private $table;

    /** @var int Cache TTL in seconds; 0 = store indefinitely */
    private $cacheTtl;

    /**
     * @param \PDO                    $pdo      Active PDO connection
     * @param CacheStoreInterface|null $cache   Optional cache layer; null disables caching
     * @param string                  $table    Feature flags table name (default: 'features')
     * @param int                     $cacheTtl Cache TTL in seconds (default: 300)
     */
    public function __construct(
        \PDO $pdo,
        CacheStoreInterface $cache = null,
        string $table = 'features',
        int $cacheTtl = 300
    ) {
        $this->pdo      = $pdo;
        $this->cache    = $cache;
        $this->table    = $table;
        $this->cacheTtl = $cacheTtl;
    }

    /**
     * Load all feature flags for the given scope hierarchy.
     *
     * Fetches all matching scopes in a single query, sorts least → most specific,
     * then merges so higher-priority scopes win. Result is cached by the resolved
     * scope string to prevent repeated DB hits within the same request.
     *
     * @param string   $scope
     * @param string[] $hierarchy
     *
     * @return array<string,mixed>
     */
    public function load(string $scope, array $hierarchy): array
    {
        $cacheKey = 'feature:' . $scope;

        if ($this->cache !== null) {
            $cached = $this->cache->get($cacheKey);
            if ($cached !== null) {
                return $cached;
            }
        }

        $placeholders = implode(',', array_fill(0, count($hierarchy), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT name, value, scope FROM {$this->table} WHERE scope IN ({$placeholders})"
        );
        $stmt->execute($hierarchy);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

        // Least-specific first (default=0, …, most-specific=N) so iteration
        // naturally overwrites with higher-priority values last.
        $priority = array_flip($hierarchy);

        usort($rows, function (array $a, array $b) use ($priority) {
            $pa = $priority[$a['scope']] ?? PHP_INT_MAX;
            $pb = $priority[$b['scope']] ?? PHP_INT_MAX;
            return $pa - $pb;
        });

        $features = [];
        foreach ($rows as $row) {
            $features[$row['name']] = $this->decodeValue($row['value']);
        }

        if ($this->cache !== null) {
            $this->cache->set($cacheKey, $features, $this->cacheTtl);
        }

        return $features;
    }

    /**
     * Upsert a feature flag value.
     *
     * Uses SELECT → UPDATE/INSERT for cross-database compatibility.
     * Cache for the affected scope is invalidated after the write.
     *
     * @param string $scope
     * @param string $name
     * @param mixed  $value
     *
     * @return void
     */
    public function set(string $scope, string $name, $value): void
    {
        $encoded = (is_array($value) || is_object($value))
            ? json_encode($value)
            : (string) $value;

        $stmt = $this->pdo->prepare(
            "SELECT id FROM {$this->table} WHERE scope = :scope AND name = :name"
        );
        $stmt->execute([':scope' => $scope, ':name' => $name]);
        $existing = $stmt->fetchColumn();

        if ($existing !== false) {
            $stmt = $this->pdo->prepare(
                "UPDATE {$this->table} SET value = :value WHERE scope = :scope AND name = :name"
            );
        } else {
            $stmt = $this->pdo->prepare(
                "INSERT INTO {$this->table} (name, scope, value) VALUES (:name, :scope, :value)"
            );
        }

        $stmt->execute([':name' => $name, ':scope' => $scope, ':value' => $encoded]);

        $this->purgeCache($scope);
    }

    /**
     * Delete a single feature flag row.
     *
     * @param string $scope
     * @param string $name
     *
     * @return void
     */
    public function forget(string $scope, string $name): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->table} WHERE scope = :scope AND name = :name"
        );
        $stmt->execute([':scope' => $scope, ':name' => $name]);

        $this->purgeCache($scope);
    }

    /**
     * Delete all feature flag rows for the given scope.
     *
     * @param string $scope
     *
     * @return void
     */
    public function forgetScope(string $scope): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$this->table} WHERE scope = :scope"
        );
        $stmt->execute([':scope' => $scope]);

        $this->purgeCache($scope);
    }

    /**
     * Invalidate the cache entry for a single scope.
     *
     * Call this when the underlying DB row is modified outside the driver
     * (e.g. a direct SQL write from an admin panel or a framework ORM model).
     *
     * @param string $scope
     *
     * @return void
     */
    public function invalidate(string $scope): void
    {
        $this->purgeCache($scope);
    }

    /**
     * Flush the entire feature flag cache.
     *
     * Use sparingly — only when a global flag (scope 'default') changes,
     * since it forces every scope to be reloaded from the DB on next access.
     *
     * @return void
     */
    public function invalidateAll(): void
    {
        if ($this->cache !== null) {
            $this->cache->flush();
        }
    }

    /**
     * Decode a stored value.
     *
     * Valid JSON strings are decoded to their PHP equivalent (bool, int, array, etc.).
     * Plain strings that are not valid JSON are returned as-is.
     *
     * Override in a subclass to support custom serialisation formats
     * (msgpack, encrypted values, base64-encoded payloads, etc.).
     *
     * @param mixed $value Raw value from the database
     *
     * @return mixed
     */
    protected function decodeValue($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    /**
     * Remove the cache entry for one scope.
     *
     * @param string $scope
     *
     * @return void
     */
    private function purgeCache(string $scope): void
    {
        if ($this->cache !== null) {
            $this->cache->delete('feature:' . $scope);
        }
    }
}
