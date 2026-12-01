<?php
declare(strict_types=1);
require_once __DIR__ . '/../classes/Database.php';
require_once __DIR__ . '/../classes/AkibaInterestService.php';
try {
    $pdo = Database::connection();
    $result = AkibaInterestService::runEndOfDay($pdo);
    echo '[' . date('Y-m-d H:i:s') . "] Akiba EOD completed for {$result['batch_date']}\n";
    echo "  - Daily entries posted: {$result['processed']}\n";
    echo '  - Interest posted: KES ' . number_format($result['interest'], 2) . "\n";
    echo '  - Annual rate: ' . number_format($result['rate'], 4) . "%\n";
} catch (Throwable $e) {
    error_log('Akiba EOD failure: ' . $e->getMessage());
    fwrite(STDERR, 'Akiba EOD failed: ' . $e->getMessage() . "\n");
    exit(1);
}
