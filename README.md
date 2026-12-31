# postgres-database

A lightweight native PHP 8.4+ package for interacting with PostgreSQL databases. It provides a simple connection wrapper, an environment variable loader, and an Active Record-style base model for building data-driven applications with minimal overhead.

## Features

- **Environment Configuration**: `Dotenv` class to load database credentials (`DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`) from environment variables (`DB_SECURITY_ENVIRONMENT=true`) or `.env` files (`./.env`, then `../.env`) with safe `libpq` escaping.
- **PostgreSQL Connection Wrapper**: `Postgres` singleton class providing static methods for parameterized queries, inserts, updates, deletes, identifier quoting, and boolean normalization over native `pg_*` functions.
- **Active Record Base Model**: Abstract `Model` class that simplifies CRUD operations, supporting soft deletes, `EDITABLE` state protection (including deletes), and standardized response formats.
- **Data Type Casting**: `DataType` constants and `Model::extractDataValues()` for mapping request payloads to typed values (`int`, `float`, `bool`, `string`, `utf-8`, `date`, `datetime`, `array`, `json`, `object`, and nullable support).

## Architecture

```
src/
├── Dotenv.php              # Environment variable loader & safe libpq connection string builder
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

// Fetch all rows
$users = Postgres::fetchAll('SELECT * FROM users');

// Fetch with parameters (safe from SQL injection)
$user = Postgres::fetchAllParams('SELECT * FROM users WHERE id = $1', [1]);

// Insert and get the new ID
$id = Postgres::insert('users', ['name' => 'John', 'email' => 'john@example.com']);

// Update (returns true only when at least one row was affected)
Postgres::update('users', ['name' => 'Jane'], ['id' => 1]);

// Delete (returns true only when at least one row was affected)
Postgres::delete('users', ['id' => 1]);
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

    public function setRequest(array $request): void
    {
        $this->id = (int) ($request['id'] ?? 0);
        $this->setValues(self::extractDataValues([
            'name' => ['datatype' => DataType::STRING],
            'email' => ['datatype' => DataType::STRING],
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

## Available Commands

```bash
composer phpstan       # PHPStan static analysis (level 6)
composer psalm         # Psalm static analysis (level 4)
composer phpcs         # Code style check (PSR-12, summary)
composer phpcs-detail  # Code style check (PSR-12, detailed)
composer phpcs-fixer   # Auto-fix code style to PSR-12
composer test          # Run PHPUnit 12 tests
```

## Requirements

- PHP ^8.4
- ext-pgsql (native PostgreSQL extension)
- ext-mbstring

## License

MIT
