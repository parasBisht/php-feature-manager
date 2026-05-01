<?php
declare(strict_types=1);

namespace FeatureManager\Specification;

/**
 * AbstractFeatureSpecification
 *
 * Base class that provides and(), or(), not() combinators to all concrete
 * specification classes. Subclass this and implement isSatisfiedBy() to
 * create a new specification.
 *
 * Example:
 *   class PremiumPlanSpec extends AbstractFeatureSpecification {
 *       public function isSatisfiedBy(Feature $feature): bool {
 *           return $feature->active('premium') && $feature->active('verified');
 *       }
 *   }
 *
 *   $spec = (new PremiumPlanSpec())
 *       ->and(ActiveFeatureSpec::is('dark_mode'))
 *       ->or(ActiveFeatureSpec::is('beta_access'));
 */
abstract class AbstractFeatureSpecification implements FeatureSpecificationInterface
{
    /**
     * Combine with another specification using logical AND (short-circuits).
     *
     * Both specifications must be satisfied.
     *
     * @param FeatureSpecificationInterface $other
     *
     * @return AndSpecification
     */
    public function and(FeatureSpecificationInterface $other): AndSpecification
    {
        return new AndSpecification($this, $other);
    }

    /**
     * Combine with another specification using logical OR (short-circuits).
     *
     * At least one specification must be satisfied.
     *
     * @param FeatureSpecificationInterface $other
     *
     * @return OrSpecification
     */
    public function or(FeatureSpecificationInterface $other): OrSpecification
    {
        return new OrSpecification($this, $other);
    }

    /**
     * Negate this specification.
     *
     * Satisfied when this specification is NOT satisfied.
     *
     * @return NotSpecification
     */
    public function not(): NotSpecification
    {
        return new NotSpecification($this);
    }
}
