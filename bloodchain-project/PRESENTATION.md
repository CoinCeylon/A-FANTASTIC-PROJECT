# BloodChain — Dual-Chain Blood Custody & Cold-Chain Compliance Platform

> **Judge & Customer Presentation Guide**
> **Stack:** PHP 8.2 · MySQL / MariaDB (XAMPP) · Vanilla JS & CSS · **Midnight Network** (ZK Privacy) · **Cardano** (L1 Public Anchoring)

---

## 1. Executive Summary

**BloodChain** is a tamper-evident blood-unit custody and cold-chain compliance tracker designed for blood donation centers, couriers, blood banks, testing laboratories, and hospitals.

Modern blood supply chains face two conflicting requirements:
1. **Public Auditability & Trust:** Regulators, hospitals, and auditors must be able to verify that a blood unit followed an unbroken chain of custody and remained within the safe red-cell storage window (**1.0 °C – 6.0 °C**) before transfusion.
2. **Patient & Donor Privacy:** Donor identifiers, screening references, and clinical handoff notes are sensitive medical data (subject to HIPAA / GDPR) and **must never be exposed on a public blockchain**.

BloodChain solves both problems using a **Dual-Chain Architecture**:
- **Midnight Network (Privacy & Zero-Knowledge Layer):** Shields donor references and private handoff notes off public ledgers using salted cryptographic commitments, replay-resistant nullifiers, and zero-knowledge cold-chain compliance proofs.
- **Cardano L1 (Public Anchoring Layer):** Anchors immutable custody event hashes, Midnight commitments, and ZK proof digests to Cardano under metadata label `7210`—providing public, verifiable proof of custody without leaking any personal health information (PHI/PII).

---

## 2. Why This Matters (Value Proposition)

| Stakeholder | Problem Today | How BloodChain Solves It |
| :--- | :--- | :--- |
| **Donors & Patients** | Risk of sensitive medical/donor identifiers leaking in shared logs or public blockchains. | Donor/screening references are hashed into a Midnight commitment at registration and **never stored in plaintext or sent to Cardano**. |
| **Blood Banks & Couriers** | Paper logs or mutable spreadsheets can be edited retroactively to hide temperature excursions. | Every handoff is SHA-256 hash-chained (`prev_hash` → `record_hash`), verified on load, and automatically **quarantines** units outside **1.0–6.0 °C** or past **42-day expiry**. |
| **Hospitals & Labs** | Difficult to verify prior handling before transfusion or lab clearance. | Single-screen custody timeline shows tamper-check status, ZK cold-chain compliance, and Cardano transaction proofs. |
| **Regulators & Auditors** | Audits require trusting a single database administrator. | Public Cardano metadata (`label 7210`) + Blockfrost/Koios verification lets independent parties verify record integrity. |

---

## 3. System Architecture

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

### Key Architectural Principles
- **Zero Build Step / Lightweight Footprint:** Runs natively on standard XAMPP (PHP + MariaDB/MySQL) with vanilla JavaScript and CSS—easy to deploy in clinics or demo offline.
- **Honest Dual-Mode Operation (`live` vs `simulated`):** Works immediately out of the box in local/demo cryptographic mode when offline, while seamlessly upgrading to live **Cardano** (`preprod`, `preview`, `mainnet`) and **Midnight Proof Server** / browser wallets when connected. Simulated records are explicitly labeled `simulated` and never misrepresented as live chain confirmations.
- **Strict Separation of Private vs. Public Data:** Private fields (`donor_ref`, `note`) stay off Cardano metadata payloads by construction.

---

## 4. End-to-End Lifecycle Workflow

```mermaid
sequenceDiagram
    actor Staff as Clinic / Lab / Hospital
    participant App as BloodChain (PHP + JS)
    participant DB as MySQL (bloodchain)
    participant MN as Midnight ZK Layer
    participant ADA as Cardano L1

    Staff->>App: 1. Register unit (blood type, site, temp, optional donor ref)
    App->>MN: Generate salted midnight_unit_commitment (donor ref never stored)
    App->>DB: Insert unit (42-day expiry) + initial 'collect' handoff + ZK proof
    Staff->>App: 2. Log handoffs (transport, store, clear, transfuse)
    App->>App: Check 1.0–6.0 °C & expiry; compute SHA-256 record_hash
    App->>MN: Generate commitment, nullifier & ZK temp proof
    App->>DB: Save handoff & update unit status (or quarantine on breach)
    Staff->>App: 3. Anchor to Cardano (CIP-30 sign / Tx hash / Batch / Demo)
    App->>ADA: Build Label 7210 metadata (no PII) & verify via Blockfrost/Koios
    App->>DB: Store tx_hash, cardano_network, cardano_slot, cardano_status
```

---

## 5. Complete Feature Breakdown

