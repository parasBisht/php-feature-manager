<?php
declare(strict_types=1);

namespace FeatureManager\Specification;

use FeatureManager\Feature;

/**
 * AndSpecification
 *
 * Composite specification satisfied when both the left and right
 * specifications are satisfied (logical AND, short-circuits on first failure).
 *
 * Created by AbstractFeatureSpecification::and() — do not instantiate directly.
 */
class AndSpecification extends AbstractFeatureSpecification
{
    /** @var FeatureSpecificationInterface */
    private $left;

    /** @var FeatureSpecificationInterface */
    private $right;

    /**
     * @param FeatureSpecificationInterface $left
     * @param FeatureSpecificationInterface $right
     */
    public function __construct(FeatureSpecificationInterface $left, FeatureSpecificationInterface $right)
    {
        $this->left  = $left;
        $this->right = $right;
    }

    /**
     * @param Feature $feature
     *
     * @return bool
     */
    public function isSatisfiedBy(Feature $feature): bool
    {
        return $this->left->isSatisfiedBy($feature) && $this->right->isSatisfiedBy($feature);
    }
}
