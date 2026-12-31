<?php

/**
 * Ejemplo completo de uso del sistema de logging estructurado de transacciones (NDJSON).
 *
 * Uso:
 *   php examples/transaction_logging_example.php
 *   LOG_DIR=/tmp/my_tx_logs php examples/transaction_logging_example.php
 */

declare(strict_types=1);

require \dirname(__DIR__) . '/vendor/autoload.php';

use PGDatabase\Logging\TransactionContext;
use PGDatabase\Logging\TransactionLogger;
use PGDatabase\Postgres;

// Usa LOG_DIR si está definida o ./logs por defecto (rotación diaria, permisos 0640).
TransactionLogger::configure(retentionDays: 30);

// -------------------------------------------------------------------------
// Escenario 1: Transacción exitosa (BEGIN -> INSERT -> UPDATE -> COMMIT)
// -------------------------------------------------------------------------
$txId = log_tx_start('orders.create', ['source' => 'checkout']);
log_bind_email('ana.gomez@empresa.com');

$useRealDb = Postgres::isConnected();
if ($useRealDb) {
    Postgres::beginTransaction();
}

// Consulta 1: INSERT parametrizado (api_token se redacta automáticamente)
$sqlInsert = 'INSERT INTO "orders" ("customer_email", "total", "api_token") VALUES ($1, $2, $3) RETURNING "id";';
$start1 = \hrtime(true);
$params1 = ['customer_email' => 'ana.gomez@empresa.com', 'total' => 150.50, 'api_token' => 'sk_live_secret_token_123'];
if ($useRealDb) {
    Postgres::insert('orders', $params1);
}
$duration1 = (\hrtime(true) - $start1) / 1_000_000;
log_tx_query($sqlInsert, $params1, $duration1, affectedRows: 1, success: true, transactionId: $txId);

// Consulta 2: UPDATE parametrizado
$sqlUpdate = 'UPDATE "inventory" SET "stock" = $1 WHERE "product_id" = $2;';
$start2 = \hrtime(true);
$params2 = ['stock' => 9, 'product_id' => 42];
if ($useRealDb) {
    Postgres::update('inventory', ['stock' => 9], ['product_id' => 42]);
}
$duration2 = (\hrtime(true) - $start2) / 1_000_000;
log_tx_query($sqlUpdate, $params2, $duration2, affectedRows: 1, success: true, transactionId: $txId);

if ($useRealDb) {
    Postgres::commit();
}
log_tx_commit($txId);

// -------------------------------------------------------------------------
// Escenario 2: Email pre-vinculado, email inválido (WARNING) y ROLLBACK
// -------------------------------------------------------------------------
TransactionContext::reset();
log_bind_email('carlos.ruiz@empresa.com'); // Vinculado antes de abrir la transacción

$txFailId = log_tx_start('orders.charge');
log_bind_email('correo-invalido'); // Genera WARNING sin interrumpir el flujo

if ($useRealDb) {
    Postgres::beginTransaction();
}

try {
    // Consulta 1 exitosa
    log_tx_query(
        'INSERT INTO "payments" ("reference", "amount", "password") VALUES ($1, $2, $3);',
        ['reference' => 'PAY-2026-001', 'amount' => 89.99, 'password' => 'my-card-secret'],
        durationMs: 2.150,
        affectedRows: 1,
        success: true,
        transactionId: $txFailId
    );

    // Consulta 2 fallida con código de error PostgreSQL (SQLSTATE 23505)
    log_tx_query(
        'INSERT INTO "payments" ("reference", "amount") VALUES ($1, $2);',
        ['reference' => 'PAY-2026-001', 'amount' => 89.99],
        durationMs: 1.420,
        affectedRows: 0,
        success: false,
        dbErrorCode: '23505',
        transactionId: $txFailId
    );

    throw new \RuntimeException('Duplicate payment reference');
} catch (\Throwable $e) {
    if ($useRealDb) {
        Postgres::rollback();
    }
    log_tx_fail($e, $txFailId, rolledBack: true, dbErrorCode: '23505');
}

// Nunca exponer detalles técnicos ni secretos al usuario final.
echo 'Transacciones registradas en: ' . TransactionLogger::getLogFilePath() . PHP_EOL;
