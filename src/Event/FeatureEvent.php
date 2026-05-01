<?php
declare(strict_types=1);

namespace FeatureManager\Event;

/**
 * FeatureEvent
 *
 * Immutable value object representing a feature flag state change.
 *
 * Created by Feature::for($scope)->activate() and ->deactivate() and
 * dispatched through FeatureEventDispatcher to all registered listeners.
 *
 * Attach listeners externally rather than modifying Feature — the class
 * stays closed for modification while remaining open for extension.
 *
 * Usage:
 *   $dispatcher->listen(FeatureEvent::ACTIVATED, function(FeatureEvent $e) {
 *       AuditLog::write("Flag {$e->name} activated for scope {$e->scope}");
 *   });
 */
final class FeatureEvent
{
    /** Fired when a feature flag is activated (set to any value). */
    const ACTIVATED = 'feature.activated';

    /** Fired when a feature flag is deactivated (removed). */
    const DEACTIVATED = 'feature.deactivated';

    /** @var string One of the ACTIVATED / DEACTIVATED constants */
    public $type;

    /** @var string The scope the flag was written to */
    public $scope;

    /** @var string The feature flag name */
    public $name;

    /** @var mixed The value written; null for deactivated events */
    public $value;

    /** @var \DateTimeImmutable Timestamp of the change */
    public $occurredAt;

    private function __construct(string $type, string $scope, string $name, $value)
    {
        $this->type       = $type;
        $this->scope      = $scope;
        $this->name       = $name;
        $this->value      = $value;
        $this->occurredAt = new \DateTimeImmutable();
    }

    /**
     * Create an ACTIVATED event.
     *
     * @param string $scope
     * @param string $name
     * @param mixed  $value
     *
     * @return self
     */
    public static function activated(string $scope, string $name, $value): self
    {
        return new self(self::ACTIVATED, $scope, $name, $value);
    }

    /**
     * Create a DEACTIVATED event.
     *
     * @param string $scope
     * @param string $name
     *
     * @return self
     */
    public static function deactivated(string $scope, string $name): self
    {
        return new self(self::DEACTIVATED, $scope, $name, null);
    }
}
