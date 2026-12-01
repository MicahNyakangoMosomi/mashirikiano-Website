<?php
declare(strict_types=1);
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/AkibaInterestService.php';
require_once __DIR__ . '/../classes/EodRunLogger.php';
$runId = bin2hex(random_bytes(6));
EodRunLogger::write('akiba-interest-eod', 'START', "Run {$runId} started.");
try {
    $pdo = Database::connection();
    $result = AkibaInterestService::runEndOfDay($pdo);
    EodRunLogger::write('akiba-interest-eod', 'SUCCESS', sprintf(
        'Run %s completed; batch date=%s; daily entries posted=%d; interest posted=KES %s; annual rate=%s%%.',
        $runId,
        $result['batch_date'],
        $result['processed'],
        number_format((float)$result['interest'], 2),
        number_format((float)$result['rate'], 4)
    ));
} catch (Throwable $e) {
    error_log('Akiba EOD failure: ' . $e->getMessage());
    try {
        EodRunLogger::write('akiba-interest-eod', 'ERROR', "Run {$runId} failed: " . $e->getMessage());
    } catch (Throwable $logError) {
        fwrite(STDERR, 'EOD log write failed: ' . $logError->getMessage() . PHP_EOL);
        fwrite(STDERR, 'Akiba EOD failed: ' . $e->getMessage() . PHP_EOL);
    }
    exit(1);
}
