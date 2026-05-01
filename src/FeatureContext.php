<?php
declare(strict_types=1);

namespace FeatureManager;

use FeatureManager\Contract\FeatureDriverInterface;
use FeatureManager\Driver\NullDriver;

/**
 * FeatureContext
 *
 * Portable, instance-level configuration container for FeatureManager.
 *
 * Encapsulates everything that Feature normally holds as static state —
 * driver, definitions, extractors, hierarchy resolver — into a transferable
 * object that can be built once and applied wherever needed.
 *
 * Primary use cases:
 *
 * 1. Multi-tenant isolation
 *    Each tenant gets its own context pointing at its own DB connection.
 *    Feature instances created via Feature::forContext($ctx) use that context
 *    exclusively and share no static state with other tenants in the same process.
 *
 * 2. Test isolation
 *    Create a fresh context per test case — no global static resets needed.
 *
 * 3. Global bootstrap
 *    Build once and apply via Feature::useContext() to replace all static config.
 *
 * Usage:
 *   $ctx = FeatureContext::create()
 *       ->withDriver(new DatabaseDriver($pdo))
 *       ->withDefinition('weekend_mode', function($scope) { return date('N') >= 6; })
 *       ->withExtractor('user', function($u) { return $u['id'] ?? null; });
 *
 *   // Apply globally
 *   Feature::useContext($ctx);
 *
 *   // Or bind to a single isolated instance
 *   $feature = Feature::forContext($ctx, 'tenant:abc:user:5');
 *   $feature->active('billing.export'); // reads from $ctx->driver only
 *
 *   // Context-aware forUser
 *   $ctx->forUser($authUser)->active('dark_mode');
 */
class FeatureContext
{
    /** @var FeatureDriverInterface|null */
    private $driver = null;

    /** @var array<string,callable> */
    private $definitions = array();

    /** @var array<string,callable> */
    private $extractors = array();

    /** @var callable|null */
    private $scopeBuilder = null;

    /** @var callable|null */
    private $hierarchyResolver = null;

    /** @var bool */
    private $hierarchyEnabled = true;

    /** @var callable|null */
    private $defaultResolver = null;

    /**
     * Named constructor — entry point for the fluent builder.
     *
     * @return self
     */
    public static function create(): self
    {
        return new self();
    }

    // -------------------------------------------------------------------------
    // Fluent builder methods
    // -------------------------------------------------------------------------

    /**
     * Set the storage driver for this context.
     *
     * @param FeatureDriverInterface $driver
     *
     * @return self
     */
    public function withDriver(FeatureDriverInterface $driver): self
    {
        $this->driver = $driver;
        return $this;
    }

    /**
     * Register a computed feature definition.
     *
     * @param string   $name     Feature name
     * @param callable $resolver Receives scope string, returns mixed
     *
     * @return self
     */
    public function withDefinition(string $name, callable $resolver): self
    {
        $this->definitions[$name] = $resolver;
        return $this;
    }

    /**
     * Register a named scope segment extractor for forUser() calls.
     *
     * @param string   $key       Scope segment key (e.g. 'tenant', 'user', 'role')
     * @param callable $extractor Receives user array, returns string|int|null
     *
     * @return self
     */
    public function withExtractor(string $key, callable $extractor): self
    {
        $this->extractors[$key] = $extractor;
        return $this;
    }

    /**
     * Replace the full scope-building logic for forUser() calls on this context.
     *
     * @param callable $builder Receives user array, returns scope string
     *
     * @return self
     */
    public function withScopeBuilder(callable $builder): self
    {
        $this->scopeBuilder = $builder;
        return $this;
    }

    /**
     * Register a custom scope hierarchy builder for this context.
     *
     * @param callable $builder Receives scope string, returns string[]
     *
     * @return self
     */
    public function withHierarchy(callable $builder): self
    {
        $this->hierarchyResolver = $builder;
        return $this;
    }

    /**
     * Disable scope hierarchy resolution for this context.
     *
     * When called, only the exact scope is queried — no parent scopes consulted.
     *
     * @return self
     */
    public function withoutHierarchy(): self
    {
        $this->hierarchyEnabled = false;
        return $this;
    }

    /**
     * Set the default scope resolver for Feature::for() calls with no argument.
     *
     * @param callable $resolver Returns a scope string or supported array/null
     *
     * @return self
     */
    public function withDefaultScope(callable $resolver): self
    {
        $this->defaultResolver = $resolver;
        return $this;
    }

    // -------------------------------------------------------------------------
    // Context-scoped factories
    // -------------------------------------------------------------------------

    /**
     * Create a Feature instance scoped to this context.
     *
     * @param array|string|null $scopeable
     *
     * @return Feature
     */
    public function for($scopeable = null): Feature
    {
        return Feature::forContext($this, $scopeable);
    }

    /**
     * Create a Feature instance scoped to a user, using this context's
     * extractors and scope builder.
     *
     * @param array $user Full user data array
     *
     * @return Feature
     */
    public function forUser(array $user): Feature
    {
        if ($this->scopeBuilder !== null) {
            return Feature::forContext($this, ($this->scopeBuilder)($user));
        }

        $parts = array();
        foreach ($this->extractors as $key => $extractor) {
            $value = $extractor($user);
            if ($value !== null) {
                $parts[] = $key . ':' . $value;
            }
        }

        $scope = !empty($parts) ? implode(':', $parts) : 'default';

        return Feature::forContext($this, $scope);
    }

    // -------------------------------------------------------------------------
    // Getters — used internally by Feature
    // -------------------------------------------------------------------------

    /**
     * @return FeatureDriverInterface
     */
    public function getDriver(): FeatureDriverInterface
    {
        return $this->driver ?? new NullDriver();
    }

    /**
     * @return array<string,callable>
     */
    public function getDefinitions(): array
    {
        return $this->definitions;
    }

    /**
     * @return array<string,callable>
     */
    public function getExtractors(): array
    {
        return $this->extractors;
    }

    /**
     * @return callable|null
     */
    public function getScopeBuilder(): ?callable
    {
        return $this->scopeBuilder;
    }

    /**
     * @return callable|null
     */
    public function getHierarchyResolver(): ?callable
    {
        return $this->hierarchyResolver;
    }

    /**
     * @return bool
     */
    public function isHierarchyEnabled(): bool
    {
        return $this->hierarchyEnabled;
    }

    /**
     * @return callable|null
     */
    public function getDefaultResolver(): ?callable
    {
        return $this->defaultResolver;
    }
}
