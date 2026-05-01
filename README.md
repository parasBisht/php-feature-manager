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
if (Feature::check('dark_mode')) { ... }

// Scope to a user
Feature::for('user:5')->active('beta_ui');

// Scope to a tenant + user (SaaS)
Feature::forTenant('abc')->user(5)->active('billing.export');

// Fluent builder
Feature::build()->role('admin')->location(3)->active('reports.advanced');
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
| `tenant:abc` | Tenant-wide (SaaS) |
| `tenant:abc:location:5:user:3` | Most specific — user at location within tenant |

Flags are resolved from least → most specific. A value at `tenant:abc:user:5` overrides the one at `tenant:abc`, which overrides `default`.

---

## Drivers

### DatabaseDriver (PDO)

Works with any PDO-supported database (MySQL, PostgreSQL, SQLite).

```php
use FeatureManager\Driver\DatabaseDriver;
use FeatureManager\Contract\CacheStoreInterface;

// Without cache
Feature::useDriver(new DatabaseDriver($pdo));

// With cache (implement CacheStoreInterface as a thin wrapper around your cache)
Feature::useDriver(new DatabaseDriver($pdo, $cache, 'features', 300));
```

Run the migration to create the `features` table:

```bash
mysql -u root -p mydb < migrations/create_features_table.sql
```

### ArrayDriver (testing)

```php
$driver = Feature::fake(['dark_mode', 'beta_ui']);

// Full scope + value control
$driver = Feature::fake([
    'default'  => ['dark_mode' => true],
    'user:5'   => ['beta_ui' => false, 'max_exports' => 50],
]);

// Seed more after the fact
$driver->seed('user:5', ['new_flag' => true]);
```

### NullDriver

Default when no driver is configured. All flags return `false`, all writes are no-ops. Safe for apps that haven't wired a driver yet.

---

## Reading Flags

```php
$f = Feature::for('user:5');

$f->active('dark_mode');            // bool
$f->inactive('dark_mode');          // bool (inverse)
$f->value('max_exports', 100);      // raw value with default
$f->require('billing.export');      // throws ForbiddenFeatureException if inactive
$f->when('dark_mode', fn($f) => ... );
$f->activeAny(['a', 'b']);
$f->activeAll(['a', 'b']);
$f->all(['a', 'b']);                // ['a' => bool, 'b' => bool]
$f->preload(['a', 'b'])->active('a'); // single DB hit for multiple flags
```

### Static shortcuts

```php
Feature::check('dark_mode');        // uses default scope resolver
Feature::get('max_exports', 100);
```

---

## Writing Flags

```php
$f = Feature::for('user:5');
$f->activate('dark_mode');          // set to true
$f->activate('max_exports', 50);    // set to a value
$f->deactivate('dark_mode');        // remove

// Global scope
Feature::activateForEveryone('maintenance_mode');
Feature::deactivateForEveryone('maintenance_mode');
```

---

## Scope Value Object

```php
use FeatureManager\Value\Scope;

$scope = Scope::of('tenant:abc:location:5:user:3');

$scope->depth();                    // 3
$scope->parent();                   // Scope('tenant:abc:location:5')
$scope->hierarchy();                // [Scope('default'), Scope('tenant:abc'), ...]
$scope->withSegment('role','admin');// Scope('tenant:abc:location:5:user:3:role:admin')
$scope->isMoreSpecificThan($other); // bool
$scope->equals($other);             // bool
(string) $scope;                    // 'tenant:abc:location:5:user:3'

// Pass directly to Feature::for()
Feature::for(Scope::of('user:5'))->active('dark_mode');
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

// Object listener (implements FeatureEventListenerInterface)
$dispatcher->listen(FeatureEvent::DEACTIVATED, new AuditListener());

// Wildcard — fires for every event type
$dispatcher->listen('*', new MetricsCollector());

Feature::useDispatcher($dispatcher);
```

`FeatureEvent` properties: `type`, `scope`, `name`, `value`, `occurredAt` (DateTimeImmutable).

---

## FeatureContext (Isolation)

Encapsulates full configuration into a portable object. The primary mechanism for multi-tenant isolation and test isolation without touching global static state.

```php
use FeatureManager\FeatureContext;

// Build a context
$ctx = FeatureContext::create()
    ->withDriver(new DatabaseDriver($tenantPdo))
    ->withDefinition('weekend_mode', fn($scope) => date('N') >= 6)
    ->withExtractor('user', fn($u) => $u['id'] ?? null);

// Bind to a single isolated instance (never touches global state)
$feature = Feature::forContext($ctx, 'tenant:abc:user:5');
$feature->active('billing.export');

// Context-aware forUser
$ctx->forUser($authUser)->active('dark_mode');

// Apply globally at bootstrap (replaces all static config at once)
Feature::useContext($ctx);
```

---

## Specifications

Composable, named, unit-testable flag conditions.

```php
use FeatureManager\Specification\ActiveFeatureSpec;

$feature = Feature::for('user:5');

// AND
ActiveFeatureSpec::is('billing')->and(ActiveFeatureSpec::is('export'))
    ->isSatisfiedBy($feature);

// OR
ActiveFeatureSpec::is('export')->or(ActiveFeatureSpec::is('legacy_export'))
    ->isSatisfiedBy($feature);

// NOT
ActiveFeatureSpec::is('legacy_ui')->not()
    ->isSatisfiedBy($feature);

// Complex composition
ActiveFeatureSpec::is('export')
    ->or(ActiveFeatureSpec::is('legacy_export'))
    ->and(ActiveFeatureSpec::is('billing'))
    ->isSatisfiedBy($feature);
```

Build your own specs by extending `AbstractFeatureSpecification`:

```php
use FeatureManager\Specification\AbstractFeatureSpecification;

class PremiumPlanSpec extends AbstractFeatureSpecification
{
    public function isSatisfiedBy(Feature $feature): bool
    {
        return $feature->active('premium') && $feature->active('verified');
    }
}

// Chain freely with the built-in combinators
(new PremiumPlanSpec())->and(ActiveFeatureSpec::is('beta_dashboard'))
    ->isSatisfiedBy($feature);
```

---

## Computed Definitions

Bypass the driver entirely — evaluated on every call.

```php
Feature::define('weekend_mode',   fn($scope) => date('N') >= 6);
Feature::define('business_hours', fn($scope) => (int)date('G') >= 9 && (int)date('G') < 17);
Feature::define('beta_user',      fn($scope) => str_starts_with($scope, 'user:'));
```

---

## Framework Integration

### CakePHP 2

```php
App::uses('Feature', 'Lib/FeatureManager');
Feature::useDriver(new DatabaseDriver($this->getDataSource()->getConnection()));
```

### Laravel / Symfony / Slim

Implement `CacheStoreInterface` as a thin wrapper around your framework's cache facade, then pass it to `DatabaseDriver`.

---

## Extending

### Custom driver

```php
class RedisDriver implements FeatureDriverInterface
{
    public function load(string $scope, array $hierarchy): array { ... }
    public function set(string $scope, string $name, $value): void { ... }
    public function forget(string $scope, string $name): void { ... }
    public function forgetScope(string $scope): void { ... }
    public function invalidate(string $scope): void { ... }
    public function invalidateAll(): void { ... }
}
```

### Custom scope hierarchy

```php
Feature::usesHierarchy(function (string $scope): array {
    return ['default', 'plan:free', $scope];
});
```

### Custom Feature subclass

```php
class MyFeature extends Feature
{
    protected function buildScopeHierarchy(string $scope): array
    {
        // insert a 'department' level between default and user
        $base = parent::buildScopeHierarchy($scope);
        // ... custom logic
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
