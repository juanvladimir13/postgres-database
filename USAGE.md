# Guía de uso de `juanvladimir13/postgres-database`

Guía práctica en español para configurar, usar y probar el paquete `postgres-database` en **PHP 8.4+**, cubriendo tanto las **fachadas estáticas** (compatibilidad directa) como la **arquitectura modular con inyección de dependencias (SOLID)**.

---

## 1. Requisitos e instalación

- **PHP:** `^8.4`
- **Extensiones:** `ext-pgsql`, `ext-mbstring`
- **Dependencia:** `psr/log` `^3.0`

Instalación con Composer:

```bash
composer require juanvladimir13/postgres-database
```

El autoloader registra:
- PSR-4: `PGDatabase\` → `src/`
- `autoload.files`: `src/Logging/helpers.php` (carga automáticamente `log_bind_email()` y `log_tx_*()`)

---

## 2. Arquitectura actual del paquete

```text
PGDatabase\
├── Contracts\
│   ├── ConnectionConfigProvider   # Carga de configuración, DSN, DSN redactado y statement timeout
│   ├── DatabaseClient             # Operaciones SQL, quoting, transacciones y errores públicos
│   ├── DataRedactor               # Detección de claves sensibles, sanitización, redacción y traces
│   └── LogWriter                  # Escritura de entradas estructuradas de log
├── Config\
│   ├── DatabaseConfig             # DTO readonly con validación de SSL mode y enteros positivos
│   ├── DotenvParser               # Parser de archivos .env
│   └── LibpqDsnBuilder            # Escape libpq y construcción de DSN (plain / redactado)
├── Sql\
│   └── PostgresIdentifier         # Quoting puro de identificadores, normalización de bool y WHERE
├── Dotenv                         # Implementa ConnectionConfigProvider + fachada estática
├── PostgresClient                 # Implementa DatabaseClient (inyección por constructor)
├── Postgres                       # Fachada estática que delega en PostgresClient
├── Models\
│   ├── Model                      # Clase base Active Record (DatabaseClient opcional + logger privado encapsulado)
│   ├── ValueExtractor             # Coerción/validación usada por Model::extractDataValues()
│   └── DataType                   # Constantes de tipos para extractDataValues()
└── Logging\
    ├── LogLevel                   # Backed enum: INFO, WARNING, ERROR, CRITICAL
    ├── TransactionStatus          # Backed enum: STARTED, IN_PROGRESS, COMMITTED, ROLLED_BACK, FAILED
    ├── DefaultDataRedactor        # Implementa DataRedactor (OWASP A09)
    ├── SensitiveDataRedactor      # Fachada estática hacia DefaultDataRedactor
    ├── TransactionContext         # Entidad de transacción (UUID v4, estado, operaciones, métricas)
    ├── TransactionContextRegistry # Pila activa, mapa byId y email pre-vinculado
    ├── FileLogWriter              # Implementa LogWriter (NDJSON, rotación diaria, permisos 0640/0750)
    ├── TransactionLoggerService   # Orquestador inyectable del ciclo de vida de transacciones
    ├── TransactionLogger          # Fachada estática hacia FileLogWriter + TransactionLoggerService
    └── helpers.php                # Helpers globales: log_bind_email(), log_tx_*()
```

---

## 3. Configuración de conexión (`.env` y variables de entorno)

Copia [`.env.template`](.env.template) a `.env` para desarrollo local (`.env` debe permanecer fuera de Git):

```dotenv
DB_DATABASE=postgres
DB_PASSWORD=changeme
DB_HOST=127.0.0.1
DB_PORT=5432
DB_USERNAME=app_user
DB_SSLMODE=require
DB_CONNECT_TIMEOUT=5

# Opcionales:
# DB_STATEMENT_TIMEOUT=5000          # ms
# DB_SSLROOTCERT=/path/to/ca.pem
# DB_SSLCERT=/path/to/client.pem
# DB_SSLKEY=/path/to/client.key
# DB_STRICT_ENV=true                 # Falla cerrado si faltan DB_HOST, DB_DATABASE o DB_USERNAME

