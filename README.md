# postgres-database

A lightweight native PHP 8.4+ package for interacting with PostgreSQL databases. It provides a hardened connection wrapper, a TLS-aware environment loader, and an Active Record-style base model for building data-driven applications with minimal overhead.

## Features

- **Environment Configuration**: `Dotenv` loads database credentials from environment variables (`DB_SECURITY_ENVIRONMENT=true`) or `.env` files (`./.env`, then `../.env`, or an explicit path via `Dotenv::setEnvFile()`), with `libpq` escaping, `DB_SSLMODE` allowlist validation (`require` default in env mode, `prefer` locally), `DB_CONNECT_TIMEOUT`, `DB_STATEMENT_TIMEOUT`, optional TLS certificates (`DB_SSLROOTCERT`, `DB_SSLCERT`, `DB_SSLKEY`), `DB_STRICT_ENV=true` fail-closed mode, and `Dotenv::redactedConnectionString()`.
- **PostgreSQL Connection Wrapper**: `Postgres` singleton using extended protocol (`pg_query_params()` for all queries including `fetchAll()` to prevent stacked queries), identifier quoting with control-char and 63-byte checks, boolean normalization, real affected-row checks, transactions (`beginTransaction()`, `commit()`, `rollback()`, `transaction()`), optional PSR-3 logging, and safe public errors (`getPublicError()` / `setDebugErrors()`).
- **Active Record Base Model**: Abstract `Model` class supporting soft deletes, `EDITABLE` state protection (including `delete()`), mass-assignment protection (`$GUARDED_COLUMNS`), hidden output columns (`$HIDDEN_COLUMNS`), column allowlists (`$ALLOWED_COLUMNS`), and strict `ORDER BY` validation.
- **Data Type Casting**: `DataType` constants and `Model::extractDataValues()` supporting `int`, `float`, `bool`, `string`, `utf-8`, strict `date`/`datetime`, `array`, `json`, `object`, `nullable`, `max_length`, `max_depth`, and NUL-byte stripping.
- **Structured Transaction Logging (OWASP A09)**: Decoupled `PGDatabase\Logging` module writing NDJSON logs (`logs/transactions-YYYY-MM-DD.log`) with daily rotation, `0640`/`0750` permissions, sensitive-data redaction, anti-log-injection sanitization, controlled stack traces (no `args`), fail-safe `error_log()` fallback, and global helpers (`log_bind_email()`, `log_tx_*()`). No database persistence and no automatic hooks inside `Postgres`.

## Architecture

```
src/
├── Dotenv.php              # Environment variable loader, TLS/timeouts & safe libpq DSN builder
├── Postgres.php            # Singleton wrapper over native PHP pg_* functions
├── Logging/
│   ├── LogLevel.php              # Enum: INFO, WARNING, ERROR, CRITICAL
│   ├── TransactionStatus.php     # Enum: STARTED, IN_PROGRESS, COMMITTED, ROLLED_BACK, FAILED
│   ├── SensitiveDataRedactor.php # OWASP A09 redaction, anti-log-injection & safe stack traces
│   ├── TransactionContext.php    # UUID v4, lifecycle state, pre/post email & metrics
│   ├── TransactionLogger.php     # Fail-safe NDJSON logger, daily rotation & 0640 permissions
│   └── helpers.php               # Global helpers: log_bind_email(), log_tx_*() (autoload.files)
├── Models/
│   ├── Model.php           # Abstract Active Record base class
│   └── DataType.php        # Data type constants for casting
├── Views/                  # Reserved for future view renderers
examples/
└── transaction_logging_example.php
```

## Quick Start

```php
use PGDatabase\Postgres;
use PGDatabase\Dotenv;

// Connection string is auto-generated from environment or .env
$connectionString = Dotenv::connectionStringPg();

// Fetch all rows (uses extended protocol)
$users = Postgres::fetchAll('SELECT * FROM users');

// Fetch with parameters (safe from SQL injection)
$user = Postgres::fetchAllParams('SELECT * FROM users WHERE id = $1', [1]);

// Insert and get the new ID
$id = Postgres::insert('users', ['name' => 'John', 'email' => 'john@example.com']);

// Update (returns true only when at least one row was affected)
Postgres::update('users', ['name' => 'Jane'], ['id' => 1]);

// Delete (returns true only when at least one row was affected)
Postgres::delete('users', ['id' => 1]);

// Transactions
$result = Postgres::transaction(static function (): int {
    return Postgres::insert('users', ['name' => 'Alice']);
});
```

## Working with Models

Create a model extending `PGDatabase\Models\Model`:

