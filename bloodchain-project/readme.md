# BloodChain — Dual-Chain Blood Custody & Cold-Chain Compliance Platform

[![License](https://img.shields.io/badge/License-Apache_2.0-blue.svg)](LICENSE)
[![Midnight Network](https://img.shields.io/badge/Midnight-ZK_Privacy_Layer-4338ca.svg)](#midnight-network-privacy-layer)
[![Cardano L1](https://img.shields.io/badge/Cardano-Label_7210_Anchoring-dc2626.svg)](#cardano-l1-public-anchoring)
[![PHP](https://img.shields.io/badge/PHP-8.2+-777BB4.svg)](#quick-start-local-setup)

**BloodChain** is a tamper-evident blood-unit custody and cold-chain compliance tracker built on **Midnight Network** and **Cardano L1**. It enables blood donation centers, cold-chain couriers, blood banks, testing laboratories, hospitals, and regulators to verify an unbroken custody trail and safe red-cell storage window (**1.0 °C – 6.0 °C** within a **42-day** shelf life) without ever exposing protected patient or donor medical data (PHI/PII) on a public blockchain.

---

## Table of Contents
1. [The Problem & Dual-Chain Solution](#the-problem--dual-chain-solution)
2. [Intended Users & Value Proposition](#intended-users--value-proposition)
3. [Path to Real-World Adoption](#path-to-real-world-adoption)
4. [System Architecture](#system-architecture)
5. [How Midnight & Cardano Work Together](#how-midnight--cardano-work-together)
6. [Quick Start & Local Setup (XAMPP)](#quick-start--local-setup-xampp)
7. [API Reference](#api-reference)
8. [Project Structure](#project-structure)
9. [Security & Integrity Controls](#security--integrity-controls)
10. [License](#license)

---

## The Problem & Dual-Chain Solution

Modern blood supply chains face two conflicting mandates:
1. **Public Auditability & Cold-Chain Safety:** Hospitals and regulators must be able to verify that every blood unit maintained a continuous **1.0 °C – 6.0 °C** cold chain and unbroken chain of custody before transfusion. Paper logs and mutable databases can be altered retroactively to hide temperature excursions.
2. **Strict Medical Privacy (HIPAA / GDPR):** Donor identifiers, screening references, and clinical handoff remarks are sensitive medical data and **must never be published to a public ledger**.

BloodChain resolves this tension with a **Dual-Chain Architecture**:
- **Midnight Network (Zero-Knowledge Privacy Layer):** Converts donor/screening references into salted cryptographic commitments at registration (discarding plaintext immediately), enforces replay-resistant nullifiers, and generates zero-knowledge cold-chain compliance proofs (`zk_temp_ok`) attesting that `1.0 °C <= temp_c <= 6.0 °C` without revealing private clinical notes.
- **Cardano L1 (Public Anchoring Layer):** Anchors the SHA-256 custody hash chain, Midnight commitments, nullifiers, and ZK proof digests onto Cardano under **metadata label `7210`**—providing independent public verifiability via Blockfrost, Koios, and Cardanoscan with zero PHI/PII on-chain.

---

## Intended Users & Value Proposition

| Intended User | Current Pain Point | BloodChain Value Proposition |
| :--- | :--- | :--- |
| **Blood Donation Centers** | Risk of donor PII/screening IDs leaking across shared logistics records. | Donor references are transformed into salted Midnight commitments at registration and **never stored in plaintext or sent to Cardano**. |
| **Cold-Chain Couriers** | Manual temperature logs are error-prone and vulnerable to post-hoc disputes. | Real-time range validation (`1.0–6.0 °C`), SHA-256 hash-chained handoffs (`prev_hash` → `record_hash`), and ZK thermal proofs protect compliant couriers. |
| **Blood Banks & Testing Labs** | Siloed records make it hard to confirm prior transit integrity and 42-day shelf life before clearance. | Unified custody timeline with automatic tamper detection and automated **`quarantined`** locking on temperature or expiry breaches. |
| **Hospitals & Transfusion Teams** | Limited visibility into end-to-end handling prior to patient transfusion. | Single-screen verification showing verified custody chain, Midnight ZK compliance, and Cardano L1 transaction proofs before locking a unit as `transfused`. |
| **Health Regulators & Auditors** | Audits require trusting a single centralized database administrator. | Public Cardano metadata (`label 7210`) + Blockfrost/Koios verification enables independent cryptographic audits without accessing private patient databases. |

---

## Path to Real-World Adoption

BloodChain is intentionally architected to overcome the biggest barriers to healthcare blockchain adoption—legacy infrastructure, intermittent clinic connectivity, and regulatory compliance:

1. **Phase 1 — Zero-Friction Clinic Deployment & Offline Resilience (Available Today)**
   - Built on standard **PHP 8.2 + MySQL/MariaDB** with vanilla JavaScript and zero heavy frontend build pipelines, allowing regional blood banks and clinics to deploy on existing infrastructure immediately.
   - **Store-and-Forward Batch Anchoring:** Clinics cannot pause emergency transfusions during internet outages. BloodChain records local SHA-256 hash-chained custody events offline and allows staff to batch-prove and batch-anchor pending handoffs (`cardano_anchor_all`) to Cardano once connectivity resumes.
2. **Phase 2 — Hardware IoT Cold-Box Integration**
   - Connect BLE / LoRaWAN temperature data loggers inside transport coolers directly to `api_chain.php` and the Midnight Proof Server (`contracts/bloodchain.compact`), eliminating manual temperature entry and binding sensor readings directly to Midnight ZK circuits.
3. **Phase 3 — Hospital EHR (HL7 / FHIR) & National Blood Service Interoperability**
   - Expose BloodChain's verification endpoints to hospital Laboratory Information Systems (LIS) and HL7/FHIR workflows so transfusion safety checks query Cardano Label `7210` proofs and Midnight compliance flags automatically prior to cross-matching.

---

## System Architecture

```mermaid
flowchart LR
    U["Clinic / Courier / Hospital Browser<br/>(app.js + chain.js)"]
    CW["Cardano CIP-30 Wallet<br/>(Lace, Eternl, Nami, Vespr)"]
    MW["Midnight Lace Wallet<br/>(window.midnight.mnLace)"]

    PHP["BloodChain PHP Backend<br/>(index.php, unit.php, api_chain.php,<br/>lib.php, chain.php, config.php)"]
    DB[("MySQL / MariaDB<br/>orgs, units, handoffs")]

    MN["Midnight Proof Server / Compact<br/>(contracts/bloodchain.compact)<br/>or Deterministic ZK Fallback"]
    C1["Cardano L1 Network<br/>(Preprod / Preview / Mainnet)<br/>Blockfrost & Koios APIs"]

    U <--> CW
    U <--> MW
    U -->|"HTTP / JSON"| PHP
    PHP <-->|"PDO Prepared Queries"| DB
    PHP -->|"ZK Commitments & Proofs"| MN
    PHP -->|"Anchor & Verify Tx (Label 7210)"| C1
```

---

## How Midnight & Cardano Work Together

### Midnight Network Privacy Layer
- **Compact Smart Contract (`contracts/bloodchain.compact`):**
  - Tracks public ledger sets (`unitCommitments`, `usedNullifiers`) and compliance state (`lastTempCompliant`).
  - Consumes private witnesses (`donorSecret`, `handoffTempDeciC`, `handoffSalt`) to verify replay protection and cold-chain bounds (`10` to `60` deci-Celsius = `1.0 °C` to `6.0 °C`) in zero knowledge.
- **Proof Server & Wallet Integration (`chain.php`, `chain.js`):**
  - Connects to **Midnight Lace** (`window.midnight.mnLace`) in the browser and **Midnight Proof Server** (`http://127.0.0.1:6300` via `/health` and `/prove-tx`).
  - Supports `auto`, `live`, and `demo` modes; when offline in `auto` mode, falls back cleanly to deterministic local cryptographic simulation explicitly labeled `simulated`.

### Cardano L1 Public Anchoring
- **Metadata Label `7210` (`cardano_metadata_payload()`):**
  ```json
  {
    "7210": {
      "app": "BloodChain",
      "v": 2,
      "unit": "BU-XXXXXXXX",
      "blood_type": "O+",
      "event": "transport",
      "from_org": "City Donation Centre",
      "to_org": "SwiftCold Courier",
      "created_at": "2026-12-14 08:30:00",
      "prev_hash": "0000...0000",
      "record_hash": "9a4f...e102",
      "midnight_commitment": "4c81...b79a",
      "midnight_nullifier": "7e12...c409",
      "midnight_proof_hash": "1b90...88af",
      "zk_temp_ok": true
    }
  }
  ```
  *Note: `donor_ref` and clinical `note` fields are excluded from Label `7210` by construction.*
- **Wallet & Verification Support:**
  - Discovers CIP-30 wallets (`Lace`, `Eternl`, `Vespr`, `Nami`, `Flint`, `Typhon`, `Yoroi`, `Gerowallet`), signs canonical payloads via CIP-8 (`signData`), supports single or batch anchoring, and verifies live transaction hashes (`preprod`, `preview`, `mainnet`) against **Blockfrost** or **Koios** with direct **Cardanoscan** links.

---

## Quick Start & Local Setup (XAMPP)

### Prerequisites
- **XAMPP** (PHP 8.2+ and MySQL / MariaDB)
- *(Optional)* **Midnight Proof Server** running on `http://127.0.0.1:6300`
- *(Optional)* **Midnight Lace** and/or a **Cardano CIP-30** browser wallet extension

### Installation Steps
1. **Clone the repository** into your web root:
   ```bash
   git clone https://github.com/<your-username>/bloodchain.git /xampp/htdocs/bloodchain
   ```
2. **Start Apache & MySQL** in the XAMPP Control Panel.
3. **Initialize the database:**
   - Open `http://localhost/phpmyadmin` (or use the MySQL CLI) and import `schema.sql` to create the `bloodchain` database and seed sample organizations (`collection`, `courier`, `bank`, `lab`, `hospital`).
   - *(Upgrading an older BloodChain database? Import `migrate.sql` instead, or let `ensure_chain_schema()` auto-migrate columns on first load.)*
4. **Configure Live Networks *(Optional)*:**
   Create `config.local.php` in the project root (ignored by git) to enable live Cardano/Midnight endpoints without modifying `config.php`:
   ```php
   <?php
   define('CARDANO_NETWORK', 'preprod'); // 'preprod', 'preview', 'mainnet', or 'demo'
   define('BLOCKFROST_API_KEY', 'your_blockfrost_project_id');
   define('MIDNIGHT_MODE', 'auto'); // 'auto', 'live', or 'demo'
   define('MIDNIGHT_PROOF_SERVER_URL', 'http://127.0.0.1:6300');
   ```
5. **Launch the app:**
   Open `http://localhost/bloodchain/` in your browser.

---

## API Reference

All asynchronous chain actions are served via `api_chain.php`:

| Action | Method | Parameters | Description |
| :--- | :--- | :--- | :--- |
| `status` | `GET` | `?action=status` | Returns active Cardano network, Midnight proof-server health/mode, and aggregate anchored/proven counts. |
| `midnight_prove` | `POST` | `handoff_id`, optional `midnight_tx_hash`, `midnight_proof_hash` | Generates or updates Midnight commitment, nullifier, and ZK cold-chain proof for a custody handoff. |
| `cardano_anchor` | `POST` | `handoff_id`, optional `tx_hash`, `network` | Ensures Midnight proof exists, records a Cardano L1 `tx_hash` (or demo anchor), and verifies live transactions. |
| `cardano_anchor_all` | `POST` | `unit_code`, optional `network` | Batch-anchors all unanchored handoffs for a given blood unit. |
| `cardano_verify` | `POST` | `handoff_id` | Queries Blockfrost or Koios to confirm an existing `tx_hash` and records `cardano_slot`. |

---

## Project Structure

```text
bloodchain/
├── index.php                     # Dashboard, dual-chain metrics, unit registry & Midnight-shielded registration
├── unit.php                      # Unit custody timeline, tamper-check banner, Midnight & Cardano action panels
├── lib.php                       # PDO DB helper, XSS escaping, SHA-256 hash chain (record_hash, verify_chain)
├── chain.php                     # Midnight commitments/ZK proofs, Cardano Label 7210, Blockfrost/Koios verifier
├── config.php                    # Network & endpoint constants (supports config.local.php & env overrides)
├── api_chain.php                 # JSON REST API for wallet/UI Midnight proving and Cardano anchoring
├── chain.js                      # Cardano CIP-30 & Midnight Lace wallet connectors + async UI actions
├── app.js                        # Real-time cold-chain temperature validator (1.0–6.0 °C)
├── style.css                     # Responsive clinical UI styling & dual-chain status badges
├── schema.sql                    # Fresh MySQL/MariaDB schema and sample organizations
├── migrate.sql                   # Non-destructive schema migration script
├── contracts/
│   └── bloodchain.compact        # Midnight Compact smart contract blueprint
├── LICENSE                       # Apache License 2.0
└── README.md                     # Project documentation
```

---

## Security & Integrity Controls

- **Zero-PHI Public Payloads:** Donor references are salted and hashed into Midnight commitments at ingestion and discarded; private handoff notes are omitted from Cardano Label `7210` payloads.
- **Tamper-Evident Local Hash Chain:** Every handoff computes `SHA-256(unit_code | event | from_org | to_org | temp_c | created_at | prev_hash)` and verifies the full chain on every page load.
- **Automated Safety Locks:** Units outside `1.0–6.0 °C` or past their `42-day` UTC expiration are automatically marked `quarantined` and locked against further events.
- **Web Security:** Prepared PDO statements (`ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`) prevent SQL injection; strict `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` escaping prevents XSS; strict regex validation enforces 64-hex transaction hashes.
- **Transparent Mode Labeling:** Offline/demo proofs and anchors are explicitly tagged `simulated` / `demo` in both the database and UI.

---

## License

This project is licensed under the **Apache License 2.0** — see the [LICENSE](LICENSE) file for details.