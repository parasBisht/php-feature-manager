<?php
declare(strict_types=1);

namespace FeatureManager;

use FeatureManager\Contract\FeatureDriverInterface;
use FeatureManager\Driver\ArrayDriver;
use FeatureManager\Driver\NullDriver;
use FeatureManager\Event\FeatureEvent;
use FeatureManager\Event\FeatureEventDispatcher;
use FeatureManager\Exception\ForbiddenFeatureException;
use FeatureManager\FeatureContext;
use FeatureManager\FeatureScopeBuilder;
use FeatureManager\Value\Scope;

/**
 * Feature
 *
 * Scope-aware feature flag resolver.
 *
 * Framework-agnostic, zero dependencies, PHP 7.1+.
 *
 * Resolution layers (fastest → slowest):
 *   1. Request-level in-memory cache ($this->memory)
 *   2. Computed definition registered via define()
 *   3. Driver (DB + shared cache, or in-memory for tests)
 *
 * Scope hierarchy (generic, least → most specific):
 *   'default'                         global baseline
 *   'role:admin'                      role-level override
 *   'location:5'                      location-level override
 *   'location:5:user:3'               user at location
 *   'tenant:abc'                      tenant-wide (SaaS)
 *   'tenant:abc:location:5:user:3'    user at location within tenant (SaaS)
 *
 * Tenant support is opt-in — single-tenant apps never need to mention tenant.
 *
 * Factory examples:
 *   Feature::for('default')
 *   Feature::for('user:5')
 *   Feature::for(Scope::of('user:5'))
 *   Feature::for(['User' => ['id' => 5]])
 *   Feature::forUser($authUser)
 *   Feature::build()->role('admin')->active('reports.advanced')
 *   Feature::forTenant($uuid)->location($locId)->user($userId)->active('billing.export')
 *   Feature::forContext($ctx, 'tenant:abc:user:5')   // isolated context (multi-tenant)
 *
 * Static shortcuts (uses default scope resolver):
 *   Feature::check('dark_mode')
 *   Feature::get('max_exports', 100)
 *   Feature::activateForEveryone('maintenance_mode')
 *
 * Specifications (composable flag conditions):
 *   ActiveFeatureSpec::is('billing.export')
 *       ->and(ActiveFeatureSpec::is('reports.advanced'))
 *       ->isSatisfiedBy(Feature::for($scope))
 *
 * Events (audit trail, cache-busting, webhooks):
 *   Feature::useDispatcher($dispatcher);  // listeners fire on every activate/deactivate
 *
 * Test helper:
 *   $driver = Feature::fake(['dark_mode', 'beta_ui']);
 *   $driver = Feature::fake(['default' => ['dark_mode' => true], 'user:5' => ['beta_ui' => false]]);
 *
 * NOTE: This class is NOT authorization. Controllers must enforce permissions separately.
 */
class Feature
{
    // -------------------------------------------------------------------------
    // Static state
    // -------------------------------------------------------------------------

    /** @var array<string,callable> Computed feature definitions registered via define() */
    private static $definitions = [];

    /** @var callable|null Default scope resolver used when for() is called with no argument */
    private static $defaultResolver = null;

    /** @var callable|null Fully replaces extractor-based scope building in forUser() */
    private static $scopeBuilder = null;

    /** @var callable|null Custom hierarchy builder; overrides buildScopeHierarchy() when set */
    private static $hierarchyResolver = null;

    /** @var bool Whether to resolve parent scopes in the hierarchy */
    private static $hierarchyEnabled = true;

    /** @var array<string,callable> Named scope segment extractors used by forUser() */
    private static $extractors = [];

    /** @var FeatureDriverInterface|null Lazily initialised to NullDriver when first accessed */
    private static $driver = null;

    /** @var FeatureEventDispatcher|null Dispatches activate/deactivate events when set */
    private static $dispatcher = null;

    // -------------------------------------------------------------------------
    // Instance state
    // -------------------------------------------------------------------------

    /** @var string Resolved flat scope string for this instance */
    private $scope;

    /** @var array<string,mixed> Request-level in-memory cache keyed by feature name */
    private $memory = [];

    /** @var array<string,mixed>|null Full preloaded feature map; null until first load() */
    private $features = null;

    /** @var FeatureContext|null Per-instance context; null = use static defaults */
    private $context = null;

