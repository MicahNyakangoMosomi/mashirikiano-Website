<?php

declare(strict_types=1);

require_once __DIR__ . '/Database.php';

/** Daily, idempotent compound-interest ledger for member Akiba wallets. */
class AkibaInterestService
{
    public static function ensureTables(?PDO $pdo = null): void
    {
        $pdo = $pdo ?: Database::connection();
        $column = $pdo->query("SHOW COLUMNS FROM system_settings LIKE 'AkibaInterestRate'")->fetch();
        if (!$column) {
            $pdo->exec("ALTER TABLE system_settings ADD COLUMN AkibaInterestRate DECIMAL(7,4) NOT NULL DEFAULT 0.0000 AFTER DepositAmount");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS akiba_interest_accounts (
            MemberID VARCHAR(40) NOT NULL,
            InterestBalance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            LastCalculatedDate DATE NULL,
            UpdatedAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (MemberID), KEY idx_akiba_interest_last_calc (LastCalculatedDate),
            CONSTRAINT fk_akiba_interest_account_member FOREIGN KEY (MemberID) REFERENCES members(MemberID) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS akiba_interest_transactions (
            InterestTransactionID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            MemberID VARCHAR(40) NOT NULL,
            CalculationDate DATE NOT NULL,
            OpeningPrincipal DECIMAL(15,2) NOT NULL,
            AnnualRate DECIMAL(7,4) NOT NULL,
            InterestAmount DECIMAL(15,2) NOT NULL,
            ClosingInterestBalance DECIMAL(15,2) NOT NULL,
            ClosingTotalBalance DECIMAL(15,2) NOT NULL,
            CreatedAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (InterestTransactionID), UNIQUE KEY uniq_akiba_interest_member_date (MemberID, CalculationDate),
            KEY idx_akiba_interest_date (CalculationDate),
            CONSTRAINT fk_akiba_interest_transaction_member FOREIGN KEY (MemberID) REFERENCES members(MemberID) ON UPDATE CASCADE ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("INSERT INTO system_settings (SettingID, DepositAmount, AkibaInterestRate) VALUES (1, 0.00, 0.0000) ON DUPLICATE KEY UPDATE SettingID = SettingID");
    }

    public static function currentRate(PDO $pdo): float
    {
        self::ensureTables($pdo);
        return (float)$pdo->query('SELECT AkibaInterestRate FROM system_settings WHERE SettingID = 1')->fetchColumn();
    }

    /** Posts each missing calendar day once. Safe to rerun after partial failures. */
    public static function runEndOfDay(PDO $pdo, ?string $throughDate = null): array
    {
        self::ensureTables($pdo);
        $today = $throughDate ?: date('Y-m-d');
        $rate = self::currentRate($pdo);
        $members = $pdo->query("SELECT MemberID FROM members WHERE Status <> 'Deleted' ORDER BY MemberID")->fetchAll(PDO::FETCH_COLUMN);
        $processed = 0;
        $interestTotal = 0.0;
        foreach ($members as $memberId) {
            $pdo->beginTransaction();
            try {
                $seed = $pdo->prepare('INSERT IGNORE INTO akiba_interest_accounts (MemberID) VALUES (:mid)');
                $seed->execute([':mid' => $memberId]);
                $lock = $pdo->prepare('SELECT InterestBalance, LastCalculatedDate FROM akiba_interest_accounts WHERE MemberID = :mid FOR UPDATE');
                $lock->execute([':mid' => $memberId]);
                $account = $lock->fetch();
                $last = $account['LastCalculatedDate'] ?: null;
                $start = $last ? new DateTimeImmutable($last . ' +1 day') : new DateTimeImmutable($today);
                $end = new DateTimeImmutable($today);
                $earned = (float)$account['InterestBalance'];
                $runningTotal = 0.0;
                $baseStmt = $pdo->prepare("SELECT GREATEST(0, COALESCE((SELECT SUM(AkibaAmount) FROM SaccoWallets WHERE MemberID = :mid), 0) - COALESCE((SELECT SUM(Amount) FROM withdrawals WHERE MemberID = :mid2), 0))");
                $baseStmt->execute([':mid' => $memberId, ':mid2' => $memberId]);
                $contributions = (float)$baseStmt->fetchColumn();
                $insert = $pdo->prepare('INSERT IGNORE INTO akiba_interest_transactions (MemberID, CalculationDate, OpeningPrincipal, AnnualRate, InterestAmount, ClosingInterestBalance, ClosingTotalBalance) VALUES (:mid, :day, :principal, :rate, :interest, :interest_balance, :total)');
                $update = $pdo->prepare('UPDATE akiba_interest_accounts SET InterestBalance = :balance, LastCalculatedDate = :day WHERE MemberID = :mid');
                for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
                    $date = $day->format('Y-m-d');
                    $principal = round($contributions + $earned, 2);
                    $interest = round($principal * ($rate / 100) / 365, 2);
                    $earned = round($earned + $interest, 2);
                    $insert->execute([':mid'=>$memberId, ':day'=>$date, ':principal'=>$principal, ':rate'=>$rate, ':interest'=>$interest, ':interest_balance'=>$earned, ':total'=>round($contributions+$earned,2)]);
                    if ($insert->rowCount() === 1) { $runningTotal += $interest; $processed++; }
                    $update->execute([':balance'=>$earned, ':day'=>$date, ':mid'=>$memberId]);
                }
                $pdo->commit();
                $interestTotal += $runningTotal;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
        return ['batch_date'=>$today, 'processed'=>$processed, 'interest'=>$interestTotal, 'rate'=>$rate];
    }

    public static function memberSummary(PDO $pdo, string $memberId): array
    {
        self::ensureTables($pdo);
        $stmt = $pdo->prepare("SELECT GREATEST(0, COALESCE((SELECT SUM(AkibaAmount) FROM SaccoWallets WHERE MemberID = :mid),0) - COALESCE((SELECT SUM(Amount) FROM withdrawals WHERE MemberID = :mid2),0)) AS contribution, COALESCE((SELECT InterestBalance FROM akiba_interest_accounts WHERE MemberID = :mid3),0) AS interest, (SELECT LastCalculatedDate FROM akiba_interest_accounts WHERE MemberID = :mid4) AS last_day");
        $stmt->execute([':mid'=>$memberId, ':mid2'=>$memberId, ':mid3'=>$memberId, ':mid4'=>$memberId]);
        $row = $stmt->fetch() ?: [];
        $row['total'] = (float)($row['contribution'] ?? 0) + (float)($row['interest'] ?? 0);
        return $row;
    }
}
