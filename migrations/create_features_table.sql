-- FeatureManager: features table
--
-- Stores scope-aware feature flag values.
--
-- Scope examples:
--   default                           global baseline (all users/tenants)
--   user:5                            user-specific
--   role:admin                        role-specific
--   location:45                       location-specific
--   tenant:abc                        tenant-wide (SaaS)
--   tenant:abc:location:45:user:5     most specific (SaaS, user at location)
--
-- Value column stores scalars as plain strings (e.g. '1', '0', 'true', '42.5')
-- or arrays/objects as JSON (e.g. '{"limit":100}').
--
-- The UNIQUE KEY on (name, scope) enforces one value per flag per scope.
-- The scope index supports the bulk-load query that fetches all scopes in a
-- hierarchy in a single round-trip.
--
-- Compatible with: MySQL 5.7+, MariaDB 10.2+, PostgreSQL 9.5+, SQLite 3.24+
-- For PostgreSQL replace the final ENGINE/CHARSET clause with nothing.

CREATE TABLE features (
    id       BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
    name     VARCHAR(191)     NOT NULL                  COMMENT 'Feature name, e.g. billing.export',
    scope    VARCHAR(191)     NOT NULL DEFAULT 'default' COMMENT 'Flat scope string, e.g. default | user:5 | tenant:abc:location:45:user:5',
    value    TEXT             NOT NULL DEFAULT ''        COMMENT 'Scalar or JSON-encoded value',
    created  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    modified DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_name_scope (name, scope),
    KEY idx_scope (scope)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