    /**
     * Private constructor — use factory methods.
     *
     * @param string $scope Resolved flat scope string
     */
    private function __construct(string $scope)
    {
        $this->scope = $scope;
    }

    // -------------------------------------------------------------------------
    // Factory methods
    // -------------------------------------------------------------------------

    /**
     * Create a Feature instance from any supported scope input.
     *
     * Accepts:
     *   null   → uses defaultResolver if configured, otherwise 'default'
     *   string → used as-is ('default', 'user:5', 'tenant:abc:location:5:user:3', …)
     *   array  → resolved via resolveScopeFromArray()
     *
     * Uses late static binding so subclasses return their own type.
     *
     * @param array|string|null $scopeable
     *
     * @return static
     */
    public static function for($scopeable = null): self
    {
        if ($scopeable === null && self::$defaultResolver !== null) {
            $scopeable = (self::$defaultResolver)();
        }

        return new static(static::resolveScope($scopeable));
    }

    /**
     * Create a Feature instance from a user array.
     *
     * Uses the registered scope builder when set, otherwise combines all
     * registered extractors into a compound scope string.
     * Falls back to 'default' when no extractors are configured.
     *
     * @param array $user Full user data array (e.g. from an auth component)
     *
     * @return static
     */
    public static function forUser(array $user): self
    {
        if (self::$scopeBuilder !== null) {
            return new static((self::$scopeBuilder)($user));
        }

        $parts = [];
        foreach (self::$extractors as $key => $extractor) {
            $value = $extractor($user);
            if ($value !== null) {
                $parts[] = $key . ':' . $value;
            }
        }

        return new static(!empty($parts) ? implode(':', $parts) : 'default');
    }

    /**
     * Begin a fluent tenant-scoped builder.
     *
     * Convenience shorthand for SaaS applications. Equivalent to:
     *   Feature::build()->tenant($uuid)
     *
     * Usage:
     *   Feature::forTenant($uuid)->active('billing.export')
     *   Feature::forTenant($uuid)->location($locId)->user($userId)->require('reports.advanced')
     *
     * @param string $tenantId Tenant UUID or identifier
     *
     * @return FeatureScopeBuilder
     */
    public static function forTenant(string $tenantId): FeatureScopeBuilder
    {
        return (new FeatureScopeBuilder())->tenant($tenantId);
    }

    /**
     * Begin a generic fluent scope builder.
     *
     * Entry point for single-tenant apps and anywhere tenant context is not
     * relevant. Chain any combination of segment(), role(), location(), user().
     *
     * Usage:
     *   Feature::build()->role('admin')->active('reports.advanced')
     *   Feature::build()->location(5)->user(3)->value('max_exports', 100)
     *
     * @return FeatureScopeBuilder
     */
    public static function build(): FeatureScopeBuilder
    {
        return new FeatureScopeBuilder();
    }

    /**
     * Create a Feature instance bound to an isolated FeatureContext.
     *
     * The returned instance uses exclusively the provided context for driver,
     * definitions, hierarchy, and scope building — it never reads or writes
     * the static global state. This is the primary mechanism for multi-tenant
     * isolation and test isolation without resetting global static properties.
     *
     * Usage:
     *   $ctx     = FeatureContext::create()->withDriver(new DatabaseDriver($tenantPdo));
     *   $feature = Feature::forContext($ctx, 'tenant:abc:user:5');
     *   $feature->active('billing.export'); // reads from $tenantPdo only
     *
     * @param FeatureContext     $ctx      Isolated configuration context
     * @param array|string|null $scopeable Scope input — same formats as for()
     *
     * @return static
     */
    public static function forContext(FeatureContext $ctx, $scopeable = null): self
    {
        $instance          = new static(static::resolveScope($scopeable));
        $instance->context = $ctx;

        return $instance;
    }

    // -------------------------------------------------------------------------
    // Global configuration
    // -------------------------------------------------------------------------

    /**
     * Register the storage driver.
     *
     * Call once during application bootstrap:
     *   Feature::useDriver(new DatabaseDriver($pdo, $cache));
     *
     * @param FeatureDriverInterface $driver
     *
     * @return void
     */
    public static function useDriver(FeatureDriverInterface $driver): void
    {
        self::$driver = $driver;
    }

