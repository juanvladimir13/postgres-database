# postgres-database

A lightweight native PHP 8.4+ package for interacting with PostgreSQL databases. It provides a hardened connection wrapper, a TLS-aware environment loader, and an Active Record-style base model for building data-driven applications with minimal overhead.

## Features

- **Environment Configuration**: `Dotenv` loads database credentials from environment variables (`DB_SECURITY_ENVIRONMENT=true`) or `.env` files (`./.env`, then `../.env`, or an explicit path via `Dotenv::setEnvFile()`), with `libpq` escaping, `DB_SSLMODE` allowlist validation (`require` default in env mode, `prefer` locally), `DB_CONNECT_TIMEOUT`, `DB_STATEMENT_TIMEOUT`, optional TLS certificates (`DB_SSLROOTCERT`, `DB_SSLCERT`, `DB_SSLKEY`), `DB_STRICT_ENV=true` fail-closed mode, and `Dotenv::redactedConnectionString()`.
- **PostgreSQL Connection Wrapper**: `Postgres` singleton using extended protocol (`pg_query_params()` for all queries including `fetchAll()` to prevent stacked queries), identifier quoting with control-char and 63-byte checks, boolean normalization, real affected-row checks, transactions (`beginTransaction()`, `commit()`, `rollback()`, `transaction()`), optional PSR-3 logging, and safe public errors (`getPublicError()` / `setDebugErrors()`).
- **Active Record Base Model**: Abstract `Model` class supporting soft deletes, `EDITABLE` state protection (including `delete()`), mass-assignment protection (`$GUARDED_COLUMNS`), hidden output columns (`$HIDDEN_COLUMNS`), column allowlists (`$ALLOWED_COLUMNS`), and strict `ORDER BY` validation.
- **Data Type Casting**: `DataType` constants and `Model::extractDataValues()` supporting `int`, `float`, `bool`, `string`, `utf-8`, strict `date`/`datetime`, `array`, `json`, `object`, `nullable`, `max_length`, `max_depth`, and NUL-byte stripping.

## Architecture

```
src/
├── Dotenv.php              # Environment variable loader, TLS/timeouts & safe libpq DSN builder
├── Postgres.php            # Singleton wrapper over native PHP pg_* functions
├── Models/
│   ├── Model.php           # Abstract Active Record base class
│   └── DataType.php        # Data type constants for casting
├── Views/                  # Reserved for future view renderers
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