# Logging de transacciones (NDJSON):
# LOG_DIR=./logs
# LOG_RETENTION_DAYS=30
# LOG_TRANSACTIONS_ENABLED=true
```

### Modos de carga en `Dotenv`

| Modo | Activación | Comportamiento |
|---|---|---|
| Archivo `.env` (por defecto) | `DB_SECURITY_ENVIRONMENT` distinto de `'true'` | Busca `./.env`, luego `../.env`, o la ruta configurada con `Dotenv::setEnvFile('/ruta/.env')` / `new Dotenv('/ruta/.env')`. `DB_SSLMODE` por defecto: `prefer`. |
| Entorno seguro (producción) | `DB_SECURITY_ENVIRONMENT=true` | Lee variables del entorno del SO (`getenv()` / `$_ENV`). Ignora `.env`. `DB_SSLMODE` por defecto: `require`. |
| Estricto (fail-closed) | `DB_STRICT_ENV=true` | Lanza `\RuntimeException` si falta `.env` legible o si faltan `DB_HOST`, `DB_DATABASE` o `DB_USERNAME`. |

### Inspeccionar DSN de forma segura

```php
use PGDatabase\Dotenv;

$dsn = Dotenv::connectionStringPg();          // Para conectar (contiene password)
$safeDsn = Dotenv::redactedConnectionString(); // Seguro para logs (password='***')
$timeoutMs = Dotenv::statementTimeoutMs();     // ?int en milisegundos
```

Valores permitidos para `DB_SSLMODE`: `disable`, `allow`, `prefer`, `require`, `verify-ca`, `verify-full`. `DB_PORT` se valida en el rango `1..65535`. Las instancias `new Dotenv()` están aisladas del path global configurado con `Dotenv::setEnvFile()`.

---

## 4. Dos formas de usar el paquete

### Opción A: Fachadas estáticas (rápido / apps simples)

```php
use PGDatabase\Dotenv;
use PGDatabase\Postgres;

Dotenv::setEnvFile(__DIR__ . '/.env');

$rows = Postgres::fetchAllParams(
    'SELECT id, name FROM users WHERE active = $1',
    [true]
);
```

### Opción B: Inyección de dependencias (SOLID / recomendado para apps modulares y tests)

```php
use PGDatabase\Dotenv;
use PGDatabase\Logging\DefaultDataRedactor;
use PGDatabase\Logging\FileLogWriter;
use PGDatabase\Logging\TransactionContextRegistry;
use PGDatabase\Logging\TransactionLoggerService;
use PGDatabase\PostgresClient;

// 1. Configuración y cliente de PostgreSQL
$configProvider = new Dotenv(__DIR__ . '/.env');
$db = new PostgresClient(
    configProvider: $configProvider,
    logger: $psrLogger,      // Psr\Log\LoggerInterface|null
    debugErrors: false       // true solo en desarrollo local
);

// 2. Modelo con cliente inyectado
$order = new OrderModel();
$order->setDatabaseClient($db);

// 3. Logging estructurado desacoplado
$redactor = new DefaultDataRedactor(['merchant_secret']);
$writer = new FileLogWriter($redactor);
$writer->configure(logDir: __DIR__ . '/logs', retentionDays: 30);

$txLogger = new TransactionLoggerService(
    writer: $writer,
    redactor: $redactor,
    registry: new TransactionContextRegistry()
);
```

---

## 5. Consultas y transacciones con PostgreSQL

Tanto `Postgres` (estático) como `PostgresClient` (instancia) exponen la misma API:

```php
// Lectura sin parámetros (usa pg_query_params con [] para bloquear stacked queries)
$users = Postgres::fetchAll('SELECT id, name FROM users');

// Lectura parametrizada (segura contra SQL injection; normaliza bool a 'true'/'false')
$user = Postgres::fetchAllParams(
    'SELECT id, name FROM users WHERE email = $1 AND active = $2',
    ['ana@empresa.com', true]
);

// Inserción (retorna ID entero generado, 0 si falló, o lanza \UnexpectedValueException si la PK no es entera)
$id = Postgres::insert('users', ['name' => 'Ana', 'active' => true]);

// Actualización (retorna true solo si pg_affected_rows() > 0)
$updated = Postgres::update('users', ['name' => 'Ana Gómez'], ['id' => $id]);

// Eliminación (retorna true solo si pg_affected_rows() > 0)
$deleted = Postgres::delete('users', ['id' => $id]);

