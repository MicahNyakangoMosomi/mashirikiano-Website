-- Baseline schema retained for reference. Use financial_workflow_migration.sql
-- as the single complete SACCO setup, including loans and Akiba interest.
CREATE DATABASE IF NOT EXISTS `mashirikianosacc_mashirikiano`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE `mashirikianosacc_mashirikiano`;

CREATE TABLE IF NOT EXISTS `members` (
  `MemberID` VARCHAR(40) NOT NULL,
  `NationalID` VARCHAR(30) NOT NULL,
  `FirstName` VARCHAR(100) NOT NULL,
  `LastName` VARCHAR(100) NOT NULL,
  `PrimaryNumber` VARCHAR(20) NOT NULL,
  `Email` VARCHAR(150) NULL,
  `Password` VARCHAR(255) NOT NULL,
  `Status` ENUM('Active','Suspended','Pending','Deleted') NOT NULL DEFAULT 'Pending',
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`MemberID`),
  UNIQUE KEY `uniq_members_national_id` (`NationalID`),
  KEY `idx_members_status` (`Status`),
  KEY `idx_members_name` (`FirstName`, `LastName`),
  KEY `idx_members_phone` (`PrimaryNumber`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `deleted_members` (
  `DeletedMemberID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `MemberID` VARCHAR(40) NOT NULL,
  `NationalID` VARCHAR(30) NOT NULL,
  `FirstName` VARCHAR(100) NOT NULL,
  `LastName` VARCHAR(100) NOT NULL,
  `PrimaryNumber` VARCHAR(20) NOT NULL,
  `Email` VARCHAR(150) NULL,
  `Status` VARCHAR(30) NOT NULL,
  `CreatedAt` TIMESTAMP NULL,
  `MemberData` JSON NOT NULL,
  `DeletedBy` INT UNSIGNED NULL,
  `DeletedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`DeletedMemberID`),
  KEY `idx_deleted_member_id` (`MemberID`),
  KEY `idx_deleted_national_id` (`NationalID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `admin_users` (
  `AdminUserID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `FullName` VARCHAR(150) NOT NULL,
  `Email` VARCHAR(150) NOT NULL,
  `Password` VARCHAR(255) NOT NULL,
  `Role` ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  `Status` ENUM('Active','Suspended') NOT NULL DEFAULT 'Active',
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`AdminUserID`),
  UNIQUE KEY `uniq_admin_users_email` (`Email`),
  KEY `idx_admin_users_role` (`Role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
  `SettingID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `DepositAmount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `UpdatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`SettingID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `system_settings` (`SettingID`, `DepositAmount`)
VALUES (1, 0.00)
ON DUPLICATE KEY UPDATE `DepositAmount` = `DepositAmount`;

CREATE TABLE IF NOT EXISTS `member_transactions` (
  `TransactionID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `TranID` VARCHAR(60) NOT NULL,
  `MemberID` VARCHAR(40) NULL,
  `AccountNumber` VARCHAR(60) NOT NULL,
  `FirstName` VARCHAR(100) NOT NULL,
  `LastName` VARCHAR(100) NOT NULL,
  `MSISDN` VARCHAR(20) NOT NULL,
  `Amount` DECIMAL(12,2) NOT NULL,
  `TransactionType` ENUM('deposit','contribution','withdrawal','loan_repayment','penalty_payment') NOT NULL,
  `TransactionCategory` VARCHAR(60) NOT NULL DEFAULT 'general',
  `Reference` VARCHAR(120) NULL,
  `Description` VARCHAR(255) NULL,
  `TranTime` DATETIME NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`TransactionID`),
  UNIQUE KEY `uniq_member_transactions_tran_segment` (`TranID`, `TransactionType`, `TransactionCategory`),
  KEY `idx_member_transactions_tran_id` (`TranID`),
  KEY `idx_member_transactions_member` (`MemberID`),
  KEY `idx_member_transactions_account_number` (`AccountNumber`),
  KEY `idx_member_transactions_type` (`TransactionType`),
  KEY `idx_member_transactions_category` (`TransactionCategory`),
  KEY `idx_member_transactions_time` (`TranTime`),
  CONSTRAINT `fk_member_transactions_member`
    FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `member_penalties` (
  `PenaltyID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `MemberID` VARCHAR(40) NOT NULL,
  `Amount` DECIMAL(12,2) NOT NULL,
  `PaidAmount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `Reason` VARCHAR(255) NULL,
  `RestoredBy` INT UNSIGNED NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`PenaltyID`),
  KEY `idx_member_penalties_member` (`MemberID`),
  KEY `idx_member_penalties_status` (`MemberID`, `PaidAmount`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `deposits` (
  `DepositID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `MemberID` VARCHAR(40) NOT NULL,
  `RequiredAmount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `PaidAmount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `Balance` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `Status` ENUM('pending','cleared') NOT NULL DEFAULT 'pending',
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`DepositID`),
  UNIQUE KEY `uniq_deposits_member` (`MemberID`),
  KEY `idx_deposits_status` (`Status`),
  CONSTRAINT `fk_deposits_member`
    FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`)
    ON UPDATE CASCADE
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `withdrawals` (
  `WithdrawalID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `MemberID` VARCHAR(40) NOT NULL,
  `Amount` DECIMAL(12,2) NOT NULL,
  `WithdrawalDate` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `Description` VARCHAR(255) NULL,
  `AdminUserID` INT UNSIGNED NULL,
  `TranID` VARCHAR(60) NULL,
  `Reference` VARCHAR(120) NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`WithdrawalID`),
  KEY `idx_withdrawals_member` (`MemberID`),
  KEY `idx_withdrawals_date` (`WithdrawalDate`),
  KEY `idx_withdrawals_tran_id` (`TranID`),
  KEY `idx_withdrawals_reference` (`Reference`),
  CONSTRAINT `fk_withdrawals_member`
    FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`)
    ON UPDATE CASCADE
    ON DELETE CASCADE,
  CONSTRAINT `fk_withdrawals_transaction`
    FOREIGN KEY (`TranID`) REFERENCES `member_transactions` (`TranID`)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `SaccoWallets` (
  `WalletRecordID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `TransactionID` BIGINT UNSIGNED NOT NULL,
  `TranID` VARCHAR(60) NOT NULL,
  `MemberID` VARCHAR(40) NULL,
  `NationalID` VARCHAR(30) NOT NULL,
  `Amount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `AkibaAmount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `UshirikaAmount` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`WalletRecordID`),
  UNIQUE KEY `uniq_sacco_wallets_transaction` (`TransactionID`),
  KEY `idx_sacco_wallets_tran_id` (`TranID`),
  KEY `idx_sacco_wallets_member` (`MemberID`),
  KEY `idx_sacco_wallets_national_id` (`NationalID`),
  CONSTRAINT `fk_sacco_wallets_transaction`
    FOREIGN KEY (`TransactionID`) REFERENCES `member_transactions` (`TransactionID`)
    ON UPDATE CASCADE
    ON DELETE CASCADE,
  CONSTRAINT `fk_sacco_wallets_member`
    FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`)
    ON UPDATE CASCADE
    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `credit_transfers` (
  `TransferID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `TransferCode` VARCHAR(60) NOT NULL,
  `MemberID` VARCHAR(40) NOT NULL,
  `NationalID` VARCHAR(30) NOT NULL,
  `TransferFrom` ENUM('akiba', 'ushirika') NOT NULL,
  `TransferTo` ENUM('akiba', 'ushirika') NOT NULL,
  `Amount` DECIMAL(12,2) NOT NULL,
  `PreviousAkiba` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `PreviousUshirika` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `NewAkiba` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `NewUshirika` DECIMAL(12,2) NOT NULL DEFAULT 0.00,
  `AdminUserID` INT UNSIGNED NULL,
  `AdminName` VARCHAR(100) NULL,
  `Notes` VARCHAR(255) NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`TransferID`),
  UNIQUE KEY `uniq_credit_transfers_code` (`TransferCode`),
  KEY `idx_credit_transfers_member` (`MemberID`),
  KEY `idx_credit_transfers_national` (`NationalID`),
  KEY `idx_credit_transfers_admin` (`AdminUserID`),
  KEY `idx_credit_transfers_created` (`CreatedAt`),
  CONSTRAINT `fk_credit_transfers_member`
    FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`)
    ON UPDATE CASCADE
    ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE OR REPLACE VIEW `member_contribution_totals` AS
SELECT
  m.MemberID,
  m.NationalID,
  m.FirstName,
  m.LastName,
  COALESCE(SUM(CASE WHEN mt.TransactionType = 'contribution' THEN mt.Amount ELSE 0 END), 0) AS TotalContributions,
  COUNT(CASE WHEN mt.TransactionType = 'contribution' THEN mt.TransactionID END) AS ContributionCount
FROM members m
LEFT JOIN member_transactions mt ON mt.MemberID = m.MemberID
GROUP BY m.MemberID, m.NationalID, m.FirstName, m.LastName;

CREATE OR REPLACE VIEW `member_deposit_status` AS
SELECT
  m.MemberID,
  m.NationalID,
  m.FirstName,
  m.LastName,
  m.Status AS MemberStatus,
  d.RequiredAmount,
  d.PaidAmount,
  d.Balance,
  d.Status AS DepositStatus
FROM members m
LEFT JOIN deposits d ON d.MemberID = m.MemberID;

CREATE OR REPLACE VIEW `member_wallet_balances` AS
SELECT
  m.MemberID,
  m.NationalID,
  m.FirstName,
  m.LastName,
  COALESCE(w.TotalContributions, 0.00) AS TotalContributions,
  COALESCE(w.TotalAkiba, 0.00) AS TotalAkiba,
  COALESCE(w.TotalUshirika, 0.00) AS TotalUshirikaShares,
  COALESCE(wd.TotalWithdrawals, 0.00) AS TotalWithdrawals,
  GREATEST(0.00, COALESCE(w.TotalAkiba, 0.00) - COALESCE(wd.TotalWithdrawals, 0.00)) AS AkibaWalletBalance
FROM members m
LEFT JOIN (
  SELECT
    MemberID,
    SUM(Amount) AS TotalContributions,
    SUM(AkibaAmount) AS TotalAkiba,
    SUM(UshirikaAmount) AS TotalUshirika
  FROM SaccoWallets
  WHERE MemberID IS NOT NULL
  GROUP BY MemberID
) w ON w.MemberID = m.MemberID
LEFT JOIN (
  SELECT
    MemberID,
    SUM(Amount) AS TotalWithdrawals
  FROM withdrawals
  WHERE MemberID IS NOT NULL
  GROUP BY MemberID
) wd ON wd.MemberID = m.MemberID;

CREATE TABLE IF NOT EXISTS `message_logs` (
  `LogID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `MemberID` VARCHAR(40) NULL,
  `RecipientPhone` VARCHAR(25) NOT NULL,
  `SenderID` VARCHAR(30) NULL,
  `Message` TEXT NOT NULL,
  `MessageType` ENUM('single', 'bulk', 'alert', 'system') NOT NULL DEFAULT 'single',
  `Status` ENUM('Pending', 'Sent', 'Failed', 'Queued') NOT NULL DEFAULT 'Pending',
  `ResponseCode` INT NULL,
  `ResponseData` LONGTEXT NULL,
  `ErrorMessage` TEXT NULL,
  `SentBy` VARCHAR(50) NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`LogID`),
  KEY `idx_message_logs_member` (`MemberID`),
  KEY `idx_message_logs_phone` (`RecipientPhone`),
  KEY `idx_message_logs_status` (`Status`),
  KEY `idx_message_logs_created` (`CreatedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_logs` (
  `LogID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `LogType` VARCHAR(50) NOT NULL DEFAULT 'system',
  `LogLevel` ENUM('INFO', 'WARNING', 'ERROR', 'CRITICAL') NOT NULL DEFAULT 'ERROR',
  `Message` TEXT NOT NULL,
  `ContextData` LONGTEXT NULL,
  `File` VARCHAR(255) NULL,
  `Line` INT UNSIGNED NULL,
  `IPAddress` VARCHAR(45) NULL,
  `UserAgent` VARCHAR(255) NULL,
  `UserID` VARCHAR(50) NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`LogID`),
  KEY `idx_system_logs_type` (`LogType`),
  KEY `idx_system_logs_level` (`LogLevel`),
  KEY `idx_system_logs_created` (`CreatedAt`),
  KEY `idx_system_logs_user` (`UserID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

