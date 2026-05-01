<?php
declare(strict_types=1);

namespace FeatureManager\Specification;

use FeatureManager\Feature;

/**
 * FeatureSpecificationInterface
 *
 * Contract for composable feature flag conditions.
 *
 * Implementations encapsulate a single flag check (or a composite of checks)
 * into a named, reusable, unit-testable object. Combine via and()/or()/not()
 * on AbstractFeatureSpecification rather than nesting &&/|| inline.
 *
 * Usage:
 *   $spec = ActiveFeatureSpec::is('billing.export')
 *       ->and(ActiveFeatureSpec::is('reports.advanced'));
 *
 *   if ($spec->isSatisfiedBy(Feature::for($scope))) { ... }
 */
interface FeatureSpecificationInterface
{
    /**
     * Return true when the specification is satisfied for the given Feature instance.
     *
     * @param Feature $feature
     *
     * @return bool
     */
    public function isSatisfiedBy(Feature $feature): bool;
}
