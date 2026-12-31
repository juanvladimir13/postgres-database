<?php

/**
 * Ejemplo completo y bien explicado del paquete juanvladimir13/postgres-database.
 *
 * Demuestra:
 *  1. Configuración de conexión (Dotenv como ConnectionConfigProvider) y DSN redactado.
 *  2. Ensamblado explícito de dependencias SOLID para logging estructurado (OWASP A09).
 *  3. Uso de DatabaseClient real (PostgresClient) o un fake en memoria si no hay PostgreSQL.
 *  4. Modelo Active Record (OrderModel) con DataType, extractDataValues(),
 *     GUARDED_COLUMNS, HIDDEN_COLUMNS, ALLOWED_COLUMNS, SOFT_DELETE y EDITABLE.
 *  5. Flujo completo: bind email -> transacción -> insert -> update -> find -> query log -> commit,
 *     escenario de error con rollback y ciclo de borrado lógico/restauración.
 *
 * Ejecución:
 *   php examples/complete_usage_example.php
 */

declare(strict_types=1);

require \dirname(__DIR__) . '/vendor/autoload.php';

use PGDatabase\Contracts\DatabaseClient;
use PGDatabase\Dotenv;
use PGDatabase\Logging\DefaultDataRedactor;
use PGDatabase\Logging\FileLogWriter;
use PGDatabase\Logging\TransactionContextRegistry;
use PGDatabase\Logging\TransactionLoggerService;
use PGDatabase\Models\DataType;
use PGDatabase\Models\Model;
use PGDatabase\PostgresClient;
use PGDatabase\Sql\PostgresIdentifier;
use Psr\Log\AbstractLogger;

// =========================================================================
// 1. Modelo de dominio usando Active Record + DataType
// =========================================================================
final class OrderModel extends Model
{
    protected string $TABLE_NAME = 'orders';
    protected string $ORDER_BY_COLUMNS = 'id DESC';
    protected bool $EDITABLE = true;
    protected bool $SOFT_DELETE = true;
    /** @var list<string> */
    protected array $GUARDED_COLUMNS = ['id', 'soft_delete', 'editable'];
    /** @var list<string> */
    protected array $HIDDEN_COLUMNS = ['api_token_hash'];
    /** @var list<string> */
    protected array $ALLOWED_COLUMNS = ['customer_email', 'total', 'paid', 'order_date', 'items', 'meta'];

    /**
     * @param array<string, mixed> $request
     */
    #[\Override]
    public function setRequest(array $request): void
    {
        $this->id = (int) ($request['id'] ?? 0);
        $this->setValues(self::extractDataValues([
            'customer_email' => ['datatype' => DataType::STRING, 'max_length' => 255],
            'total' => ['datatype' => DataType::FLOAT, 'default' => 0.0],
            'paid' => ['datatype' => DataType::BOOL, 'default' => false],
            'order_date' => ['datatype' => DataType::DATE, 'nullable' => true],
            'items' => ['datatype' => DataType::ARRAY, 'default' => []],
            'meta' => ['datatype' => DataType::JSON, 'default' => '{}'],
        ], $request));
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getData(): array
    {
        return $this->getValues();
    }
}

// =========================================================================
// 2. Implementación en memoria de DatabaseClient (solo para correr offline)
// =========================================================================
final class InMemoryDatabaseClient implements DatabaseClient
{
    /** @var array<string, array<int, array<string, mixed>>> */
    private array $tables = [];
    /** @var array<string, int> */
    private array $sequences = [];
    private string $lastError = '';

    #[\Override]
    public function isConnected(): bool
    {
        return true;
    }

    #[\Override]
    public function quoteIdentifier(string $identifier): string
    {
        return PostgresIdentifier::quote($identifier);
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, mixed>
     */
    #[\Override]
    public function normalizeParams(array $params): array
    {
        return PostgresIdentifier::normalizeParams($params);
    }

    /**
     * @return array<int, array<int|string, mixed>>
     */
    #[\Override]
    public function fetchAll(string $query, int $resultType = PGSQL_ASSOC): array
    {
        $table = $this->extractTableFromSelect($query);
        $rows = \array_values($this->tables[$table] ?? []);

        if (\str_contains($query, '"soft_delete" IS FALSE')) {
            $rows = \array_values(\array_filter(
                $rows,
                static fn (array $row): bool => ($row['soft_delete'] ?? false) === false
            ));
        }

        if (\str_contains($query, 'ORDER BY "id" DESC')) {
            \usort($rows, static fn (array $a, array $b): int => ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0)));
        }

