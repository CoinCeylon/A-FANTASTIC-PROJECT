CREATE DATABASE IF NOT EXISTS bloodchain CHARACTER SET utf8mb4;
USE bloodchain;

CREATE TABLE orgs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL,
  type ENUM('collection','courier','bank','lab','hospital') NOT NULL
);

CREATE TABLE units (
  id INT AUTO_INCREMENT PRIMARY KEY,
  unit_code VARCHAR(20) NOT NULL UNIQUE,
  blood_type ENUM('A+','A-','B+','B-','AB+','AB-','O+','O-') NOT NULL,
  collected_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  status ENUM('collected','in_transit','stored','cleared','transfused','quarantined') NOT NULL DEFAULT 'collected',
  midnight_commitment CHAR(64) NULL,
  midnight_proof_id VARCHAR(128) NULL,
  midnight_status ENUM('unshielded','shielded','verified','simulated') NOT NULL DEFAULT 'unshielded'
);

-- Every custody event. prev_hash links each row to the one before it.
-- Midnight stores shielded ZK compliance proofs; Cardano stores public L1 anchors.
CREATE TABLE handoffs (
  id INT AUTO_INCREMENT PRIMARY KEY,
  unit_id INT NOT NULL,
  event VARCHAR(20) NOT NULL,
  from_org VARCHAR(80) NOT NULL,
  to_org VARCHAR(80) NOT NULL,
  temp_c DECIMAL(4,1) NOT NULL,
  note VARCHAR(200) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  prev_hash CHAR(64) NOT NULL,
  record_hash CHAR(64) NOT NULL,
  tx_hash CHAR(64) NULL,
  cardano_network VARCHAR(24) NULL,
  cardano_slot BIGINT NULL,
  cardano_status ENUM('pending','submitted','confirmed','simulated') NOT NULL DEFAULT 'pending',
  anchored_at DATETIME NULL,
  midnight_commitment CHAR(64) NULL,
  midnight_nullifier CHAR(64) NULL,
  midnight_proof_hash CHAR(64) NULL,
  midnight_tx_hash CHAR(64) NULL,
  midnight_status ENUM('pending','proven','verified','simulated') NOT NULL DEFAULT 'pending',
  zk_temp_ok TINYINT(1) NOT NULL DEFAULT 1,
  FOREIGN KEY (unit_id) REFERENCES units(id)
);

INSERT INTO orgs (name, type) VALUES
 ('City Donation Centre', 'collection'),
 ('Mobile Drive Unit 3', 'collection'),
 ('SwiftCold Courier', 'courier'),
 ('Central Blood Bank', 'bank'),
 ('National Testing Lab', 'lab'),
 ('General Hospital', 'hospital');
