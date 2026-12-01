/*
  Mashirikiano SACCO complete database setup
  -------------------------------------------
  This is the canonical, self-contained setup SQL for a fresh installation.
  It creates core membership, finance, wallet, loan, interest, logging and
  reporting objects. It is safe to rerun against this schema (tables/views
  are created idempotently and loan products are seeded only when absent).
  Existing installations should take a database backup before applying it.
*/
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
  `DateOfBirth` DATE NULL,
  `Gender` VARCHAR(30) NULL,
  `Nationality` VARCHAR(80) NULL,
  `MaritalStatus` VARCHAR(30) NULL,
  `PostalAddress` VARCHAR(255) NULL,
  `PhysicalAddress` VARCHAR(255) NULL,
  `Profession` VARCHAR(120) NULL,
  `Industry` VARCHAR(120) NULL,
  `EmployerName` VARCHAR(180) NULL,
  `StaffPayrollNumber` VARCHAR(80) NULL,
  `EmploymentPosition` VARCHAR(120) NULL,
  `GrossMonthlyIncome` DECIMAL(12,2) NULL,
  `BusinessDetails` TEXT NULL,
  `JoiningDate` DATE NULL,
  `NationalIDDocument` VARCHAR(500) NULL,
  `KRADocument` VARCHAR(500) NULL,
  `PassportPhoto` VARCHAR(500) NULL,
  `MembershipForm` VARCHAR(500) NULL,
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
  `AkibaInterestRate` DECIMAL(7,4) NOT NULL DEFAULT 0.0000,
  `UpdatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`SettingID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Upgrade installations created before the Akiba interest setting existed.
SET @akiba_rate_column_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'system_settings' AND COLUMN_NAME = 'AkibaInterestRate'
);
SET @add_akiba_rate_sql := IF(@akiba_rate_column_exists > 0,
  'SELECT "AkibaInterestRate already exists" AS migration_notice',
  'ALTER TABLE `system_settings` ADD COLUMN `AkibaInterestRate` DECIMAL(7,4) NOT NULL DEFAULT 0.0000 AFTER `DepositAmount`'
);
PREPARE add_akiba_rate_stmt FROM @add_akiba_rate_sql;
EXECUTE add_akiba_rate_stmt;
DEALLOCATE PREPARE add_akiba_rate_stmt;

INSERT INTO `system_settings` (`SettingID`, `DepositAmount`, `AkibaInterestRate`)
VALUES (1, 0.00, 0.0000)
ON DUPLICATE KEY UPDATE `SettingID` = `SettingID`;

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