    /**
     * Swap to an in-memory ArrayDriver and return it for seeding.
     *
     * Designed for test bootstraps. Accepts two seed formats:
     *
     *   // Flat list → all flags active in 'default' scope
     *   Feature::fake(['dark_mode', 'beta_ui']);
     *
     *   // Scope → flags map for full control
     *   Feature::fake([
     *       'default'   => ['dark_mode' => true],
     *       'user:5'    => ['beta_ui' => false, 'max_exports' => 50],
     *   ]);
     *
     * @param array $seed Optional initial state
     *
     * @return ArrayDriver The active driver instance for further seeding
     */
    public static function fake(array $seed = []): ArrayDriver
    {
        $driver = new ArrayDriver();

        if (!empty($seed)) {
            $keys     = array_keys($seed);
            $firstKey = $keys[0];

            if (is_int($firstKey)) {
                // ['flag-a', 'flag-b'] → seed as active into 'default' scope
                $driver->seed('default', array_fill_keys($seed, true));
            } else {
                // ['default' => ['flag-a' => true], 'user:5' => [...]]
                $driver->seedAll($seed);
            }
        }

        self::useDriver($driver);

        return $driver;
    }

    /**
     * Register a computed feature definition.
     *
     * Computed features bypass the driver and cache entirely — evaluated on
     * every call. Useful for time-based, environment-based, or percentage
     * rollout features that derive from runtime context.
     *
     * The resolver receives the resolved scope string and returns any value.
     *
     * Example:
     *   Feature::define('weekend_mode',   fn($scope) => date('N') >= 6);
     *   Feature::define('business_hours', fn($scope) => (int)date('G') >= 9 && (int)date('G') < 17);
     *
     * @param string   $name     Feature name
     * @param callable $resolver Receives scope string, returns mixed
     *
     * @return void
     */
    public static function define(string $name, callable $resolver): void
    {
        self::$definitions[$name] = $resolver;
    }

    /**
     * Register a named scope segment extractor for forUser().
     *
     * Each extractor receives the user array and returns a scope segment value
     * or null to skip. Multiple extractors are joined in registration order.
     *
     * Example:
     *   Feature::extractor('tenant', function($u) { return $u['tenant_uuid'] ?? null; });
     *   Feature::extractor('user',   function($u) { return $u['id'] ?? null; });
     *   // forUser($user) → 'tenant:abc123:user:5'
     *
     * @param string   $name      Scope segment key (e.g. 'tenant', 'user', 'role')
     * @param callable $extractor Receives user array, returns string|int|null
     *
     * @return void
     */
    public static function extractor(string $name, callable $extractor): void
    {
        self::$extractors[$name] = $extractor;
    }

    /**
     * Override the full scope-building logic for forUser().
     *
     * When set, completely replaces all registered extractors.
     *
     * Pass null to remove a previously registered builder and fall back to extractors.
     *
     * @param callable|null $builder Receives user array, returns scope string; null to reset
     *
     * @return void
     */
    public static function usesScopeBuilder(?callable $builder): void
    {
        self::$scopeBuilder = $builder;
    }

    /**
     * Set the default scope resolver used when Feature::for() is called with no argument.
     *
     * Configure once in bootstrap so controllers can call Feature::for()
     * without passing an explicit scope every time.
     *
     * Pass null to remove the resolver and revert to the 'default' scope.
     *
     * @param callable|null $resolver Returns a scope string or supported array/null input; null to reset
     *
     * @return void
     */
    public static function usesDefaultScope(?callable $resolver): void
    {
        self::$defaultResolver = $resolver;
    }

    /**
     * Enable or disable scope hierarchy resolution.
     *
     * When disabled, Feature::for('location:5:user:3') will only check that
     * exact scope — no 'default' or 'location:5' parents are consulted.
     *
     * @param bool $enabled Default true
     *
     * @return void
     */
    public static function useHierarchy(bool $enabled = true): void
    {
        self::$hierarchyEnabled = $enabled;
    }

    /**
     * Register a custom scope hierarchy builder.
     *
     * Receives a scope string and must return an ordered array of scopes,
     * least-specific first. Overrides the default segment-pair walk.
     *
     * Use when the default hierarchy shape does not match your domain model
     * (e.g. you want to insert a 'department' or 'plan' level).
     *
     * Example:
     *   Feature::usesHierarchy(function(string $scope): array {
     *       // Custom multi-level hierarchy
     *       return ['default', 'plan:free', $scope];
     *   });
     *
     * Alternatively, subclass Feature and override buildScopeHierarchy().
     *
     * Pass null to remove the custom builder and revert to the default segment-pair walk.
     *
     * @param callable|null $builder Receives scope string, returns string[]; null to reset
     *
     * @return void
     */
    public static function usesHierarchy(?callable $builder): void
    {
        self::$hierarchyResolver = $builder;
    }

