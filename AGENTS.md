## Commands

```bash
composer phpstan       # PHPStan 2 (level 6, PHP 8.4)
composer psalm         # Psalm (level 4, PHP 8.4)
composer phpcs         # PSR-12 summary (PHPCS 4)
composer phpcs-detail  # PSR-12 detailed report
composer phpcs-fixer   # Auto-fix PSR-12
composer test          # PHPUnit 12 (fails on warnings/deprecations)
composer audit         # Check dependency advisories
```

## Test quirks

- **PostgresTest** and **ModelTest** run offline — force `DB_SECURITY_ENVIRONMENT=true`, `DB_HOST=127.0.0.1` (not `localhost`) for instant "Connection refused" instead of OS timeout, and call `Postgres::reset()` in `setUp()`/`tearDown()` for singleton, logger, and debug-error isolation.
- **DotenvTest** isolates each test by `chdir()` into a temp dir and cleans up in `finally`. Calls `Dotenv::reset()` and clears `DB_SECURITY_ENVIRONMENT`, `DB_STRICT_ENV`, and DB/TLS env vars in `setUp()`/`tearDown()`.

## Architecture

```
PGDatabase\
├── Dotenv       — static `connectionStringPg()` / `redactedConnectionString()` / `statementTimeoutMs()`; TLS (`DB_SSLMODE`, certs), timeouts, `DB_STRICT_ENV`, and `libpq` escaping
├── Postgres     — singleton, static methods; extended protocol (`pg_query_params`), identifier quoting, bool normalization, affected-row checks, transactions, PSR-3 logger, and safe public errors
├── Logging\
│   ├── LogLevel / TransactionStatus — backed enums for log levels and transaction lifecycle states
│   ├── SensitiveDataRedactor        — OWASP A09 redaction (keys, Luhn cards, JWT/Bearer, PEM, DSN), anti-log-injection, controlled traces
│   ├── TransactionContext           — UUID v4, lifecycle state, active stack, pre-transaction email, metrics
│   ├── TransactionLogger            — fail-safe NDJSON writer (`logs/transactions-YYYY-MM-DD.log`, `0640`/`0750`, daily rotation, `error_log()` fallback)
│   └── helpers.php                  — global functions (`log_bind_email()`, `log_tx_*()`) via `autoload.files`
└── Models\
    ├── Model    — abstract; `$id = 0` default, updates `$this->id` after insert, respects `SOFT_DELETE`/`EDITABLE`, `$GUARDED_COLUMNS`, `$HIDDEN_COLUMNS`, `$ALLOWED_COLUMNS`
    └── DataType — constants for `Model::extractDataValues()` (int, float, bool, string, utf-8, date, datetime, array, json, object)
```

## Non-obvious

- Target runtime is **PHP 8.4+** with `ext-pgsql`, `ext-mbstring`, and `psr/log` ^3.0.
- `Dotenv::connectionStringPg()` defaults `DB_SSLMODE` to `require` when `DB_SECURITY_ENVIRONMENT=true` and `prefer` in `.env` mode; `DB_STRICT_ENV=true` fails closed if required keys are missing.
- `Postgres::fetchAll()` uses `pg_query_params($conn, $query, [])` to block stacked queries at protocol level.
- `Postgres::quoteIdentifier()` is pure PHP, rejects control chars and segments > 63 bytes, and lets `Model` validate/build SQL offline.
- `Postgres::getPublicError()` returns `'Database operation failed'` unless `Postgres::setDebugErrors(true)` is enabled. `Model::save()`, `saveById()`, and `updateAndFind()` use `getPublicError()`.
- `Model::buildConditions()` (`private`) auto-appends `soft_delete => false` (when `SOFT_DELETE`) and `editable => true` (when `EDITABLE`) to `save()`, `saveById()`, `update()`, `updateAndFind()`, and `delete()`.
- `Model::extractDataValues()` strictly validates `DATE`/`DATETIME`, strips NUL bytes, supports `'nullable'`, `'max_length'`, and `'max_depth'` (default 32), and catches `\JsonException`.
- `PGDatabase\Logging` is intentionally decoupled from `Postgres`: no PostgreSQL persistence and no automatic transaction hooks in `Postgres.php`.
- Always call `TransactionLogger::reset()` in `setUp()`/`tearDown()` of logging tests and write logs to a temp directory.
