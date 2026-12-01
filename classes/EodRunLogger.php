<?php

declare(strict_types=1);

/** Append timestamped EOD status lines to a shared, configurable log file. */
final class EodRunLogger
{
    public static function write(string $job, string $status, string $message): void
    {
        date_default_timezone_set('Africa/Nairobi');
        $configuredPath = trim((string)getenv('EOD_LOG_FILE'));
        $path = $configuredPath !== '' ? $configuredPath : __DIR__ . '/../logs/eod_runs.log';
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create EOD log directory: ' . $directory);
        }

        $line = sprintf("[%s Africa/Nairobi] [%s] [%s] %s\n", date('Y-m-d H:i:s'), $job, strtoupper($status), $message);
        if (file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Unable to append to EOD log file: ' . $path);
        }

    }
}