    /**
     * Apply a FeatureContext as the global static configuration.
     *
     * Replaces the driver, definitions, extractors, scope builder, hierarchy
     * resolver, hierarchy flag, and default resolver all at once. Useful at
     * bootstrap when you want to configure everything from one context object.
     *
     * For per-instance isolation without touching global state use
     * Feature::forContext($ctx) instead.
     *
     * @param FeatureContext $ctx
     *
     * @return void
     */
    public static function useContext(FeatureContext $ctx): void
    {
        self::$driver            = $ctx->getDriver();
        self::$definitions       = $ctx->getDefinitions();
        self::$extractors        = $ctx->getExtractors();
        self::$scopeBuilder      = $ctx->getScopeBuilder();
        self::$hierarchyResolver = $ctx->getHierarchyResolver();
        self::$hierarchyEnabled  = $ctx->isHierarchyEnabled();
        self::$defaultResolver   = $ctx->getDefaultResolver();
    }

    /**
     * Register an event dispatcher.
     *
     * Once registered, every activate() and deactivate() call fires a
     * FeatureEvent to all registered listeners. Wire once at bootstrap.
     *
     * Usage:
     *   $dispatcher = new FeatureEventDispatcher();
     *   $dispatcher->listen(FeatureEvent::ACTIVATED, function(FeatureEvent $e) {
     *       AuditLog::record($e->scope, $e->name, $e->value, $e->occurredAt);
     *   });
     *   Feature::useDispatcher($dispatcher);
     *
     * @param FeatureEventDispatcher $dispatcher
     *
     * @return void
     */
    public static function useDispatcher(FeatureEventDispatcher $dispatcher): void
    {
        self::$dispatcher = $dispatcher;
    }

    // -------------------------------------------------------------------------
    // Static shortcuts
    // -------------------------------------------------------------------------

    /**
     * Check if a feature is active using the default scope resolver.
     *
     * Named check() because PHP does not allow a static and instance method
     * to share the same name (active() is reserved for the instance API).
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public static function check(string $name): bool
    {
        return self::for()->active($name);
    }

    /**
     * Get a feature value using the default scope resolver.
     *
     * Named get() for the same reason check() is not active().
     *
     * @param string $name    Feature name
     * @param mixed  $default Returned when feature is absent
     *
     * @return mixed
     */
    public static function get(string $name, $default = null)
    {
        return self::for()->value($name, $default);
    }

    /**
     * Activate a feature flag in the global 'default' scope.
     *
     * Affects all scopes that do not have a more specific override.
     *
     * @param string $name  Feature name
     * @param mixed  $value Value to store (default true)
     *
     * @return bool
     */
    public static function activateForEveryone(string $name, $value = true): bool
    {
        return self::for('default')->activate($name, $value);
    }

    /**
     * Deactivate a feature flag in the global 'default' scope.
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public static function deactivateForEveryone(string $name): bool
    {
        return self::for('default')->deactivate($name);
    }

    /**
     * Invalidate the driver's cached state for a given scope.
     *
     * Call this when feature flag rows are modified directly (e.g. by an ORM
     * model or admin panel) without going through Feature::for()->activate().
     *
     * @param string $scope Scope string to invalidate
     *
     * @return void
     */
    public static function purge(string $scope): void
    {
        self::resolveDriver()->invalidate($scope);
    }

    /**
     * Flush all driver-cached feature flag state.
     *
     * Use sparingly — only when a 'default' (global) flag changes, since it
     * forces every scope to reload from the driver on next access.
     *
     * @return void
     */
    public static function purgeAll(): void
    {
        self::resolveDriver()->invalidateAll();
    }

    // -------------------------------------------------------------------------
    // Instance read methods
    // -------------------------------------------------------------------------

