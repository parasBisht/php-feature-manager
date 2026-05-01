<?php
declare(strict_types=1);

namespace FeatureManager\Value;

/**
 * Scope
 *
 * Immutable value object representing a feature flag scope string.
 *
 * A scope is a colon-delimited sequence of key:value segment pairs:
 *   'default'                       global baseline
 *   'user:5'                        single-segment
 *   'tenant:abc:location:5:user:3'  three-segment (most specific)
 *
 * Exposes structural operations that would otherwise require repeated string
 * manipulation at each call site — parent traversal, hierarchy building,
 * specificity comparison, and immutable segment appending.
 *
 * Usage:
 *   Scope::base()                          → Scope('default')
 *   Scope::of('tenant:abc:user:5')         → Scope('tenant:abc:user:5')
 *   $scope->parent()                       → Scope('tenant:abc')
 *   $scope->hierarchy()                    → [Scope('default'), Scope('tenant:abc'), Scope('tenant:abc:user:5')]
 *   $scope->depth()                        → 2
 *   $scope->withSegment('role', 'admin')   → Scope('tenant:abc:user:5:role:admin')
 *   $scope->isMoreSpecificThan($other)     → bool
 *   $scope->equals($other)                 → bool
 *   (string) $scope                        → 'tenant:abc:user:5'
 *   Feature::for(Scope::of('user:5'))      → accepted by Feature::for()
 */
final class Scope
{
    /** @var string */
    private $raw;

    /** @var array<string,string|int> Ordered key → value pairs */
    private $segments;

    private function __construct(string $raw)
    {
        $this->raw      = $raw;
        $this->segments = ($raw === 'default') ? array() : $this->parse($raw);
    }

    /**
     * Create a Scope from a raw scope string.
     *
     * @param string $raw
     *
     * @return self
     */
    public static function of(string $raw): self
    {
        return new self($raw);
    }

    /**
     * Create the global base scope ('default').
     *
     * @return self
     */
    public static function base(): self
    {
        return new self('default');
    }

    /**
     * Return the raw scope string.
     *
     * @return string
     */
    public function raw(): string
    {
        return $this->raw;
    }

    /**
     * Return the parsed key → value segment map in insertion order.
     *
     * @return array<string,string|int>
     */
    public function segments(): array
    {
        return $this->segments;
    }

    /**
     * Return the number of segment pairs (specificity depth).
     *
     * 'default'                → 0
     * 'user:5'                 → 1
     * 'tenant:abc:user:5'      → 2
     *
     * @return int
     */
    public function depth(): int
    {
        return count($this->segments);
    }

    /**
     * Return a new Scope with an additional segment appended.
     *
     * If the key already exists its value is updated in-place, preserving
     * insertion order — consistent with FeatureScopeBuilder::segment().
     *
     * @param string     $key
     * @param string|int $value
     *
     * @return self
     */
    public function withSegment(string $key, $value): self
    {
        $segments       = $this->segments;
        $segments[$key] = $value;

        return self::fromSegments($segments);
    }

    /**
     * Return the immediate parent scope, or null when already at 'default'.
     *
     * 'tenant:abc:user:5' → Scope('tenant:abc')
     * 'tenant:abc'        → Scope('default')
     * 'default'           → null
     *
     * @return self|null
     */
    public function parent(): ?self
    {
        if (empty($this->segments)) {
            return null;
        }

        $segments = $this->segments;
        array_pop($segments);

        return empty($segments) ? self::base() : self::fromSegments($segments);
    }

    /**
     * Return the full scope hierarchy from least to most specific.
     *
     * Scope::of('tenant:abc:user:5')->hierarchy()
     *   → [Scope('default'), Scope('tenant:abc'), Scope('tenant:abc:user:5')]
     *
     * @return self[]
     */
    public function hierarchy(): array
    {
        $chain  = array();
        $cursor = $this;

        while ($cursor !== null) {
            array_unshift($chain, $cursor);
            $cursor = $cursor->parent();
        }

        return $chain;
    }

    /**
     * Return true when this scope is strictly more specific than $other.
     *
     * @param self $other
     *
     * @return bool
     */
    public function isMoreSpecificThan(self $other): bool
    {
        return $this->depth() > $other->depth();
    }

    /**
     * Return true when both scopes represent the same scope string.
     *
     * @param self $other
     *
     * @return bool
     */
    public function equals(self $other): bool
    {
        return $this->raw === $other->raw;
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->raw;
    }

    /**
     * Build a Scope from an ordered key → value segment map.
     *
     * @param array<string,string|int> $segments
     *
     * @return self
     */
    private static function fromSegments(array $segments): self
    {
        $parts = array();
        foreach ($segments as $key => $value) {
            $parts[] = $key . ':' . $value;
        }

        return new self(implode(':', $parts));
    }

    /**
     * Parse a raw scope string into an ordered key → value map.
     *
     * @param string $raw
     *
     * @return array<string,string|int>
     */
    private function parse(string $raw): array
    {
        $parts    = explode(':', $raw);
        $segments = array();

        for ($i = 0, $len = count($parts); $i < $len - 1; $i += 2) {
            $segments[$parts[$i]] = $parts[$i + 1];
        }

        return $segments;
    }
}