// Transacción automática (hace BEGIN, COMMIT y ROLLBACK en caso de excepción)
$newId = Postgres::transaction(static function () use ($db): int {
    $id = $db->insert('orders', ['total' => 99.50]);
    $db->update('inventory', ['stock' => 4], ['product_id' => 10]);
    return $id;
});

// Quoting seguro de identificadores (rechaza caracteres de control y segmentos > 63 bytes)
$quoted = Postgres::quoteIdentifier('public.orders'); // "public"."orders"

// Mensaje de error seguro para usuarios finales
$publicMessage = $db->getPublicError(); // 'Database operation failed' si debugErrors=false
```

---

## 6. Modelos Active Record (`Model`, `DataType`, `ValueExtractor`)

Extiende `PGDatabase\Models\Model` e implementa `setRequest()` y `getData()`:

```php
use PGDatabase\Models\DataType;
use PGDatabase\Models\Model;

final class UserModel extends Model
{
    protected string $TABLE_NAME = 'users';
    protected string $ORDER_BY_COLUMNS = 'id DESC';
    protected bool $EDITABLE = true;
    protected bool $SOFT_DELETE = true;
    protected array $GUARDED_COLUMNS = ['id', 'soft_delete', 'editable'];
    protected array $HIDDEN_COLUMNS = ['password_hash'];
    protected array $ALLOWED_COLUMNS = ['name', 'email', 'age', 'active'];

    public function setRequest(array $request): void
    {
        $this->id = (int) ($request['id'] ?? 0);
        $this->setValues(self::extractDataValues([
            'name' => ['datatype' => DataType::UTF8, 'max_length' => 100],
            'email' => ['datatype' => DataType::STRING, 'max_length' => 255],
            'age' => ['datatype' => DataType::INT, 'default' => 0],
            'active' => ['datatype' => DataType::BOOL, 'default' => true],
        ], $request));
    }