    /**
     * Check if a feature is active (bool cast of stored value).
     *
     * Resolution order:
     *   1. Request memory cache (fastest)
     *   2. Computed definition registered via define()
     *   3. Preloaded driver feature map
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function isActive(string $name): bool
    {
        if (array_key_exists($name, $this->memory)) {
            return (bool) $this->memory[$name];
        }

        $definitions = $this->context !== null
            ? array_merge(self::$definitions, $this->context->getDefinitions())
            : self::$definitions;

        if (isset($definitions[$name])) {
            $value = $definitions[$name]($this->scope);
            $this->memory[$name] = $value;
            return (bool) $value;
        }

        $this->load();

        $value = $this->features[$name] ?? false;
        $this->memory[$name] = $value;

        return (bool) $value;
    }

    /**
     * Alias for isActive().
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function active(string $name): bool
    {
        return $this->isActive($name);
    }

    /**
     * Inverse of isActive().
     *
     * @param string $name Feature name
     *
     * @return bool
     */
    public function inactive(string $name): bool
    {
        return !$this->isActive($name);
    }

    /**
     * Get the raw stored value for a feature.
     *
     * JSON-encoded arrays/objects are automatically decoded.
     * Returns $default when the feature is absent.
     *
     * @param string $name    Feature name
     * @param mixed  $default Returned when feature is absent
     *
     * @return mixed
     */
    public function getValue(string $name, $default = null)
    {
        if (array_key_exists($name, $this->memory)) {
            return $this->memory[$name];
        }

        $definitions = $this->context !== null
            ? array_merge(self::$definitions, $this->context->getDefinitions())
            : self::$definitions;

        if (isset($definitions[$name])) {
            $value = $definitions[$name]($this->scope);
            $this->memory[$name] = $value;
            return $value;
        }

        $this->load();

        $value = $this->features[$name] ?? $default;
        $this->memory[$name] = $value;

        return $value;
    }

    /**
     * Alias for getValue().
     *
     * @param string $name    Feature name
     * @param mixed  $default Returned when feature is absent
     *
     * @return mixed
     */
    public function value(string $name, $default = null)
    {
        return $this->getValue($name, $default);
    }

    /**
     * Enforce feature access — throw when the feature is inactive.
     *
     * Use at the top of controller actions to gate the entire action:
     *   Feature::for($scope)->require('billing.export');
     *
     * @param string $name Feature name
     *
     * @throws ForbiddenFeatureException
     *
     * @return void
     */
    public function require(string $name): void
    {
        if (!$this->isActive($name)) {
            throw new ForbiddenFeatureException($name);
        }
    }

    /**
     * Execute a callback when the feature is active.
     *
     * An optional $otherwise callback runs when the feature is inactive.
     * Both callbacks receive this Feature instance as their first argument.
     *
     * @param string        $name      Feature name
     * @param callable      $callback  Executed when feature is active
     * @param callable|null $otherwise Executed when feature is inactive (optional)
     *
     * @return mixed Return value of whichever callback ran, or null
     */
    public function when(string $name, callable $callback, callable $otherwise = null)
    {
        if ($this->isActive($name)) {
            return $callback($this);
        }

        return $otherwise ? $otherwise($this) : null;
    }

