## Commands

```bash
composer phpstan       # PHPStan 2 (level 6, PHP 8.4)
composer psalm         # Psalm (level 4, PHP 8.4)
composer phpcs         # PSR-12 summary (PHPCS 4)
composer phpcs-detail  # PSR-12 detailed report
composer phpcs-fixer   # Auto-fix PSR-12
composer test          # PHPUnit 12 (fails on warnings/deprecations)
```

## Test quirks

- **PostgresTest** and **ModelTest** run offline — force `DB_SECURITY_ENVIRONMENT=true`, `DB_HOST=127.0.0.1` (not `localhost`) for instant "Connection refused" instead of OS timeout, and call `Postgres::reset()` in `setUp()`/`tearDown()` for singleton isolation.
- **DotenvTest** isolates each test by `chdir()` into a temp dir and cleans up in `finally`. Clears `DB_SECURITY_ENVIRONMENT` and DB env vars in `setUp()`/`tearDown()`.

## Architecture

```
PGDatabase\
├── Dotenv       — static `connectionStringPg()`; loads from env (`DB_SECURITY_ENVIRONMENT=true`) or `./.env` then `../.env` with libpq escaping
├── Postgres     — singleton, static methods; wraps pg_connect/pg_query/pg_query_params with identifier quoting, bool normalization, and real affected-row checks
└── Models\
    ├── Model    — abstract; `$id = 0` default, updates `$this->id` after insert, respects `SOFT_DELETE` and `EDITABLE` (including `delete()`)
    └── DataType — constants for `Model::extractDataValues()` (int, float, bool, string, utf-8, date, datetime, array, json, object)
```

## Non-obvious

- Target runtime is **PHP 8.4+** with `ext-pgsql` and `ext-mbstring`.
- `Postgres::quoteIdentifier()` is pure PHP (does not require an active connection) so `Model` can validate/build SQL consistently offline.
- `Postgres::update()` and `Postgres::delete()` use parameterized `pg_query_params()` and return `pg_affected_rows() > 0` (no false positives for 0 matching rows).
- `Postgres::close()` / `Postgres::reset()` safely no-op when disconnected, close active connections, and reset the singleton.
- `Postgres::getError()` returns `''` before any connection attempt, the captured connection warning after a failed connect, or `pg_last_error()` when connected.
- `Model::buildConditions()` (`private`) auto-appends `soft_delete => false` (when `SOFT_DELETE`) and `editable => true` (when `EDITABLE`) to `save()`, `saveById()`, `update()`, `updateAndFind()`, and `delete()`.
- `Model::extractDataValues()` handles all `DataType` constants and supports `'nullable' => true`.