-- Member beneficiary records used by registration and profile management.
CREATE TABLE IF NOT EXISTS `next_of_kin` (
  `NextOfKinID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `MemberID` VARCHAR(40) NOT NULL,
  `FullName` VARCHAR(180) NOT NULL,
  `NationalID` VARCHAR(30) NULL,
  `DateOfBirth` DATE NULL,
  `Relationship` VARCHAR(80) NOT NULL,
  `Phone` VARCHAR(30) NOT NULL,
  `Allocation` DECIMAL(5,2) NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`NextOfKinID`), KEY `idx_next_of_kin_member` (`MemberID`),
  CONSTRAINT `fk_next_of_kin_member` FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Loan catalog, applications, live accrual state and immutable transaction history.
CREATE TABLE IF NOT EXISTS `loan` (
  `loanID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `loanType` VARCHAR(100) NOT NULL,
  `loanDescription` TEXT NULL, `maxAmount` DECIMAL(15,2) NOT NULL,
  `loanQualification_AkibaAmount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `loanQualification_UshirikaAmount` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `loanInterest` DECIMAL(6,4) NOT NULL, `paymentPeriod` VARCHAR(50) NOT NULL,
  `interestType` VARCHAR(20) NOT NULL, `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`loanID`), UNIQUE KEY `uniq_loan_type` (`loanType`), KEY `idx_loan_type` (`loanType`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `loan_application` (
  `loanApplicationID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `loanID` BIGINT UNSIGNED NOT NULL,
  `memberID` VARCHAR(40) NOT NULL, `loanType` VARCHAR(100) NOT NULL, `amount` DECIMAL(15,2) NOT NULL,
  `returndate` DATE NOT NULL, `status` VARCHAR(20) NOT NULL DEFAULT 'PENDING', `rejection` TEXT NULL,
  `repayment_account` VARCHAR(5) NULL, `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`loanApplicationID`), UNIQUE KEY `uniq_loan_app_repayment_account` (`repayment_account`),
  KEY `idx_loan_app_member` (`memberID`), KEY `idx_loan_app_loan` (`loanID`), KEY `idx_loan_app_status` (`status`),
  CONSTRAINT `fk_loan_app_member` FOREIGN KEY (`memberID`) REFERENCES `members` (`MemberID`) ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_loan_app_loan` FOREIGN KEY (`loanID`) REFERENCES `loan` (`loanID`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `active_loan` (
  `activeLoanID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `loanApplicationID` BIGINT UNSIGNED NOT NULL,
  `memberID` VARCHAR(40) NOT NULL, `repayment_account` VARCHAR(5) NOT NULL,
  `interestType` VARCHAR(20) NOT NULL, `annualInterestRate` DECIMAL(6,4) NOT NULL,
  `originalPrincipal` DECIMAL(15,2) NOT NULL, `principalBalance` DECIMAL(15,2) NOT NULL,
  `accruedInterest` DECIMAL(15,2) NOT NULL DEFAULT 0.00, `billedUnpaidInterest` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `penaltyBalance` DECIMAL(15,2) NOT NULL DEFAULT 0.00, `disbursementDate` DATE NOT NULL,
  `returnDate` DATE NOT NULL, `lastInterestCalcDate` DATE NOT NULL, `loanStatus` VARCHAR(20) NOT NULL DEFAULT 'ACTIVE',
  `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, `updatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`activeLoanID`), UNIQUE KEY `uniq_active_loan_application` (`loanApplicationID`),
  UNIQUE KEY `uniq_active_loan_repayment_acct` (`repayment_account`), KEY `idx_active_loan_member` (`memberID`),
  KEY `idx_active_loan_status` (`loanStatus`), KEY `idx_active_loan_return_date` (`returnDate`),
  CONSTRAINT `fk_active_loan_app` FOREIGN KEY (`loanApplicationID`) REFERENCES `loan_application` (`loanApplicationID`) ON UPDATE CASCADE ON DELETE CASCADE,
  CONSTRAINT `fk_active_loan_member` FOREIGN KEY (`memberID`) REFERENCES `members` (`MemberID`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `loan_transaction` (
  `transactionID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `activeLoanID` BIGINT UNSIGNED NOT NULL,
  `repayment_account` VARCHAR(5) NOT NULL, `mpesaReceiptNumber` VARCHAR(50) NULL,
  `transactionType` VARCHAR(30) NOT NULL, `transactionDate` DATE NOT NULL, `totalAmount` DECIMAL(15,2) NOT NULL,
  `allocatedPenalty` DECIMAL(15,2) NOT NULL DEFAULT 0.00, `allocatedBilledInterest` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `allocatedAccruedInterest` DECIMAL(15,2) NOT NULL DEFAULT 0.00, `allocatedPrincipal` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `principalAfter` DECIMAL(15,2) NOT NULL, `accruedInterestAfter` DECIMAL(15,2) NOT NULL,
  `createdAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`transactionID`),
  UNIQUE KEY `uniq_loan_trans_mpesa` (`mpesaReceiptNumber`), KEY `idx_loan_trans_active_loan` (`activeLoanID`),
  KEY `idx_loan_trans_repayment_acct` (`repayment_account`), KEY `idx_loan_trans_type` (`transactionType`), KEY `idx_loan_trans_date` (`transactionDate`),
  CONSTRAINT `fk_loan_trans_active_loan` FOREIGN KEY (`activeLoanID`) REFERENCES `active_loan` (`activeLoanID`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default loan products; do not overwrite administrator edits on reruns.
INSERT INTO `loan` (`loanType`,`loanDescription`,`maxAmount`,`loanQualification_AkibaAmount`,`loanQualification_UshirikaAmount`,`loanInterest`,`paymentPeriod`,`interestType`)
SELECT 'Emergency Loan','Members may access emergency facilities for urgent requirements, repayable within flexible durations.',300000.00,5000.00,1000.00,0.1200,'90 Days','REDUCING_BALANCE' WHERE NOT EXISTS (SELECT 1 FROM `loan` WHERE `loanType`='Emergency Loan');
INSERT INTO `loan` (`loanType`,`loanDescription`,`maxAmount`,`loanQualification_AkibaAmount`,`loanQualification_UshirikaAmount`,`loanInterest`,`paymentPeriod`,`interestType`)
SELECT 'Development Loan','Long-term financing for development projects with flexible clearance schedules.',10000000.00,50000.00,10000.00,0.1400,'CUSTOM','REDUCING_BALANCE' WHERE NOT EXISTS (SELECT 1 FROM `loan` WHERE `loanType`='Development Loan');
INSERT INTO `loan` (`loanType`,`loanDescription`,`maxAmount`,`loanQualification_AkibaAmount`,`loanQualification_UshirikaAmount`,`loanInterest`,`paymentPeriod`,`interestType`)
SELECT 'Elimu Loan','Education and school fee financing at fair interest on reducing balance.',1000000.00,10000.00,3000.00,0.1200,'365 Days','REDUCING_BALANCE' WHERE NOT EXISTS (SELECT 1 FROM `loan` WHERE `loanType`='Elimu Loan');
INSERT INTO `loan` (`loanType`,`loanDescription`,`maxAmount`,`loanQualification_AkibaAmount`,`loanQualification_UshirikaAmount`,`loanInterest`,`paymentPeriod`,`interestType`)
SELECT 'Biashara Loan','Enterprise capital designed to support business expansion and inventory.',500000.00,15000.00,5000.00,0.1300,'CUSTOM','FLAT_RATE' WHERE NOT EXISTS (SELECT 1 FROM `loan` WHERE `loanType`='Biashara Loan');
INSERT INTO `loan` (`loanType`,`loanDescription`,`maxAmount`,`loanQualification_AkibaAmount`,`loanQualification_UshirikaAmount`,`loanInterest`,`paymentPeriod`,`interestType`)
SELECT 'Nunua Simu Loan','Convenient mobile device credit facility with rapid approvals.',20000.00,1000.00,500.00,0.1000,'30 Days','FLAT_RATE' WHERE NOT EXISTS (SELECT 1 FROM `loan` WHERE `loanType`='Nunua Simu Loan');

-- Compounding Akiba interest state plus immutable daily calculation ledger.
CREATE TABLE IF NOT EXISTS `akiba_interest_accounts` (
  `MemberID` VARCHAR(40) NOT NULL, `InterestBalance` DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  `LastCalculatedDate` DATE NULL, `UpdatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`MemberID`), KEY `idx_akiba_interest_last_calc` (`LastCalculatedDate`),
  CONSTRAINT `fk_akiba_interest_account_member` FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `akiba_interest_transactions` (
  `InterestTransactionID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, `MemberID` VARCHAR(40) NOT NULL,
  `CalculationDate` DATE NOT NULL, `OpeningPrincipal` DECIMAL(15,2) NOT NULL,
  `AnnualRate` DECIMAL(7,4) NOT NULL, `InterestAmount` DECIMAL(15,2) NOT NULL,
  `ClosingInterestBalance` DECIMAL(15,2) NOT NULL, `ClosingTotalBalance` DECIMAL(15,2) NOT NULL,
  `CreatedAt` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (`InterestTransactionID`),
  UNIQUE KEY `uniq_akiba_interest_member_date` (`MemberID`,`CalculationDate`), KEY `idx_akiba_interest_date` (`CalculationDate`),
  CONSTRAINT `fk_akiba_interest_transaction_member` FOREIGN KEY (`MemberID`) REFERENCES `members` (`MemberID`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

USE `mashirikianosacc_mashirikiano`;

/*
  Financial workflow migration
  --------------------------------
  This script restructures an existing installation. It preserves old
  members and contribution rows, then introduces:
  - system_settings for configurable deposit requirements
  - deposits for each member's fixed deposit obligation
  - member_transactions as the financial ledger

  Existing rows in contributions are copied into member_transactions as
  TransactionType = 'contribution'. They are not deleted.
*/

ALTER TABLE `members`
  MODIFY `MemberID` VARCHAR(40) NOT NULL,
  MODIFY `Status` ENUM('Active','Suspended','Pending','Deleted') NOT NULL DEFAULT 'Pending';

SET @members_national_idx_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'members'
    AND INDEX_NAME = 'uniq_members_national_id'
);

SET @add_members_national_idx_sql := IF(
  @members_national_idx_exists > 0,
  'SELECT "members.NationalID index already exists" AS migration_notice',
  'ALTER TABLE `members` ADD UNIQUE KEY `uniq_members_national_id` (`NationalID`)'
);

PREPARE add_members_national_idx_stmt FROM @add_members_national_idx_sql;
EXECUTE add_members_national_idx_stmt;
DEALLOCATE PREPARE add_members_national_idx_stmt;

SET @members_status_idx_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'members'
    AND INDEX_NAME = 'idx_members_status'
);

SET @add_members_status_idx_sql := IF(
  @members_status_idx_exists > 0,
  'SELECT "members.Status index already exists" AS migration_notice',
  'ALTER TABLE `members` ADD KEY `idx_members_status` (`Status`)'
);

PREPARE add_members_status_idx_stmt FROM @add_members_status_idx_sql;
EXECUTE add_members_status_idx_stmt;
DEALLOCATE PREPARE add_members_status_idx_stmt;

SET @members_phone_idx_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'members'
    AND INDEX_NAME = 'idx_members_phone'
);

SET @add_members_phone_idx_sql := IF(
  @members_phone_idx_exists > 0,
  'SELECT "members.PrimaryNumber index already exists" AS migration_notice',
  'ALTER TABLE `members` ADD KEY `idx_members_phone` (`PrimaryNumber`)'
);

PREPARE add_members_phone_idx_stmt FROM @add_members_phone_idx_sql;
EXECUTE add_members_phone_idx_stmt;
DEALLOCATE PREPARE add_members_phone_idx_stmt;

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

SET @contributions_table_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.TABLES
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'contributions'
);