    /**
     * Return true if at least one of the given features is active.
     *
     * Short-circuits on the first active feature.
     *
     * @param string[] $names Feature names
     *
     * @return bool
     */
    public function activeAny(array $names): bool
    {
        foreach ($names as $name) {
            if ($this->isActive($name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Return true only if all given features are active.
     *
     * Short-circuits on the first inactive feature.
     *
     * @param string[] $names Feature names
     *
     * @return bool
     */
    public function activeAll(array $names): bool
    {
        foreach ($names as $name) {
            if (!$this->isActive($name)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Return a map of feature name → bool for the given names.
     *
     * Useful for passing the full flag state to a view or API response in one call.
     *
     * @param string[] $names Feature names
     *
     * @return array<string,bool>
     */
    public function all(array $names): array
    {
        $results = [];
        foreach ($names as $name) {
            $results[$name] = $this->isActive($name);
        }
        return $results;
    }

    /**
     * Return a map of feature name → raw value for the given names.
     *
     * @param string[] $names Feature names
     *
     * @return array<string,mixed>
     */
    public function values(array $names): array
    {
        $results = [];
        foreach ($names as $name) {
            $results[$name] = $this->getValue($name);
        }
        return $results;
    }

    /**
     * Eagerly load specific feature flags into the request memory cache.
     *
     * Triggers a single driver load if not already loaded, then primes the
     * memory cache for the requested names. Subsequent calls to isActive() or
     * getValue() for these names will not touch the driver again.
     *
     * Returns $this for chaining:
     *   Feature::for($scope)->preload(['dark_mode', 'beta_ui'])->active('dark_mode');
     *
     * @param string[] $names Feature names to prime
     *
     * @return static
     */
    public function preload(array $names): self
    {
        $this->load();

        foreach ($names as $name) {
            if (!array_key_exists($name, $this->memory)) {
                $this->memory[$name] = $this->features[$name] ?? false;
            }
        }

        return $this;
    }

    /**
     * Return the resolved scope string for this instance.
     *
     * @return string e.g. 'default', 'user:5', 'tenant:abc:location:5:user:3'
     */
    public function scope(): string
    {
        return $this->scope;
    }

    // -------------------------------------------------------------------------
    // Instance write methods
    // -------------------------------------------------------------------------

    /**
     * Activate a feature flag for this scope.
     *
     * Writes through to the driver and clears local memory cache for the flag
     * so the next read fetches the updated value.
     *
     * @param string $name  Feature name
     * @param mixed  $value Value to store (default true)
     *
     * @return bool False only when the driver throws an exception
     */
    public function activate(string $name, $value = true): bool
    {
        unset($this->memory[$name]);

        if ($this->features !== null) {
            unset($this->features[$name]);
        }

        try {
            $this->getDriver()->set($this->scope, $name, $value);

            if (self::$dispatcher !== null) {
                self::$dispatcher->dispatch(FeatureEvent::activated($this->scope, $name, $value));
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Deactivate (remove) a feature flag for this scope.
     *
     * Removes the flag from the driver so the parent scope's value (or the
     * 'default' fallback) takes effect on the next read.
     *
     * @param string $name Feature name
     *
     * @return bool False only when the driver throws an exception
     */
    public function deactivate(string $name): bool
    {
        unset($this->memory[$name]);

        if ($this->features !== null) {
            unset($this->features[$name]);
        }

        try {
            $this->getDriver()->forget($this->scope, $name);

            if (self::$dispatcher !== null) {
                self::$dispatcher->dispatch(FeatureEvent::deactivated($this->scope, $name));
            }

            return true;
        } catch (\Throwable $e) {
            return false;
        }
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
        return $this->deactivate($name);
    }

    // -------------------------------------------------------------------------
    // Utility
    // -------------------------------------------------------------------------

    /**
     * Build a normalised feature key from a controller + action pair.
     *
     * Converts CamelCase controller names to snake_case automatically.
     *
     * Examples:
     *   Feature::key('LotoEvents', 'index') → 'loto_events.index'
     *   Feature::key('Reports', 'export')   → 'reports.export'
     *   Feature::key('BillingItems')        → 'billing_items'
     *
     * @param string      $controller Controller name (CamelCase or snake_case)
     * @param string|null $action     Action name
     *
     * @return string
     */
    public static function key(string $controller, string $action = null): string
    {
        $snake = strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $controller));

        return $action !== null ? $snake . '.' . strtolower($action) : $snake;
    }

    // -------------------------------------------------------------------------
    // Protected extension hooks
    // -------------------------------------------------------------------------

    /**
     * Build the ordered scope hierarchy for the given scope string.
     *
     * Walks left-to-right in segment pairs (key:value), accumulating a
     * progressively more specific scope at each step. 'default' is always
     * the first entry.
     *
     * Examples:
     *   'default'                    → ['default']
     *   'user:3'                     → ['default', 'user:3']
     *   'role:admin'                 → ['default', 'role:admin']
     *   'location:5:user:3'          → ['default', 'location:5', 'location:5:user:3']
     *   'tenant:abc:location:5:user:3'
     *     → ['default', 'tenant:abc', 'tenant:abc:location:5', 'tenant:abc:location:5:user:3']
     *
     * Override in a subclass to insert custom levels (department, plan, etc.),
     * or use Feature::usesHierarchy(callable) for a one-off customisation.
     *
     * @param string $scope Resolved scope string
     *
     * @return string[] Ordered hierarchy, least-specific first
     */
    protected function buildScopeHierarchy(string $scope): array
    {
        if ($scope === 'default') {
            return ['default'];
        }

        $parts     = explode(':', $scope);
        $hierarchy = ['default'];
        $current   = '';

        for ($i = 0, $len = count($parts); $i < $len - 1; $i += 2) {
            $segment = $parts[$i] . ':' . $parts[$i + 1];
            $current = $current === '' ? $segment : $current . ':' . $segment;
            $hierarchy[] = $current;
        }

        return array_values(array_unique($hierarchy));
    }

    /**
     * Decode a stored value.
     *
     * Valid JSON strings are decoded to their PHP equivalent (bool, int, array, etc.).
     * Non-JSON strings are returned as-is. Non-string values are returned unchanged.
     *
     * Override in a subclass to support custom serialisation formats.
     *
     * @param mixed $value Raw value from the driver
     *
     * @return mixed
     */
    protected function decodeValue($value)
    {
        if (!is_string($value)) {
            return $value;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    /**
     * Resolve any supported scope input to a flat string.
     *
     * Declared static so subclasses can override scope resolution without
     * needing an instance.
     *
     * @param array|string|null $input
     *
     * @return string
     */
    protected static function resolveScope($input): string
    {
        if ($input instanceof Scope) return $input->raw();
        if ($input === null)         return 'default';
        if (is_string($input))       return $input;
        if (is_array($input))        return static::resolveScopeFromArray($input);

        return 'default';
    }

    /**
     * Resolve a model/data array to a flat scope string.
     *
     * Walks the top-level keys in order, extracting a `uuid`, `id`, or `name`
     * value from each entry. Key order controls scope specificity.
     *
     * Works with CakePHP-style model arrays out of the box:
     *   ['Tenant' => ['uuid' => 'abc'], 'User' => ['id' => 5]]
     *   → 'tenant:abc:user:5'
     *
     * Also works with plain associative arrays:
     *   ['role' => ['name' => 'admin']]  → 'role:admin'
     *   ['location' => ['id' => 5], 'user' => ['id' => 3]]  → 'location:5:user:3'
     *
     * Override in a subclass to handle custom data shapes.
     *
     * @param array $data Model or data array
     *
     * @return string
     */
    protected static function resolveScopeFromArray(array $data): string
    {
        $parts = [];

        foreach ($data as $model => $attrs) {
            if (!is_array($attrs)) {
                continue;
            }

            $key   = strtolower((string) $model);
            $value = $attrs['uuid'] ?? $attrs['id'] ?? $attrs['name'] ?? null;

            if ($value !== null) {
                $parts[] = $key . ':' . $value;
            }
        }

        return empty($parts) ? 'default' : implode(':', $parts);
    }

    /**
     * Return the active driver for this instance.
     *
     * Override in a subclass to return a per-instance driver — useful when
     * running multiple isolated Feature contexts (e.g. per-tenant drivers).
     *
     * @return FeatureDriverInterface
     */
    protected function getDriver(): FeatureDriverInterface
    {
        if ($this->context !== null) {
            return $this->context->getDriver();
        }

        return self::resolveDriver();
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * Lazy-load all feature flags for the current scope from the driver.
     *
     * On first call: builds the scope hierarchy, loads from driver (which
     * handles its own DB + cache strategy), stores result in $this->features.
     * On subsequent calls within the same request: returns immediately.
     *
     * @return void
     */
    private function load(): void
    {
        if ($this->features !== null) {
            return;
        }

        $hierarchyEnabled = $this->context !== null
            ? $this->context->isHierarchyEnabled()
            : self::$hierarchyEnabled;

        $hierarchyResolver = $this->context !== null
            ? ($this->context->getHierarchyResolver() ?? self::$hierarchyResolver)
            : self::$hierarchyResolver;

        if (!$hierarchyEnabled) {
            $this->features = $this->getDriver()->load($this->scope, array($this->scope));
            return;
        }

        $hierarchy = $hierarchyResolver !== null
            ? $hierarchyResolver($this->scope)
            : $this->buildScopeHierarchy($this->scope);

        $this->features = $this->getDriver()->load($this->scope, $hierarchy);
    }

    /**
     * Return the static driver, initialising to NullDriver when not configured.
     *
     * @return FeatureDriverInterface
     */
    private static function resolveDriver(): FeatureDriverInterface
    {
        if (self::$driver === null) {
            self::$driver = new NullDriver();
        }

        return self::$driver;
    }
}