### 5.1 Dashboard & Unit Registration (`index.php`)
- **Live Status Counters:** Displays counts across all 6 lifecycle states:
  - `collected` → `in_transit` → `stored` → `cleared` → `transfused` → `quarantined`
- **Dual-Chain Ledger Banner:** Shows live totals for Midnight ZK-proven handoffs (including current mode: `live`, `auto-fallback`, or `demo`) and Cardano L1-anchored handoffs (with active network badge).
- **Blood Unit Registry Table:** Lists the latest 50 units (`BU-XXXXXXXX` generated with `random_bytes(4)`), blood type (`A+`, `A-`, `B+`, `B-`, `AB+`, `AB-`, `O+`, `O-`), current status pill, Midnight/Cardano progress (`tx` count), and UTC expiration date.
- **Privacy-Preserving Unit Registration Form:**
  - Validates blood type and collection site against registered `collection` organizations in `orgs`.
  - Sets a **42-day UTC shelf life** (`expires_at`) automatically.
  - Accepts an optional **Donor / screening ref**, which is immediately transformed into a salted `midnight_commitment` and discarded—never written to the database in plaintext.
  - Logs the initial `collect` event from `Donor (Midnight shielded)` to the selected collection site.

### 5.2 Custody Timeline & Automated Cold-Chain Guardrails (`unit.php`, `lib.php`, `app.js`)
- **5 Custody Event Types (`EVENTS`):**
  1. `collect` (*Collected*)
  2. `transport` (*In transport*)
  3. `store` (*Stored*)
  4. `clear` (*Cleared by lab*)
  5. `transfuse` (*Transfused*)
- **5 Organization Types (`orgs`):** `collection`, `courier`, `bank`, `lab`, `hospital` (seeded with 6 sample organizations in `schema.sql`).
- **Real-Time Temperature Warnings (`app.js`):** Warns the operator live as they type if temperature falls outside `1.0–6.0 °C` (`TEMP_MIN` to `TEMP_MAX`).
- **Authoritative Server Enforcement (`status_after()`):**
  - If `temp_c < 1.0`, `temp_c > 6.0`, or `expires_at` is in the past, the unit is automatically marked **`quarantined`**.
  - Once a unit becomes **`transfused`** or **`quarantined`**, it is **locked** (`$locked = true`) and cannot accept further custody events.
  - Timeline entries with out-of-range temperatures are visually highlighted in red (`.alert`).

### 5.3 Tamper-Evident Local Hash Chain (`record_hash()`, `verify_chain()`)
- Every handoff row stores `prev_hash` (starting from 64-zero `GENESIS` on the first event) and `record_hash`:
  ```text
  record_hash = SHA-256(unit_code | event | from_org | to_org | temp_c (1 decimal) | created_at | prev_hash)
  ```
- Every time `unit.php` loads, `verify_chain()` recomputes every hash from record #1 forward:
  - **Valid:** Displays *"Record chain verified: no entry has been altered."*
  - **Tampered:** Immediately flags *"Tampering detected at record #ID"*—making direct SQL edits detectable on sight (great for a live judge demo!).

### 5.4 Midnight Network ZK Privacy Layer (`chain.php`, `contracts/bloodchain.compact`)
- **Shielded Unit Commitment (`midnight_unit_commitment()`):**
  - Binds `MIDNIGHT_NETWORK`, `unit_code`, `blood_type`, `collected_at`, hashed `donor_ref`, and a 16-byte random `salt` into a 64-char `midnight_commitment` and `midnight_proof_id` (`mn_unit_...`).
- **Handoff ZK Proof & Nullifier (`midnight_handoff_proof()`):**
  - **Commitment (`midnight_commitment`):** Links to the unit/previous commitment while hiding private `note` content.
  - **Nullifier (`midnight_nullifier`):** Deterministically derived from `unit_code`, `prev_hash`, and `record_hash` to prevent event replay / double-spending of a custody step.
  - **ZK Cold-Chain Predicate (`zk_temp_ok` + `midnight_proof_hash`):** Attests whether `1.0 °C <= temp_c <= 6.0 °C` without exposing private operational notes on public Cardano.
- **Midnight Proof Server Integration (`midnight_health()`):**
  - In `auto` or `live` mode, checks `MIDNIGHT_PROOF_SERVER_URL` (`/health` and `/prove-tx`, default `http://127.0.0.1:6300`).
  - If unreachable and `MIDNIGHT_MODE = 'auto'`, falls back cleanly to deterministic local simulation (`midnight_status = 'simulated'`).
- **Compact Smart Contract Blueprint (`contracts/bloodchain.compact`):**
  - Models ledger state (`round`, `handoffCount`, `unitCommitments`, `usedNullifiers`, `lastTempCompliant`), private witnesses (`donorSecret`, `handoffTempDeciC`, `handoffSalt`), and circuits `registerUnit` and `recordHandoff` (enforcing replay protection and `10..60` deci-Celsius cold-chain bounds).