```php
use PGDatabase\Models\DataType;
use PGDatabase\Models\Model;

class User extends Model
{
    protected string $TABLE_NAME = 'users';
    protected string $ORDER_BY_COLUMNS = 'id DESC';
    protected bool $EDITABLE = true;
    protected bool $SOFT_DELETE = true;
    protected array $GUARDED_COLUMNS = ['id', 'soft_delete', 'editable'];
    protected array $HIDDEN_COLUMNS = ['password_hash'];
    protected array $ALLOWED_COLUMNS = ['name', 'email', 'age'];

    public function setRequest(array $request): void
    {
        $this->id = (int) ($request['id'] ?? 0);
        $this->setValues(self::extractDataValues([
            'name' => ['datatype' => DataType::STRING, 'max_length' => 100],
            'email' => ['datatype' => DataType::STRING, 'max_length' => 255],
            'age' => ['datatype' => DataType::INT],
        ], $request));
    }

    public function getData(): array
    {
        return $this->getValues();
    }
}

$user = new User();
$user->setRequest(['name' => 'John', 'email' => 'john@test.com', 'age' => 30]);
$result = $user->save(); // Insert (updates $this->id automatically)
$result = $user->save(); // Update
```

## Transaction Logging (NDJSON / OWASP A09)

The logging module is completely decoupled from `Postgres` (no DB table persistence and no automatic hooks). Global helpers are loaded automatically via Composer `autoload.files`.

```php
$txId = log_tx_start('orders.create', ['source' => 'checkout']);
log_bind_email('ana.gomez@empresa.com'); // Works before or inside a transaction

log_tx_query(
    'INSERT INTO "orders" ("customer_email", "total", "api_token") VALUES ($1, $2, $3);',
    ['customer_email' => 'ana.gomez@empresa.com', 'total' => 150.5, 'api_token' => 'secret'],
    durationMs: 3.41,
    affectedRows: 1,
    success: true,
    transactionId: $txId
);

log_tx_commit($txId);
```

Run the full runnable example:

```bash
php examples/transaction_logging_example.php
```

Example NDJSON output lines:

```json
{"timestamp":"2026-12-31T15:45:10.123456-04:00","level":"INFO","event":"transaction.started","transaction_id":"9f3c7e12-4b8d-4a21-9c10-6e2b71f4a801","process":"orders.create","status":"STARTED","email":"ana.gomez@empresa.com","origin":{"channel":"cli","script":"examples/transaction_logging_example.php"}}
{"timestamp":"2026-12-31T15:45:10.128910-04:00","level":"INFO","event":"transaction.query","transaction_id":"9f3c7e12-4b8d-4a21-9c10-6e2b71f4a801","process":"orders.create","status":"IN_PROGRESS","email":"ana.gomez@empresa.com","origin":{"channel":"cli","script":"examples/transaction_logging_example.php"},"operation":{"type":"INSERT","sql":"INSERT INTO \"orders\" (\"customer_email\", \"total\", \"api_token\") VALUES ($1, $2, $3);","params":{"customer_email":"ana.gomez@empresa.com","total":150.5,"api_token":"[REDACTED]"},"duration_ms":3.41,"affected_rows":1,"success":true,"db_error_code":null}}
{"timestamp":"2026-12-31T15:45:10.133012-04:00","level":"INFO","event":"transaction.committed","transaction_id":"9f3c7e12-4b8d-4a21-9c10-6e2b71f4a801","process":"orders.create","status":"COMMITTED","email":"ana.gomez@empresa.com","origin":{"channel":"cli","script":"examples/transaction_logging_example.php"},"metrics":{"duration_ms":9.556,"memory_peak_bytes":2097152,"memory_peak_mb":2,"operations_count":1}}
```

## Security Notes

- Keep `.env` out of Git (`.gitignore` already excludes it). Use `DB_SECURITY_ENVIRONMENT=true` and `DB_STRICT_ENV=true` in production.
- Configure a least-privilege PostgreSQL role instead of the `postgres` superuser.
- Errors returned by `Model::save()`, `saveById()`, and `updateAndFind()` return `'Database operation failed'` by default. Attach a PSR-3 logger via `Postgres::setLogger($logger)` for diagnostics; enable `Postgres::setDebugErrors(true)` only in local development.

## Available Commands

```bash
composer phpstan       # PHPStan static analysis (level 6)
composer psalm         # Psalm static analysis (level 4)
composer phpcs         # Code style check (PSR-12, summary)
composer phpcs-detail  # Code style check (PSR-12, detailed)
composer phpcs-fixer   # Auto-fix code style to PSR-12
composer test          # Run PHPUnit 12 tests
composer audit         # Check dependencies for known advisories
```

## Requirements

- PHP ^8.4
- ext-pgsql (native PostgreSQL extension)
- ext-mbstring
- psr/log ^3.0

## License

MIT
