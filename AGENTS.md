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
├── Contracts\
│   ├── ConnectionConfigProvider — interface for DB config loading, DSN, redacted DSN, and statement timeout
│   ├── DatabaseClient           — interface for DB operations, identifier quoting, transactions, and public errors
│   ├── DataRedactor             — interface for sensitive-key matching, text sanitization, redaction, and throwable formatting
│   └── LogWriter                — interface for writing structured log entries
├── Config\
│   ├── DatabaseConfig           — readonly DTO with SSL mode and positive-int validation
│   ├── DotenvParser             — `.env` file parser
│   └── LibpqDsnBuilder          — `libpq` value escaping and DSN formatting (plain/redacted)
├── Sql\
│   └── PostgresIdentifier       — pure PHP identifier quoting, bool param normalization, and `WHERE` clause builder
├── Dotenv                       — implements `ConnectionConfigProvider`; static facade (`connectionStringPg()`, `redactedConnectionString()`, `statementTimeoutMs()`, `provider()`)
├── PostgresClient               — implements `DatabaseClient`; constructor-injected `ConnectionConfigProvider`, optional PSR-3 logger, debug-error flag, extended protocol (`pg_query_params`)
├── Postgres                     — static facade delegating to singleton `PostgresClient` (`client()`)
├── Logging\
│   ├── LogLevel / TransactionStatus — backed enums for log levels and transaction lifecycle states
│   ├── DefaultDataRedactor          — implements `DataRedactor`; OWASP A09 redaction (keys, Luhn cards, JWT/Bearer, PEM, DSN), anti-log-injection, controlled traces
│   ├── SensitiveDataRedactor        — static facade delegating to a default `DefaultDataRedactor`
│   ├── TransactionContext           — UUID v4 transaction entity, lifecycle state, email, operations, metrics + static facade over default registry
│   ├── TransactionContextRegistry   — manages active stack, `byId` map, and pre-transaction email
│   ├── FileLogWriter                — implements `LogWriter`; fail-safe NDJSON writer (`logs/transactions-YYYY-MM-DD.log`, `0640`/`0750`, daily rotation, `error_log()` fallback)
│   ├── TransactionLoggerService     — constructor-injected orchestrator (`LogWriter`, `DataRedactor`, `TransactionContextRegistry`)
│   ├── TransactionLogger            — static facade delegating to `FileLogWriter` + `TransactionLoggerService`
│   └── helpers.php                  — global functions (`log_bind_email()`, `log_tx_*()`) via `autoload.files`
└── Models\
    ├── Model          — abstract; `$id = 0` default, updates `$this->id` after insert, respects `SOFT_DELETE`/`EDITABLE`, `$GUARDED_COLUMNS`, `$HIDDEN_COLUMNS`, `$ALLOWED_COLUMNS`; optional `setDatabaseClient(DatabaseClient)` (defaults to `Postgres::client()`)
    ├── ValueExtractor — pure coercion/validation logic behind `Model::extractDataValues()`
    └── DataType       — class constants (not an enum) for `Model::extractDataValues()` (int, float, bool, string, utf-8, date, datetime, array, json, object)
```

## Non-obvious

- Target runtime is **PHP 8.4+** with `ext-pgsql`, `ext-mbstring`, and `psr/log` ^3.0.
- Psalm enforces `#[\Override]` on all interface method implementations (`MissingOverrideAttribute`).
- `Dotenv` static methods (`connectionStringPg()`, `redactedConnectionString()`, `statementTimeoutMs()`) coexist with `ConnectionConfigProvider`'s instance methods (`getConnectionString()`, `getRedactedConnectionString()`, `getStatementTimeoutMs()`).
- `Dotenv::connectionStringPg()` defaults `DB_SSLMODE` to `require` when `DB_SECURITY_ENVIRONMENT=true` and `prefer` in `.env` mode; `DB_STRICT_ENV=true` fails closed if required keys are missing.
- `PostgresClient::fetchAll()` uses `pg_query_params($conn, $query, [])` to block stacked queries at protocol level.
- `PostgresIdentifier::quote()` (exposed via `Postgres::quoteIdentifier()` and `PostgresClient::quoteIdentifier()`) is pure PHP, rejects control chars and segments > 63 bytes, and lets `Model` validate/build SQL offline.
- `Postgres::getPublicError()` / `PostgresClient::getPublicError()` returns `'Database operation failed'` unless debug errors are enabled. `Model::save()`, `saveById()`, and `updateAndFind()` use `db()->getPublicError()`.
- `Model::buildConditions()` (`private`) auto-appends `soft_delete => false` (when `SOFT_DELETE`) and `editable => true` (when `EDITABLE`) to `save()`, `saveById()`, `update()`, `updateAndFind()`, and `delete()`.
- `ValueExtractor::extract()` (exposed via `Model::extractDataValues()`) strictly validates `DATE`/`DATETIME`, strips NUL bytes, supports `'nullable'`, `'max_length'`, and `'max_depth'` (default 32), and catches `\JsonException`.
- `PGDatabase\Logging` is intentionally decoupled from `Postgres`: no PostgreSQL persistence and no automatic transaction hooks in `Postgres.php` or `PostgresClient.php`.
- `Model` encapsulates a strictly `private` `TransactionLoggerService` (using its own `FileLogWriter`, `DefaultDataRedactor`, and `TransactionContextRegistry`) to automatically log CRUD/SQL operations with no external or subclass access. In `ModelTest` set `LOG_TRANSACTIONS_ENABLED=false`; in `ModelDependencyInjectionTest` point `LOG_DIR` to a temp directory.
- `TransactionLogger::getEffectiveRetentionDays()` is `public` so `TransactionLoggerTest` can invoke it via reflection while keeping PHPStan `method.unused` clean.
- Always call `TransactionLogger::reset()` in `setUp()`/`tearDown()` of logging tests and write logs to a temp directory.
