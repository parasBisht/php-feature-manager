<?php
declare(strict_types=1);

namespace FeatureManager\Driver;

use FeatureManager\Contract\FeatureDriverInterface;

/**
 * NullDriver
 *
 * A no-op feature driver — all flags are inactive, all writes are discarded.
 *
 * Use cases:
 *  - CI environments where no feature flag DB exists
 *  - Applications that want all flags off by default with no infrastructure
 *  - Unit tests that should not be affected by feature flag state at all
 *    (use ArrayDriver when you need to control specific flag values)
 *
 * Registered automatically as the default driver when no driver has been
 * configured via Feature::useDriver().
 */
class NullDriver implements FeatureDriverInterface
{
    /**
     * Always returns an empty map — no flags are active.
     *
     * @param string   $scope
     * @param string[] $hierarchy
     *
     * @return array<string,mixed>
     */
    public function load(string $scope, array $hierarchy): array
    {
        return [];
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
    }

    /**
     * @param string $scope
     * @param string $name
     *
     * @return void
     */
    public function forget(string $scope, string $name): void
    {
    }

    /**
     * @param string $scope
     *
     * @return void
     */
    public function forgetScope(string $scope): void
    {
    }

    /**
     * @param string $scope
     *
     * @return void
     */
    public function invalidate(string $scope): void
    {
    }

    /**
     * @return void
     */
    public function invalidateAll(): void
    {
    }
}