        return $rows;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<int|string, mixed>>
     */
    #[\Override]
    public function fetchAllParams(string $query, array $params = [], int $resultType = PGSQL_ASSOC): array
    {
        $table = $this->extractTableFromSelect($query);
        $rows = $this->fetchAll($query, $resultType);

        if (\preg_match('/WHERE\s+"([^"]+)"\s*=\s*\$1/', $query, $matches) === 1 && isset($params[0])) {
            $col = $matches[1];
            $target = $params[0];
            $rows = \array_values(\array_filter(
                $rows,
                static fn (array $row): bool => ($row[$col] ?? null) === $target
            ));
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $dataAssocArray
     */
    #[\Override]
    public function insert(string $tableName, array $dataAssocArray, string $pk = 'id'): int
    {
        $this->sequences[$tableName] = ($this->sequences[$tableName] ?? 0) + 1;
        $id = $this->sequences[$tableName];

        $record = \array_merge([
            $pk => $id,
            'soft_delete' => false,
            'editable' => true,
            // Simulamos una columna sensible almacenada en BD para demostrar HIDDEN_COLUMNS
            'api_token_hash' => 'sha256:hidden_internal_hash',
        ], $dataAssocArray);

        $this->tables[$tableName][$id] = $record;
        return $id;
    }

    /**
     * @param array<string, mixed> $dataAssocArray
     * @param array<string, mixed> $conditionAssocArray
     */
    #[\Override]
    public function update(string $tableName, array $dataAssocArray, array $conditionAssocArray): bool
    {
        $updated = false;
        foreach ($this->tables[$tableName] ?? [] as $id => $row) {
            if ($this->matches($row, $conditionAssocArray)) {
                $this->tables[$tableName][$id] = \array_merge($row, $dataAssocArray);
                $updated = true;
            }
        }

        return $updated;
    }

    /**
     * @param array<string, mixed> $dataAssocArray
     */
    #[\Override]
    public function delete(string $tableName, array $dataAssocArray): bool
    {
        $deleted = false;
        foreach ($this->tables[$tableName] ?? [] as $id => $row) {
            if ($this->matches($row, $dataAssocArray)) {
                unset($this->tables[$tableName][$id]);
                $deleted = true;
            }
        }

        return $deleted;
    }

    #[\Override]
    public function beginTransaction(): bool
    {
        return true;
    }

    #[\Override]
    public function commit(): bool
    {
        return true;
    }

    #[\Override]
    public function rollback(): bool
    {
        return true;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    #[\Override]
    public function transaction(callable $callback): mixed
    {
        return $callback();
    }

    #[\Override]
    public function close(): void
    {
        $this->tables = [];
    }

    #[\Override]
    public function getError(): string
    {
        return $this->lastError;
    }

    #[\Override]
    public function getPublicError(): string
    {
        return 'Database operation failed';
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $conditions
     */
    private function matches(array $row, array $conditions): bool
    {
        foreach ($conditions as $column => $value) {
            if (($row[$column] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    private function extractTableFromSelect(string $query): string
    {
        if (\preg_match('/FROM\s+"([^"]+)"/', $query, $matches) === 1) {
            return $matches[1];
        }

        return '';
    }
}

// =========================================================================
// 3. Ensamblado explícito de dependencias (Config + Logger PSR-3 + Logging)
// =========================================================================
$psrLogger = new class extends AbstractLogger {
    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<string, mixed> $context
     */
    #[\Override]
    public function log($level, $message, array $context = []): void
    {
        $levelStr = \is_scalar($level) || $level instanceof \Stringable ? (string) $level : 'info';
        echo \sprintf("[PSR-3 %s] %s %s\n", \strtoupper($levelStr), (string) $message, \json_encode($context));
    }
};

// Configuración mediante instancia (ConnectionConfigProvider)
$configProvider = new Dotenv();
echo "=== 1. Configuración segura ===\n";
echo 'DSN redactado: ' . $configProvider->getRedactedConnectionString() . "\n";
echo 'Statement timeout (ms): ' . ($configProvider->getStatementTimeoutMs() ?? 'no configurado') . "\n\n";

// Logging estructurado desacoplado (NDJSON en directorio temporal)
$logDir = \sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pgdb_complete_example_' . \getmypid();
$redactor = new DefaultDataRedactor(['merchant_secret']);
$writer = new FileLogWriter($redactor);
$writer->configure(logDir: $logDir, retentionDays: 7, filePrefix: 'orders');
$registry = new TransactionContextRegistry();
$txLogger = new TransactionLoggerService($writer, $redactor, $registry);

// Cliente de BD: usa PostgreSQL real si está disponible, si no el fake en memoria
$realClient = new PostgresClient($configProvider, logger: $psrLogger, debugErrors: false);
$usingRealDb = $realClient->isConnected();
$db = $usingRealDb ? $realClient : new InMemoryDatabaseClient();

echo "=== 2. Modo de ejecución ===\n";
echo ($usingRealDb ? 'Conectado a PostgreSQL real.' : 'Sin PostgreSQL activo: usando InMemoryDatabaseClient.') . "\n\n";

// =========================================================================
// 4. Flujo completo: Transacción exitosa + Model + redacción automática
// =========================================================================
echo "=== 3. Transacción exitosa (Insert -> Update -> Find) ===\n";

// Pre-vinculación de email antes de iniciar la transacción
$txLogger->bindEmail('ana.gomez@empresa.com');
$txContext = $txLogger->start('orders.create', [
    'channel' => 'web',
    'merchant_secret' => 'whsec_super_secreto_123', // Será redactado en el log
]);
$txId = $txContext->getTransactionId();

$order = new OrderModel();
$order->setDatabaseClient($db);

$savedOrder = $db->transaction(static function () use ($order, $txLogger, $txId): array {
    // 4.1 Inserción (save() actualiza $this->id automáticamente)
    $start = \hrtime(true);
    $order->setRequest([
        'customer_email' => '  ana.gomez@empresa.com  ',
        'total' => '199.95',
        'paid' => 'true',
        'order_date' => '2026-12-31',
        'items' => '[{"sku":"BOOK-1","qty":2}]',
        'meta' => ['coupon' => 'WELCOME10', 'api_token' => 'sk_live_999'],
    ]);
    // Simulamos un intento de mass-assignment sobre columnas protegidas:
    // $GUARDED_COLUMNS las filtrará antes de ejecutar INSERT/UPDATE.
    $order->setValues(\array_merge($order->getValues(), [
        'id' => 999,
        'soft_delete' => true,
        'editable' => false,
    ]));
    $created = $order->save();
    $durationMs = (\hrtime(true) - $start) / 1_000_000;

    $txLogger->recordQuery(
        'INSERT INTO "orders" ("customer_email", "total", "paid") VALUES ($1, $2, $3) RETURNING "id";',
        ['customer_email' => 'ana.gomez@empresa.com', 'total' => 199.95, 'api_token' => 'sk_live_999'],
        durationMs: $durationMs,
        affectedRows: isset($created['id']) ? 1 : 0,
        success: !isset($created['error']),
        transactionId: $txId
    );

    // 4.2 Actualización (segunda llamada a save() hace UPDATE por $this->id > 0)
    $values = $order->getValues();
    $values['total'] = 179.95;
    $order->setValues($values);
    $updated = $order->save();

    $txLogger->recordQuery(
        'UPDATE "orders" SET "total" = $1 WHERE "id" = $2;',
        ['total' => 179.95, 'id' => $updated['id'] ?? 0],
        durationMs: 0.42,
        affectedRows: isset($updated['id']) ? 1 : 0,
        success: !isset($updated['error']),
        transactionId: $txId
    );

    return $updated;
});

$txLogger->commit($txId, ['order_id' => $savedOrder['id'] ?? null]);

echo 'Orden guardada (nota: api_token_hash está oculto por $HIDDEN_COLUMNS):' . "\n";
echo \json_encode($savedOrder, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n\n";

// =========================================================================
// 5. Escenario de borrado lógico (SOFT_DELETE) y restauración
// =========================================================================
if (!$usingRealDb && isset($savedOrder['id'])) {
    echo "=== 4. Soft delete y restauración ===\n";
    $orderId = (int) $savedOrder['id'];

    $order->delete($orderId);
    echo 'Activas tras delete(): ' . \count($order->findAll()) . "\n";
    echo 'Incluyendo borradas (findAllAndDeleted): ' . \count($order->findAllAndDeleted()) . "\n";

    $order->restore($orderId);
    echo 'Activas tras restore(): ' . \count($order->findAll()) . "\n\n";
}

// =========================================================================
// 6. Escenario de error controlado con rollback y traza segura
// =========================================================================
echo "=== 5. Error controlado y rollback ===\n";
$failCtx = $txLogger->start('orders.charge');
try {
    $txLogger->recordQuery(
        'INSERT INTO "payments" ("reference", "password") VALUES ($1, $2);',
        ['reference' => 'PAY-001', 'password' => 'tarjeta-secreta'],
        durationMs: 1.12,
        affectedRows: 0,
        success: false,
        dbErrorCode: '23505',
        transactionId: $failCtx->getTransactionId()
    );

    throw new \RuntimeException(
        'Duplicate payment reference for token Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abc'
    );
} catch (\Throwable $e) {
    $txLogger->fail($e, $failCtx->getTransactionId(), rolledBack: true, dbErrorCode: '23505');
    echo 'Excepción registrada con rollback (mensaje redactado en log).' . "\n\n";
}

// =========================================================================
// 7. Salida NDJSON generada (verificación visual de redacción)
// =========================================================================
$logFile = $writer->getLogFilePath();
echo "=== 6. Log NDJSON generado ===\n";
echo "Archivo: {$logFile}\n";
if (\is_file($logFile)) {
    echo \file_get_contents($logFile) . "\n";
    \unlink($logFile);
}
if (\is_dir($logDir)) {
    \rmdir($logDir);
}
