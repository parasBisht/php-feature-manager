<?php
declare(strict_types=1);

namespace FeatureManager\Specification;

use FeatureManager\Feature;

/**
 * ActiveFeatureSpec
 *
 * Specification satisfied when the named feature flag is active.
 *
 * The primary building block for composing feature conditions. Use the static
 * factory is() to keep call sites readable and chain combinators freely.
 *
 * Examples:
 *   // Both flags must be active
 *   ActiveFeatureSpec::is('billing.export')
 *       ->and(ActiveFeatureSpec::is('reports.advanced'))
 *       ->isSatisfiedBy(Feature::for($scope));
 *
 *   // Flag must be inactive
 *   ActiveFeatureSpec::is('legacy_ui')
 *       ->not()
 *       ->isSatisfiedBy(Feature::for($scope));
 *
 *   // Either export flag is acceptable, but billing must also be active
 *   ActiveFeatureSpec::is('export')
 *       ->or(ActiveFeatureSpec::is('legacy_export'))
 *       ->and(ActiveFeatureSpec::is('billing'))
 *       ->isSatisfiedBy(Feature::for($scope));
 */
class ActiveFeatureSpec extends AbstractFeatureSpecification
{
    /** @var string */
    private $name;

    private function __construct(string $name)
    {
        $this->name = $name;
    }

    /**
     * Named constructor.
     *
     * @param string $name Feature flag name
     *
     * @return self
     */
    public static function is(string $name): self
    {
        return new self($name);
    }

    /**
     * @param Feature $feature
     *
     * @return bool
     */
    public function isSatisfiedBy(Feature $feature): bool
    {
        return $feature->active($this->name);
    }
}
