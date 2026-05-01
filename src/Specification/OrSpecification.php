<?php
declare(strict_types=1);

namespace FeatureManager\Specification;

use FeatureManager\Feature;

/**
 * OrSpecification
 *
 * Composite specification satisfied when at least one of the left or right
 * specifications is satisfied (logical OR, short-circuits on first success).
 *
 * Created by AbstractFeatureSpecification::or() — do not instantiate directly.
 */
class OrSpecification extends AbstractFeatureSpecification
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
        return $this->left->isSatisfiedBy($feature) || $this->right->isSatisfiedBy($feature);
    }
}
