<?php
declare(strict_types=1);

namespace FeatureManager\Exception;

/**
 * ForbiddenFeatureException
 *
 * Thrown by Feature::require() when the requested feature is not active
 * for the current scope.
 *
 * Extends RuntimeException so callers can catch it without being forced to
 * handle it, while still allowing framework-level exception handlers to map
 * it to a 403 response.
 */
class ForbiddenFeatureException extends \RuntimeException
{
    /**
     * @param string $name Feature name that was required but is inactive
     */
    public function __construct(string $name)
    {
        parent::__construct("Feature '{$name}' is not enabled for this scope.");
    }
}
