<?php
declare(strict_types=1);

namespace FeatureManager\Contract;

/**
 * FeatureDriverInterface
 *
 * Storage backend contract for the FeatureManager package.
 *
 * Implement this interface to back feature flag resolution with any
 * persistence layer — relational database, key-value store, remote API, etc.
 *
 * Implementations are responsible for their own caching strategy.
 * The `invalidate` / `invalidateAll` methods allow external callers (e.g. admin
 * panels writing directly to the DB) to signal that cached state is stale.
 */
interface FeatureDriverInterface
{
    /**
     * Load all feature flags for the given scope hierarchy.
     *
     * Scopes are ordered least-specific → most-specific. Flags from higher-priority
     * scopes must overwrite those from lower-priority ones so the most specific
     * value wins.
     *
     * @param string   $scope     The fully-resolved scope string for this request
     * @param string[] $hierarchy Ordered scope list, e.g. ['default', 'tenant:abc', 'tenant:abc:user:5']
     *
     * @return array<string,mixed> Feature name → decoded value map
     */
    public function load(string $scope, array $hierarchy): array;

    /**
     * Persist a feature flag value for the given scope.
     *
     * If the flag already exists it must be updated (upsert behaviour).
     * Arrays and objects must be JSON-encoded before storage.
     *
     * @param string $scope Scope string
     * @param string $name  Feature name (e.g. 'billing.export')
     * @param mixed  $value Scalar, array, or object
     *
     * @return void
     */
    public function set(string $scope, string $name, $value): void;

    /**
     * Remove a single feature flag from the given scope.
     *
     * @param string $scope Scope string
     * @param string $name  Feature name
     *
     * @return void
     */
    public function forget(string $scope, string $name): void;

    /**
     * Remove all feature flags for the given scope.
     *
     * @param string $scope Scope string
     *
     * @return void
     */
    public function forgetScope(string $scope): void;

    /**
     * Invalidate any cached state for the given scope.
     *
     * Called by Feature::purge() when the underlying storage is modified
     * outside the driver (e.g. direct DB write from an admin panel).
     * Implementations without a separate cache layer may treat this as a no-op.
     *
     * @param string $scope Scope string
     *
     * @return void
     */
    public function invalidate(string $scope): void;

    /**
     * Invalidate all cached feature flag state managed by this driver.
     *
     * Called by Feature::purgeAll() — use sparingly, as it flushes the entire
     * feature cache (e.g. when a global 'default' flag changes).
     *
     * @return void
     */
    public function invalidateAll(): void;
}
