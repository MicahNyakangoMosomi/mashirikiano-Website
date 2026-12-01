-- Run once on existing installations. New installs can use the self-healing service.
ALTER TABLE system_settings ADD COLUMN AkibaInterestRate DECIMAL(7,4) NOT NULL DEFAULT 0.0000 AFTER DepositAmount;

CREATE TABLE IF NOT EXISTS akiba_interest_accounts (
  MemberID VARCHAR(40) NOT NULL,
  InterestBalance DECIMAL(15,2) NOT NULL DEFAULT 0.00,
  LastCalculatedDate DATE NULL,
  UpdatedAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (MemberID), KEY idx_akiba_interest_last_calc (LastCalculatedDate),
  CONSTRAINT fk_akiba_interest_account_member FOREIGN KEY (MemberID) REFERENCES members(MemberID) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS akiba_interest_transactions (
  InterestTransactionID BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  MemberID VARCHAR(40) NOT NULL,
  CalculationDate DATE NOT NULL,
  OpeningPrincipal DECIMAL(15,2) NOT NULL,
  AnnualRate DECIMAL(7,4) NOT NULL,
  InterestAmount DECIMAL(15,2) NOT NULL,
  ClosingInterestBalance DECIMAL(15,2) NOT NULL,
  ClosingTotalBalance DECIMAL(15,2) NOT NULL,
  CreatedAt TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (InterestTransactionID), UNIQUE KEY uniq_akiba_interest_member_date (MemberID, CalculationDate), KEY idx_akiba_interest_date (CalculationDate),
  CONSTRAINT fk_akiba_interest_transaction_member FOREIGN KEY (MemberID) REFERENCES members(MemberID) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO system_settings (SettingID, DepositAmount, AkibaInterestRate) VALUES (1, 0.00, 0.0000) ON DUPLICATE KEY UPDATE SettingID=SettingID;
