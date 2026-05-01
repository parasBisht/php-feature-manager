<?php
declare(strict_types=1);

namespace FeatureManager\Driver;

use FeatureManager\Contract\FeatureDriverInterface;

/**
 * ArrayDriver
 *
 * In-memory feature driver backed by a plain PHP array.
 *
 * Designed for testing — seed flag state before exercising code under test,
 * then assert on the outcome without touching any database or cache.
 * reset() between tests to prevent state leakage.
 *
 * Wired automatically by Feature::fake():
 *
 *   // All flags as booleans in the default scope
 *   $driver = Feature::fake(['dark_mode', 'beta_dashboard']);
 *
 *   // Full scope + value control
 *   $driver = Feature::fake([
 *       'default'     => ['dark_mode' => true],
 *       'user:5'      => ['beta_dashboard' => true, 'max_exports' => 50],
 *       'tenant:abc'  => ['billing.export' => false],
 *   ]);
 *
 *   // Seed more flags after the fact
 *   $driver->seed('user:5', ['new_ui' => true]);
 */
class ArrayDriver implements FeatureDriverInterface
{
    /** @var array<string,array<string,mixed>> scope → [name → value] */
    private $state = [];

    /**
     * Seed feature flags for a single scope.
     *
     * Merges with any flags already seeded for the same scope.
     *
     * @param string              $scope    Scope string (e.g. 'default', 'user:5')
     * @param array<string,mixed> $features Feature name → value map
     *
     * @return void
     */
    public function seed(string $scope, array $features): void
    {
        $this->state[$scope] = array_merge($this->state[$scope] ?? [], $features);
    }

    /**
     * Seed multiple scopes at once.
     *
     * @param array<string,array<string,mixed>> $map scope → [name → value]
     *
     * @return void
     */
    public function seedAll(array $map): void
    {
        foreach ($map as $scope => $features) {
            $this->seed((string) $scope, $features);
        }
    }

    /**
     * Wipe all in-memory state.
     *
     * Call between tests to prevent flag state from leaking across test cases.
     *
     * @return void
     */
    public function reset(): void
    {
        $this->state = [];
    }

    /**
     * Merge flags from each scope in the hierarchy, least-specific first,
     * so that higher-priority scopes overwrite lower ones.
     *
     * @param string   $scope
     * @param string[] $hierarchy
     *
     * @return array<string,mixed>
     */
    public function load(string $scope, array $hierarchy): array
    {
        $features = [];
        foreach ($hierarchy as $s) {
            if (!empty($this->state[$s])) {
                $features = array_merge($features, $this->state[$s]);
            }
        }
        return $features;
    }

    /**
     * @param string $scope
     * @param string $name
     * @param mixed  $value
     *
     * @return void
     */
    public function set(string $scope, string $name, $value): void
    {
        $this->state[$scope][$name] = $value;
    }

    /**
     * @param string $scope
     * @param string $name
     *
     * @return void
     */
    public function forget(string $scope, string $name): void
    {
        unset($this->state[$scope][$name]);
    }

    /**
     * @param string $scope
     *
     * @return void
     */
    public function forgetScope(string $scope): void
    {
        unset($this->state[$scope]);
    }

    /**
     * No-op — ArrayDriver has no separate cache layer.
     *
     * @param string $scope
     *
     * @return void
     */
    public function invalidate(string $scope): void
    {
    }

    /**
     * No-op — ArrayDriver has no separate cache layer.
     *
     * @return void
     */
    public function invalidateAll(): void
    {
    }
}