SET @copy_contributions_sql := IF(
  @contributions_table_exists > 0,
  'INSERT IGNORE INTO `member_transactions` (`TranID`, `MemberID`, `AccountNumber`, `FirstName`, `LastName`, `MSISDN`, `Amount`, `TransactionType`, `TransactionCategory`, `Reference`, `Description`, `TranTime`, `CreatedAt`) SELECT c.`TranID`, m.`MemberID`, c.`NationalID`, c.`FirstName`, c.`LastName`, c.`MSISDN`, c.`Amount`, "contribution", "monthly_contribution", c.`TranID`, "Migrated from legacy contributions table", c.`TranTime`, c.`CreatedAt` FROM `contributions` c LEFT JOIN `members` m ON m.`MemberID` = c.`MemberID`',
  'SELECT "No contributions table found; skipping contribution copy" AS migration_notice'
);

PREPARE copy_contributions_stmt FROM @copy_contributions_sql;
EXECUTE copy_contributions_stmt;
DEALLOCATE PREPARE copy_contributions_stmt;

SET @transactions_table_exists := (
  SELECT COUNT(*)
  FROM INFORMATION_SCHEMA.TABLES
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'transactions'
);

SET @copy_transactions_sql := IF(
  @transactions_table_exists > 0,
  'INSERT IGNORE INTO `member_transactions` (`TranID`, `MemberID`, `AccountNumber`, `FirstName`, `LastName`, `MSISDN`, `Amount`, `TransactionType`, `TransactionCategory`, `Reference`, `Description`, `TranTime`, `CreatedAt`) SELECT t.`TranID`, m.`MemberID`, t.`NationalID`, t.`FirstName`, t.`LastName`, t.`MSISDN`, t.`Amount`, "contribution", "monthly_contribution", t.`TranID`, "Migrated from legacy transactions table", t.`TranTime`, t.`CreatedAt` FROM `transactions` t LEFT JOIN `members` m ON m.`MemberID` = CAST(t.`MemberID` AS CHAR)',
  'SELECT "No transactions table found; skipping transaction copy" AS migration_notice'
);

PREPARE copy_transactions_stmt FROM @copy_transactions_sql;
EXECUTE copy_transactions_stmt;
DEALLOCATE PREPARE copy_transactions_stmt;

INSERT IGNORE INTO `deposits` (`MemberID`, `RequiredAmount`, `PaidAmount`, `Balance`, `Status`)
SELECT
  m.`MemberID`,
  0.00,
  0.00,
  0.00,
  'cleared'
FROM `members` m;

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