### 5.5 Cardano L1 Public Anchoring & Verification (`chain.php`, `api_chain.php`, `chain.js`)
- **Canonical Metadata Payload (`cardano_metadata_payload()` under Label `7210`):**
  ```json
  {
    "7210": {
      "app": "BloodChain",
      "v": 2,
      "unit": "BU-XXXXXXXX",
      "blood_type": "O+",
      "event": "collect",
      "from_org": "Donor (Midnight shielded)",
      "to_org": "City Donation Centre",
      "created_at": "2026-12-11 16:00:00",
      "prev_hash": "0000...0000",
      "record_hash": "...",
      "midnight_commitment": "...",
      "midnight_nullifier": "...",
      "midnight_proof_hash": "...",
      "zk_temp_ok": true
    }
  }
  ```
  Notice that `donor_ref` and `note` are **never included** in label `7210`.
- **Flexible Anchoring Paths:**
  1. **Browser CIP-30 Wallet (`chain.js`):** Discovers installed Cardano wallets (`Lace`, `Eternl`, `Vespr`, `Nami`, `Flint`, `Typhon`, `Yoroi`, `Gerowallet`), connects via `enable()`, signs the canonical metadata JSON using CIP-8 (`signData`), and lets the user attach a submitted 64-char `tx_hash` or save a demo anchor.
  2. **Manual `tx_hash` Form (`unit.php`):** Paste any 64-hex transaction hash submitted via external wallet or `cardano-cli` and select `preprod`, `preview`, or `mainnet`.
  3. **Batch Anchoring (`Anchor N pending to Cardano`):** Anchors all unanchored handoffs for a unit in one click via `api_chain.php?action=cardano_anchor_all`.
  4. **Demo / Offline Anchoring:** Generates a deterministic `cardano:demo:v1` hash when offline and marks `cardano_status = 'simulated'` and `cardano_network = 'demo'`.
- **Live On-Chain Verification (`cardano_verify_tx()`):**
  - Uses **Blockfrost** (`/api/v0/txs/{hash}`) when `BLOCKFROST_API_KEY` is configured, or falls back to **Koios** public REST API (`preprod.koios.rest`, `preview.koios.rest`, `api.koios.rest`).
  - Updates `cardano_status` to `confirmed`, records `cardano_slot`, and renders direct **Cardanoscan** explorer links (`preprod.cardanoscan.io`, `preview.cardanoscan.io`, `cardanoscan.io`).

---

## 6. Database Schema (`schema.sql` & `migrate.sql`)

- **`orgs`**: Pre-seeded organizations (`id`, `name`, `type`).
- **`units`**: Blood units (`id`, `unit_code`, `blood_type`, `collected_at`, `expires_at`, `status`, `midnight_commitment`, `midnight_proof_id`, `midnight_status`).
- **`handoffs`**: Chained custody events (`id`, `unit_id`, `event`, `from_org`, `to_org`, `temp_c`, `note`, `created_at`, `prev_hash`, `record_hash`, `tx_hash`, `cardano_network`, `cardano_slot`, `cardano_status`, `anchored_at`, `midnight_commitment`, `midnight_nullifier`, `midnight_proof_hash`, `midnight_tx_hash`, `midnight_status`, `zk_temp_ok`).
- **Automatic Schema Upgrade:** `ensure_chain_schema()` in `chain.php` checks `INFORMATION_SCHEMA.COLUMNS` on connection and safely adds any missing Midnight/Cardano columns to an existing database—while `migrate.sql` provides the same upgrade via SQL.

---

## 7. API Endpoints (`api_chain.php`)

| Endpoint / Action | Method | Purpose |
| :--- | :--- | :--- |
| `?action=status` | `GET` | Returns Cardano network config, Midnight proof-server reachability/mode, and aggregate anchored/proven counts. |
| `action=midnight_prove` | `POST` | Generates or updates Midnight commitment, nullifier, and ZK proof for a `handoff_id` (optionally recording `midnight_tx_hash` / `midnight_proof_hash`). |
| `action=cardano_anchor` | `POST` | Ensures Midnight proof exists, then records a Cardano `tx_hash` (or demo anchor) and verifies live transactions when applicable. |
| `action=cardano_anchor_all` | `POST` | Anchors all unanchored handoffs belonging to a `unit_code`. |
| `action=cardano_verify` | `POST` | Queries Blockfrost or Koios to verify an existing `tx_hash` and promotes `cardano_status` to `confirmed`. |

---

## 8. File Map

