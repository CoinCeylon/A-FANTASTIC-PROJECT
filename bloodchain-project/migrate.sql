-- Upgrade script for an existing BloodChain database (MariaDB 10.4+ / MySQL 8.0+)
USE bloodchain;

ALTER TABLE units
  ADD COLUMN IF NOT EXISTS midnight_commitment CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS midnight_proof_id VARCHAR(128) NULL,
  ADD COLUMN IF NOT EXISTS midnight_status ENUM('unshielded','shielded','verified','simulated') NOT NULL DEFAULT 'unshielded';

ALTER TABLE handoffs
  ADD COLUMN IF NOT EXISTS cardano_network VARCHAR(24) NULL,
  ADD COLUMN IF NOT EXISTS cardano_slot BIGINT NULL,
  ADD COLUMN IF NOT EXISTS cardano_status ENUM('pending','submitted','confirmed','simulated') NOT NULL DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS anchored_at DATETIME NULL,
  ADD COLUMN IF NOT EXISTS midnight_commitment CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS midnight_nullifier CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS midnight_proof_hash CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS midnight_tx_hash CHAR(64) NULL,
  ADD COLUMN IF NOT EXISTS midnight_status ENUM('pending','proven','verified','simulated') NOT NULL DEFAULT 'pending',
  ADD COLUMN IF NOT EXISTS zk_temp_ok TINYINT(1) NOT NULL DEFAULT 1;