    public function getData(): array
    {
        return $this->getValues();
    }
}
```

### Propiedades configurables en `Model`

| Propiedad | Por defecto | Propósito |
|---|---|---|
| `$TABLE_NAME` | `''` | Nombre de la tabla en PostgreSQL (se valida y cita con `quoteIdentifier()`). |
| `$ORDER_BY_COLUMNS` | `'id'` | Orden usado por `findAll()` y `findAllAndDeleted()`. Validado estrictamente. |
| `$EDITABLE` | `false` | Si es `true`, `update()`, `save()`, `saveById()`, `updateAndFind()` y `delete()` filtran por `editable = true`. |
| `$SOFT_DELETE` | `false` | Si es `true`, `delete()` marca `soft_delete = true` y las lecturas/actualizaciones excluyen registros borrados. |
| `$GUARDED_COLUMNS` | `['id', 'soft_delete', 'editable']` | Columnas bloqueadas ante asignación masiva al insertar/actualizar. |
| `$HIDDEN_COLUMNS` | `[]` | Columnas eliminadas de las respuestas de `find*()`. |
| `$ALLOWED_COLUMNS` | `[]` | Allowlist de columnas para `find*()`, `saveById()`, `updateAndFind()` y `ORDER BY` (si está vacía, permite cualquiera excepto validación de identificador). |

### Constantes de `DataType` (para `Model::extractDataValues()` / `ValueExtractor::extract()`)

| Constante | Resultado |
|---|---|
| `DataType::INT` | Entero (`int`), usa `default` si no es numérico. |
| `DataType::FLOAT` | Decimal (`float`), usa `default` si no es numérico. |
| `DataType::BOOL` | Booleano (`bool`) usando `FILTER_VALIDATE_BOOLEAN`. |
| `DataType::STRING` | Texto recortado sin bytes NUL. |
| `DataType::STRING_UPPER` | Igual que `STRING`, en mayúsculas ASCII. |
| `DataType::UTF8` | Texto convertido/normalizado a UTF-8, recortado y sin bytes NUL. |
| `DataType::UTF8_UPPER` | Igual que `UTF8`, en mayúsculas multibyte UTF-8. |
| `DataType::DATE` | Fecha validada estrictamente en formato `Y-m-d` (o `null` si `nullable => true`). |
| `DataType::DATETIME` | Fecha/hora validada en formato `Y-m-d H:i:s` (acepta ISO-8601). |
| `DataType::ARRAY` | Array PHP o JSON string decodificado a array. |
| `DataType::JSON` | String JSON validado (re-codifica arrays/objetos con `JSON_THROW_ON_ERROR`). |
| `DataType::OBJECT` | Objeto PHP, array casteado a `(object)` o JSON decodificado a objeto. |

Opciones soportadas por atributo en `extractDataValues()`: `datatype`, `default`, `nullable`, `max_length`, `max_depth` (por defecto `32`, rango `1..512`).

### Métodos CRUD disponibles en `Model`

- **Guardar / actualizar:** `save()`, `saveById($id, $columnName, $values = [])`, `update($set, $where)`, `updateAndFind($set, $where, $findId, $findColumn = 'id')`.
- **Consultar:** `find($value, $column = 'id')`, `findAndDeleted($value, $column = 'id')`, `findAll()`, `findAllAndDeleted()`.
- **Ciclo de vida:** `delete($id)`, `restore($id)` (requiere `$SOFT_DELETE = true`), `onEditable($id)` y `offEditable($id)` (requieren `$EDITABLE = true`).

> [!NOTE]
> `Model::save()` actualiza `$this->id` tras un `INSERT` exitoso; la siguiente llamada a `save()` ejecutará `UPDATE` sobre ese registro.

### Logging automático encapsulado en `Model`

Cada operación CRUD y consulta SQL en `Model` (`save`, `saveById`, `updateAndFind`, `update`, `restore`, `onEditable`, `offEditable`, `delete`, `find`, `findAndDeleted`, `findAll`, `findAllAndDeleted`) se registra automáticamente en NDJSON mediante una instancia **estrictamente privada** de `TransactionLoggerService` (con sus propios `FileLogWriter`, `DefaultDataRedactor` y `TransactionContextRegistry`).

- **Sin acceso externo ni desde subclases:** `$transactionLogger`, `logger()`, `executeLogged()` y `fetchSingle()` son `private`; no existen getters ni setters.
- **Registro fiel del resultado:** si una escritura o `SELECT` falla, se registra `success: false` y la transacción se cierra con `ROLLED_BACK`. Además, `save()`, `saveById()` y `updateAndFind()` incluyen el `SELECT` de retorno dentro de la misma transacción y devuelven `'Record not found or not editable'` cuando se afectan 0 filas sin error de BD.
- **Control por entorno:** usa `LOG_DIR`, `LOG_RETENTION_DAYS` y `LOG_TRANSACTIONS_ENABLED` (por ejemplo, `LOG_TRANSACTIONS_ENABLED=false` para desactivarlo en pruebas unitarias).
- **Nota sobre `Postgres` / `PostgresClient`:** siguen desacoplados de `PGDatabase\Logging`; el logging automático reside únicamente encapsulado dentro de `Model`.

---

## 7. Logging estructurado de transacciones (NDJSON / OWASP A09)

El módulo `PGDatabase\Logging` es **intencionalmente independiente de `Postgres`**: no crea tablas ni instala hooks automáticos. Escribe archivos NDJSON (`logs/transactions-YYYY-MM-DD.log`) con permisos `0640`/`0750`, rotación/limpieza diaria y fallback seguro a `error_log()`.

### Uso con helpers globales

```php
log_bind_email('ana.gomez@empresa.com'); // Válido antes o dentro de la transacción
$txId = log_tx_start('orders.create', ['source' => 'checkout']);

log_tx_query(
    'INSERT INTO "orders" ("total", "api_token") VALUES ($1, $2);',
    ['total' => 150.50, 'api_token' => 'sk_live_secret'],
    durationMs: 3.4,
    affectedRows: 1,
    success: true,
    transactionId: $txId
);

log_tx_commit($txId);
```

### Uso inyectable con `TransactionLoggerService`

```php
$redactor = new DefaultDataRedactor(['merchant_secret']);
$writer = new FileLogWriter($redactor);
$writer->configure(
    logDir: '/var/log/mi-app',
    retentionDays: 14,
    filePrefix: 'orders'
);
$writer->setFallbackHandler(static function (string $message): void {
    // Enviar alerta o fallback alternativo si el disco no tiene permisos
});

