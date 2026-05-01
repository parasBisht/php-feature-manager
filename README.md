# PHP Feature Manager

Scope-aware feature flag library for PHP 7.1+.  
Zero dependencies, framework-agnostic, driver-based storage, tenant support, events, specifications, and test helpers.

---

## Installation

```bash
composer require parasbisht/php-feature-manager
```

---

## Quick Start

```php
use FeatureManager\Feature;
use FeatureManager\Driver\DatabaseDriver;

// Wire up once at bootstrap
Feature::useDriver(new DatabaseDriver($pdo));

// Check a flag
if (Feature::check('maintenance_mode')) { ... }

// Scope to a user
Feature::for('user:5')->active('new_dashboard');

// Scope to a tenant + user (SaaS)
Feature::forTenant('acme')->user(5)->active('advanced_reports');

// Fluent builder
Feature::build()->role('admin')->location(3)->active('bulk_export');
```

---

## Scopes

A scope is a colon-delimited sequence of `key:value` segment pairs.

| Scope string | Meaning |
|---|---|
| `default` | Global baseline — all users |
| `user:5` | User-specific |
| `role:admin` | Role-specific |
| `location:5` | Location-specific |
| `tenant:acme` | Tenant-wide (SaaS) |
| `tenant:acme:location:5:user:3` | Most specific — user at location within tenant |

Flags are resolved from least → most specific. A value at `tenant:acme:user:5` overrides `tenant:acme`, which overrides `default`.

---

## Drivers

### DatabaseDriver (PDO)

Works with any PDO-supported database (MySQL, PostgreSQL, SQLite).

```php
use FeatureManager\Driver\DatabaseDriver;

// Without cache
Feature::useDriver(new DatabaseDriver($pdo));

// With cache — implement CacheStoreInterface as a thin wrapper around your cache layer
Feature::useDriver(new DatabaseDriver($pdo, $cache, 'features', 300));
```

Run the migration to create the `features` table:

```bash
mysql -u root -p mydb < migrations/create_features_table.sql
```

### ArrayDriver (testing)

```php
// Flat list — all flags active in 'default' scope
$driver = Feature::fake(['maintenance_mode', 'new_dashboard']);

// Full scope + value control
$driver = Feature::fake([
    'default'  => ['maintenance_mode' => false],
    'user:5'   => ['new_dashboard' => true, 'max_exports' => 50],
]);

// Seed more after the fact
$driver->seed('user:5', ['beta_charts' => true]);
```

### NullDriver

Default when no driver is configured. All flags return `false`, all writes are no-ops. Safe for apps that haven't wired a driver yet.

---

## Reading Flags

```php
$f = Feature::for('user:5');

$f->active('new_dashboard');            // bool
$f->inactive('new_dashboard');          // bool (inverse)
$f->value('max_exports', 100);          // raw value with default
$f->require('advanced_reports');        // throws ForbiddenFeatureException if inactive
$f->when('new_dashboard', function ($f) { /* ... */ });
$f->activeAny(['feature_a', 'feature_b']);
$f->activeAll(['feature_a', 'feature_b']);
$f->all(['feature_a', 'feature_b']);    // ['feature_a' => bool, 'feature_b' => bool]
$f->preload(['feature_a', 'feature_b'])->active('feature_a'); // single DB hit
```

### Static shortcuts

```php
Feature::check('maintenance_mode');     // uses default scope resolver
Feature::get('max_exports', 100);
```

---

## Writing Flags

```php
$f = Feature::for('user:5');
$f->activate('new_dashboard');          // set to true
$f->activate('max_exports', 50);        // set to a value
$f->deactivate('new_dashboard');        // remove

// Global scope
Feature::activateForEveryone('maintenance_mode');
Feature::deactivateForEveryone('maintenance_mode');
```

---

## Scope Value Object

```php
use FeatureManager\Value\Scope;

$scope = Scope::of('tenant:acme:location:5:user:3');

$scope->depth();                         // 3
$scope->parent();                        // Scope('tenant:acme:location:5')
$scope->hierarchy();                     // [Scope('default'), Scope('tenant:acme'), ...]
$scope->withSegment('role', 'admin');    // Scope('tenant:acme:location:5:user:3:role:admin')
$scope->isMoreSpecificThan($other);      // bool
$scope->equals($other);                  // bool
(string) $scope;                         // 'tenant:acme:location:5:user:3'

// Pass directly to Feature::for()
Feature::for(Scope::of('user:5'))->active('new_dashboard');
```

---

## Events

Register listeners to react to flag changes without modifying `Feature`.

