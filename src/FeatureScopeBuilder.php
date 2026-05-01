<?php
declare(strict_types=1);

namespace FeatureManager;

use FeatureManager\Exception\ForbiddenFeatureException;

/**
 * FeatureScopeBuilder
 *
 * Fluent builder for feature flag scope strings.
 *
 * Segments are stored in insertion order — call order controls scope specificity.
 * Any key name is valid; the built-in convenience methods (tenant, location, user,
 * role) are thin wrappers around the generic segment() method.
 *
 * Always obtained via Feature::build() or Feature::forTenant():
 *   Feature::build()->role('admin')->active('reports.advanced')
 *   Feature::build()->location(5)->user(3)->value('max_exports', 100)
 *   Feature::forTenant($uuid)->location($locId)->user($userId)->require('billing.export')
 *
 * Subclasses can override build() to return a custom Feature subtype:
 *   class MyBuilder extends FeatureScopeBuilder {
 *       protected function build(): Feature {
 *           return MyFeature::for($this->scope());
 *       }
 *   }
 */
class FeatureScopeBuilder
{
    /** @var array<string,string|int> Ordered scope segments: key → value */
    private $segments = [];

    /**
     * @param array<string,string|int> $parts Optional initial segments (key → value)
     */
    public function __construct(array $parts = [])
    {
        foreach ($parts as $key => $value) {
            if ($value !== null) {
                $this->segments[(string) $key] = $value;
            }
        }
    }

    // -------------------------------------------------------------------------
    // Fluent scope setters
    // -------------------------------------------------------------------------

    /**
     * Append a named scope segment.
     *
     * If the key already exists its value is updated in-place (preserving
     * insertion order), so double-calling segment('role', 'manager') after
     * segment('role', 'admin') yields 'role:manager' not a duplicate.
     *
     * @param string     $key   Segment key (e.g. 'tenant', 'location', 'plan')
     * @param string|int $value Segment value
     *
     * @return self
     */
    public function segment(string $key, $value): self
    {
        $this->segments[$key] = $value;
        return $this;
    }

    /**
     * Set the tenant segment.
     *
     * Produces: tenant:{uuid} as the leading scope segment.
     *
     * @param string $uuid Tenant UUID or identifier
     *
     * @return self
     */
    public function tenant(string $uuid): self
    {
        return $this->segment('tenant', $uuid);
    }

    /**
     * Set the location segment.
     *
     * @param int|string $id Location identifier
     *
     * @return self
     */
    public function location($id): self
    {
        return $this->segment('location', $id);
    }

    /**
     * Set the user segment.
     *
     * @param int|string $id User identifier
     *
     * @return self
     */
    public function user($id): self
    {
        return $this->segment('user', $id);
    }

    /**
     * Set the role segment.
     *
     * @param string $name Role name (e.g. 'admin', 'publisher')
     *
     * @return self
     */
    public function role(string $name): self
    {
        return $this->segment('role', $name);
    }

    // -------------------------------------------------------------------------
    // Read proxies
    // -------------------------------------------------------------------------

    /**
     * Check if a feature is active for the built scope.
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function active(string $name): bool
    {
        return $this->build()->active($name);
    }

    /**
     * Alias for active().
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function isActive(string $name): bool
    {
        return $this->build()->isActive($name);
    }

    /**
     * Check if a feature is inactive for the built scope.
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function inactive(string $name): bool
    {
        return $this->build()->inactive($name);
    }

    /**
     * Get a feature's stored value for the built scope.
     *
     * @param string $name    Feature name
     * @param mixed  $default Returned when feature is absent
     *
     * @return mixed
     */
    public function value(string $name, $default = null)
    {
        return $this->build()->value($name, $default);
    }

    /**
     * Alias for value().
     *
     * @param string $name    Feature name
     * @param mixed  $default Returned when feature is absent
     *
     * @return mixed
     */
    public function getValue(string $name, $default = null)
    {
        return $this->build()->getValue($name, $default);
    }

    /**
     * Enforce feature access — throws ForbiddenFeatureException when inactive.
     *
     * @param string $name Feature name
     *
     * @throws ForbiddenFeatureException
     *
     * @return void
     */
    public function require(string $name): void
    {
        $this->build()->require($name);
    }

    /**
     * Execute a callback when the feature is active.
     *
     * @param string        $name      Feature name
     * @param callable      $callback  Executed when active
     * @param callable|null $otherwise Executed when inactive (optional)
     *
     * @return mixed
     */
    public function when(string $name, callable $callback, callable $otherwise = null)
    {
        return $this->build()->when($name, $callback, $otherwise);
    }

    /**
     * Return true if at least one of the given features is active.
     *
     * @param string[] $names Feature names
     *
     * @return bool
     */
    public function activeAny(array $names): bool
    {
        return $this->build()->activeAny($names);
    }

    /**
     * Return true only if all given features are active.
     *
     * @param string[] $names Feature names
     *
     * @return bool
     */
    public function activeAll(array $names): bool
    {
        return $this->build()->activeAll($names);
    }

    /**
     * Return a map of feature name → bool for the given names.
     *
     * @param string[] $names Feature names
     *
     * @return array<string,bool>
     */
    public function all(array $names): array
    {
        return $this->build()->all($names);
    }

    /**
     * Return a map of feature name → value for the given names.
     *
     * @param string[] $names Feature names
     *
     * @return array<string,mixed>
     */
    public function values(array $names): array
    {
        return $this->build()->values($names);
    }

    // -------------------------------------------------------------------------
    // Write proxies
    // -------------------------------------------------------------------------

    /**
     * Activate a feature flag for the built scope.
     *
     * @param string $name  Feature name
     * @param mixed  $value Value to store (default true)
     *
     * @return bool
     */
    public function activate(string $name, $value = true): bool
    {
        return $this->build()->activate($name, $value);
    }

    /**
     * Deactivate a feature flag for the built scope.
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function deactivate(string $name): bool
    {
        return $this->build()->deactivate($name);
    }

    /**
     * Alias for deactivate().
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function forget(string $name): bool
    {
        return $this->build()->forget($name);
    }

    // -------------------------------------------------------------------------
    // Scope inspection
    // -------------------------------------------------------------------------

    /**
     * Return the resolved scope string for the current builder state.
     *
     * Segments are emitted in insertion order. An empty builder returns 'default'.
     *
     * @return string
     */
    public function scope(): string
    {
        if (empty($this->segments)) {
            return 'default';
        }

        $parts = [];
        foreach ($this->segments as $key => $value) {
            $parts[] = $key . ':' . $value;
        }

        return implode(':', $parts);
    }

    // -------------------------------------------------------------------------
    // Protected build hook
    // -------------------------------------------------------------------------

    /**
     * Build a Feature instance from the current scope state.
     *
     * Override in a subclass to return a custom Feature subtype:
     *   protected function build(): Feature {
     *       return MyFeature::for($this->scope());
     *   }
     *
     * @return Feature
     */
    protected function build(): Feature
    {
        return Feature::for($this->scope());
    }
}