$logger = new TransactionLoggerService($writer, $redactor, new TransactionContextRegistry());
$ctx = $logger->start('orders.create', ['merchant_secret' => 'top-secret']);
$logger->bindEmail('ana.gomez@empresa.com', $ctx->getTransactionId());
$logger->commit($ctx->getTransactionId());
```

`DefaultDataRedactor` redacta automáticamente:
- Claves sensibles (`password`, `token`, `api_key`, `authorization`, `cookie`, `cvv`, `ssn`, `private_key`, etc.) y las que registres manualmente.
- Tarjetas de crédito válidas según algoritmo **Luhn** (`[REDACTED_CARD]`).
- Tokens `Bearer` y **JWT** (`[REDACTED_TOKEN]`).
- Llaves privadas **PEM** (`[REDACTED_KEY]`).
- Credenciales en DSN y URLs (`user:[REDACTED]@host`, incluso si la contraseña contiene `@`).
- Detección de tipo SQL (`SELECT`, `INSERT`, `UPDATE`, `DELETE`, `DDL`) ignorando comentarios iniciales (`--` y `/* ... */`).
- Validación anti-path-traversal (`..` y bytes `\0`) tanto en `LOG_DIR` como en `FileLogWriter::configure()`.
- Herencia de email desde el contexto padre activo en transacciones anidadas.
- Caracteres de control/saltos de línea para prevenir **log injection**.

---

## 8. Ejemplo completo ejecutable

Ejecuta el ejemplo integral (funciona **offline** con un `DatabaseClient` en memoria si no hay PostgreSQL disponible, o contra PostgreSQL real si está conectado):

```bash
php examples/complete_usage_example.php
```

También existe un ejemplo enfocado exclusivamente en logging:

```bash
php examples/transaction_logging_example.php
```

---

## 9. Buenas prácticas de seguridad

1. En producción usa `DB_SECURITY_ENVIRONMENT=true` y `DB_STRICT_ENV=true` en lugar de archivos `.env`.
2. Configura un rol de PostgreSQL con **mínimo privilegio** (no uses el superusuario `postgres`).
3. Mantén `debugErrors: false` en producción para que `getPublicError()` devuelva `'Database operation failed'` y registra los errores reales mediante un `LoggerInterface` PSR-3.
4. No imprimas ni registres `Dotenv::connectionStringPg()`; usa `Dotenv::redactedConnectionString()`.
5. Usa siempre `$GUARDED_COLUMNS`, `$HIDDEN_COLUMNS` y `$ALLOWED_COLUMNS` en tus modelos.

---

## 10. Pruebas unitarias con dobles/fakes

Gracias a los contratos en `src/Contracts/`, puedes probar modelos y servicios sin base de datos ni acceso a disco:

```php
use PGDatabase\Contracts\LogWriter;
use PGDatabase\Logging\DefaultDataRedactor;
use PGDatabase\Logging\TransactionContextRegistry;
use PGDatabase\Logging\TransactionLoggerService;

$entries = [];
$fakeWriter = new class ($entries) implements LogWriter {
    /** @param list<array<string, mixed>> $entries */
    public function __construct(private array &$entries)
    {
    }

    #[\Override]
    public function write(array $entry): void
    {
        $this->entries[] = $entry;
    }
};

$service = new TransactionLoggerService(
    $fakeWriter,
    new DefaultDataRedactor(),
    new TransactionContextRegistry()
);

$ctx = $service->start('orders.create', ['password' => 'secret']);
$service->commit($ctx->getTransactionId());
```

De forma similar, puedes implementar `DatabaseClient` en tests e inyectarlo mediante `$model->setDatabaseClient($fakeDb)` (en pruebas de modelos, configura `LOG_TRANSACTIONS_ENABLED=false` o apunta `LOG_DIR` a un directorio temporal).

---

## 11. Comandos de calidad y pruebas

```bash
composer test          # PHPUnit 12 (falla ante warnings/deprecations)
composer phpstan       # PHPStan 2 (nivel 6, PHP 8.4)
composer psalm         # Psalm (nivel 4, PHP 8.4)
composer phpcs         # Estilo PSR-12 (resumen)
composer phpcs-detail  # Estilo PSR-12 (detallado)
composer phpcs-fixer   # Auto-fix PSR-12
composer audit         # Revisión de vulnerabilidades en dependencias
```
