<?php

declare(strict_types=1);

/**
 * Mashirikiano SACCO: End-Of-Day (EOD) Loan Accrual & Arrears Batch Script
 *
 * Usage via CLI / Cron:
 * php bin/eod_loans.php
 */

require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/LoanService.php';
require_once __DIR__ . '/../classes/EodRunLogger.php';

$runId = bin2hex(random_bytes(6));
EodRunLogger::write('loans-eod', 'START', "Run {$runId} started.");

try {
    $pdo = Database::connection();
    LoanService::ensureTables($pdo);

    $summary = LoanService::runEndOfDayBatch($pdo);

    EodRunLogger::write('loans-eod', 'SUCCESS', sprintf(
        'Run %s completed; batch date=%s; active loans processed=%d; newly in arrears=%d; interest shifted=KES %s.',
        $runId,
        $summary['batch_date'],
        $summary['processed'],
        $summary['flagged_in_arrears'],
        number_format((float)$summary['shifted_interest'], 2)
    ));
} catch (Throwable $e) {
    try {
        EodRunLogger::write('loans-eod', 'ERROR', "Run {$runId} failed: " . $e->getMessage());
    } catch (Throwable $logError) {
        fwrite(STDERR, 'EOD log write failed: ' . $logError->getMessage() . PHP_EOL);
        fwrite(STDERR, 'Loan EOD run failed: ' . $e->getMessage() . PHP_EOL);
    }
    exit(1);
}