```php
use FeatureManager\Event\FeatureEvent;
use FeatureManager\Event\FeatureEventDispatcher;

$dispatcher = new FeatureEventDispatcher();

// Callable listener
$dispatcher->listen(FeatureEvent::ACTIVATED, function (FeatureEvent $e) {
    error_log("Flag {$e->name} activated for scope {$e->scope}");
});

// Object listener implementing FeatureEventListenerInterface
$dispatcher->listen(FeatureEvent::DEACTIVATED, new AuditListener());

// Wildcard — fires for every event type
$dispatcher->listen('*', new MetricsCollector());

Feature::useDispatcher($dispatcher);
```

`FeatureEvent` properties: `type`, `scope`, `name`, `value`, `occurredAt` (`DateTimeImmutable`).

---

## FeatureContext (Isolation)

Encapsulates full configuration into a portable object. Primary mechanism for multi-tenant isolation and test isolation without touching global static state.

```php
use FeatureManager\FeatureContext;

// Build a context per tenant
$ctx = FeatureContext::create()
    ->withDriver(new DatabaseDriver($tenantPdo))
    ->withDefinition('weekend_mode', function ($scope) { return date('N') >= 6; })
    ->withExtractor('user', function ($u) { return $u['id'] ?? null; });

// Bind to a single isolated instance — never reads/writes global state
$feature = Feature::forContext($ctx, 'tenant:acme:user:5');
$feature->active('advanced_reports');

// Context-aware forUser
$ctx->forUser($authUser)->active('new_dashboard');

// Apply globally at bootstrap (replaces all static config at once)
Feature::useContext($ctx);
```

---

## Specifications

Composable, named, unit-testable flag conditions that replace ad-hoc `&&`/`||` chains.

```php
use FeatureManager\Specification\ActiveFeatureSpec;

$feature = Feature::for('user:5');

// AND — both must be active
ActiveFeatureSpec::is('reports')->and(ActiveFeatureSpec::is('export'))
    ->isSatisfiedBy($feature);

// OR — at least one must be active
ActiveFeatureSpec::is('export')->or(ActiveFeatureSpec::is('legacy_export'))
    ->isSatisfiedBy($feature);

// NOT
ActiveFeatureSpec::is('read_only')->not()
    ->isSatisfiedBy($feature);

// Complex composition
ActiveFeatureSpec::is('export')
    ->or(ActiveFeatureSpec::is('legacy_export'))
    ->and(ActiveFeatureSpec::is('billing'))
    ->isSatisfiedBy($feature);
```

Build your own by extending `AbstractFeatureSpecification`:

```php
use FeatureManager\Specification\AbstractFeatureSpecification;
use FeatureManager\Feature;

class PremiumPlanSpec extends AbstractFeatureSpecification
{
    public function isSatisfiedBy(Feature $feature): bool
    {
        return $feature->active('premium') && $feature->active('verified');
    }
}

(new PremiumPlanSpec())
    ->and(ActiveFeatureSpec::is('new_dashboard'))
    ->isSatisfiedBy($feature);
```

---

## Computed Definitions

Bypass the driver entirely — evaluated fresh on every call.

```php
Feature::define('weekend_mode',   function ($scope) { return date('N') >= 6; });
Feature::define('business_hours', function ($scope) { return (int)date('G') >= 9 && (int)date('G') < 17; });
Feature::define('beta_user',      function ($scope) { return strpos($scope, 'user:') === 0; });
```

---

## Extending

### Custom driver

```php
use FeatureManager\Contract\FeatureDriverInterface;

class RedisDriver implements FeatureDriverInterface
{
    public function load(string $scope, array $hierarchy): array { /* ... */ }
    public function set(string $scope, string $name, $value): void { /* ... */ }
    public function forget(string $scope, string $name): void { /* ... */ }
    public function forgetScope(string $scope): void { /* ... */ }
    public function invalidate(string $scope): void { /* ... */ }
    public function invalidateAll(): void { /* ... */ }
}

Feature::useDriver(new RedisDriver($redis));
```

### Custom scope hierarchy

```php
Feature::usesHierarchy(function (string $scope): array {
    return ['default', 'plan:starter', $scope];
});
```

### Custom Feature subclass

```php
class MyFeature extends Feature
{
    protected function buildScopeHierarchy(string $scope): array
    {
        $base = parent::buildScopeHierarchy($scope);
        // insert a 'department' level, custom plan tier, etc.
        return $base;
    }
}
```

---

## Database Schema

```sql
CREATE TABLE features (
    id       BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name     VARCHAR(191)     NOT NULL,
    scope    VARCHAR(191)     NOT NULL DEFAULT 'default',
    value    TEXT             NOT NULL DEFAULT '',
    created  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_name_scope (name, scope),
    KEY idx_scope (scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

## License

MIT