| File | Role |
| :--- | :--- |
| [index.php](file:///c:/xampp/htdocs/bloodchain/index.php) | Dashboard, unit table, dual-chain metrics, and unit registration with Midnight shielding |
| [unit.php](file:///c:/xampp/htdocs/bloodchain/unit.php) | Unit detail page, tamper verification banner, custody timeline, Midnight & Cardano action panels |
| [lib.php](file:///c:/xampp/htdocs/bloodchain/lib.php) | Core DB connection, HTML escaping (`h`), SHA-256 hash chain (`record_hash`, `verify_chain`), `log_event`, layout shell |
| [chain.php](file:///c:/xampp/htdocs/bloodchain/chain.php) | Midnight commitments/ZK proofs, Cardano Label `7210` metadata, Blockfrost/Koios verification, schema auto-migration |
| [config.php](file:///c:/xampp/htdocs/bloodchain/config.php) | Network & endpoint constants with `config.local.php` and env-var override support |
| [api_chain.php](file:///c:/xampp/htdocs/bloodchain/api_chain.php) | JSON API for wallet/UI Midnight proving and Cardano anchoring/verification |
| [chain.js](file:///c:/xampp/htdocs/bloodchain/chain.js) | Cardano CIP-30 + Midnight Lace wallet connectors and async UI actions |
| [app.js](file:///c:/xampp/htdocs/bloodchain/app.js) | Live cold-chain temperature range validator (`1.0–6.0 °C`) |
| [style.css](file:///c:/xampp/htdocs/bloodchain/style.css) | Responsive UI styling, timeline beads, Cardano & Midnight badges |
| [schema.sql](file:///c:/xampp/htdocs/bloodchain/schema.sql) | Fresh database schema and seed organizations |
| [migrate.sql](file:///c:/xampp/htdocs/bloodchain/migrate.sql) | Non-destructive upgrade script for existing BloodChain databases |
| [bloodchain.compact](file:///c:/xampp/htdocs/bloodchain/contracts/bloodchain.compact) | Midnight Compact smart contract blueprint |

---

## 9. Setup & Configuration (XAMPP)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Import `schema.sql` (fresh install) or `migrate.sql` (existing DB) via phpMyAdmin or MySQL CLI.
3. *(Optional)* Create `config.local.php` alongside `config.php` to enable live testnet/mainnet keys without modifying core files:
   ```php
   <?php
   define('CARDANO_NETWORK', 'preprod');
   define('BLOCKFROST_API_KEY', 'your_blockfrost_project_id');
   define('MIDNIGHT_MODE', 'auto'); // 'auto', 'live', or 'demo'
   define('MIDNIGHT_PROOF_SERVER_URL', 'http://127.0.0.1:6300');
   ```
4. Open `http://localhost/bloodchain/` in your browser.

---

## 10. Suggested 5-Minute Judge / Customer Demo Script

1. **Dashboard Overview (`index.php`):** Point out the 6 lifecycle counters, the Dual-Chain Ledger banner, and explain why healthcare needs both **privacy (Midnight)** and **immutability (Cardano)**.
2. **Register a Shielded Unit:** Enter Blood Type `O+`, Collection Site `City Donation Centre`, a sample Donor Ref (e.g., `DONOR-9941`), and `4.0 °C`. Open the created unit and show that `DONOR-9941` is **nowhere in the timeline**—only the `Midnight Shielded Unit Commitment` is stored.
3. **Log Normal Handoffs & Inspect Public Metadata:** Log `In transport` (`SwiftCold Courier`, `3.8 °C`, note `"VIP patient transfer"`), then expand **Cardano label 7210 metadata**. Show the judge that `"VIP patient transfer"` is hidden from Cardano while `zk_temp_ok: true`, `record_hash`, and `midnight_proof_hash` are present.
4. **Anchor & Connect Wallets:** Click **Connect Cardano** / **Connect Midnight** in the header (or click **Anchor to Cardano** / **Anchor pending to Cardano** to demonstrate seamless demo fallback or live CIP-30 + Blockfrost/Koios verification).
5. **Cold-Chain Breach Protection:** Log a handoff at `9.5 °C`. Show the live warning before submit, then show the unit automatically locking into **`quarantined`** with `Cold-chain breach attested` (`zk_temp_ok: false`).
6. **Tamper Detection Finale:** In phpMyAdmin, change `temp_c` on any past `handoffs` row by `0.1 °C` and refresh `unit.php`. Point out the immediate red banner: **`Tampering detected at record #X`**.

---

## 11. Security & Integrity Controls

- **XSS Protection:** All dynamic HTML output is escaped with `htmlspecialchars(..., ENT_QUOTES, 'UTF-8')` via `h()`.
- **SQL Injection Protection:** All user inputs are bound with PDO prepared statements (`ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION`).
- **Input Validation:** Blood types, event keys, organizations, and 64-character hexadecimal transaction hashes are strictly validated server-side.
- **No Misleading Claims:** Simulated local Midnight proofs and Demo Cardano anchors are explicitly tagged `simulated` / `demo` in both database records and the UI.
