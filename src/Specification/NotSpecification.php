<?php
declare(strict_types=1);

namespace FeatureManager\Specification;

use FeatureManager\Feature;

/**
 * NotSpecification
 *
 * Decorator specification satisfied when the wrapped specification is NOT satisfied.
 *
 * Created by AbstractFeatureSpecification::not() — do not instantiate directly.
 */
class NotSpecification extends AbstractFeatureSpecification
{
    /** @var FeatureSpecificationInterface */
    private $inner;

    /**
     * @param FeatureSpecificationInterface $inner
     */
    public function __construct(FeatureSpecificationInterface $inner)
    {
        $this->inner = $inner;
    }

    /**
     * @param Feature $feature
     *
     * @return bool
     */
    public function isSatisfiedBy(Feature $feature): bool
    {
        return !$this->inner->isSatisfiedBy($feature);
    }
}
