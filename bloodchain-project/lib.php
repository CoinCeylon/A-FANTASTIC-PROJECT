<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/chain.php';

const TEMP_MIN = 1.0;   // safe storage range for red cells, in °C
const TEMP_MAX = 6.0;
const BLOOD_TYPES = ['A+','A-','B+','B-','AB+','AB-','O+','O-'];
const EVENTS = [
  'collect'  => 'Collected',
  'transport'=> 'In transport',
  'store'    => 'Stored',
  'clear'    => 'Cleared by lab',
  'transfuse'=> 'Transfused',
];
const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

date_default_timezone_set('UTC');

function db(): PDO {
  static $pdo = null;
  if (!$pdo) {
    $pdo = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4', DB_USER, DB_PASS, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    ensure_chain_schema($pdo);
  }
  return $pdo;
}

// Escape text before printing it in HTML (stops XSS attacks).
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

// The "fingerprint" of one record. Change any field and the hash changes completely.
function record_hash(string $unitCode, array $r, string $prev): string {
  return hash('sha256', implode('|', [
    $unitCode, $r['event'], $r['from_org'], $r['to_org'],
    number_format((float)$r['temp_c'], 1, '.', ''), $r['created_at'], $prev,
  ]));
}

function status_after(string $event, float $temp, string $expiresAt): string {
  if ($temp < TEMP_MIN || $temp > TEMP_MAX || strtotime($expiresAt.' UTC') < time()) return 'quarantined';
  return ['collect'=>'collected','transport'=>'in_transit','store'=>'stored','clear'=>'cleared','transfuse'=>'transfused'][$event];
}

// Add one custody event, chained to the previous one, generate a Midnight ZK proof, and update the unit's status.
function log_event(PDO $pdo, array $unit, string $event, string $from, string $to, float $temp, string $note): string {
  $last = $pdo->prepare('SELECT record_hash, midnight_commitment FROM handoffs WHERE unit_id=? ORDER BY id DESC LIMIT 1');
  $last->execute([$unit['id']]);
  $lastRow = $last->fetch();
  $prev = $lastRow ? $lastRow['record_hash'] : GENESIS;
  $prevCommit = $lastRow ? ($lastRow['midnight_commitment'] ?? null) : ($unit['midnight_commitment'] ?? null);

  $r = ['event'=>$event,'from_org'=>$from,'to_org'=>$to,'temp_c'=>$temp,'created_at'=>gmdate('Y-m-d H:i:s')];
  $hash = record_hash($unit['unit_code'], $r, $prev);

  $zk = midnight_handoff_proof($unit, [
    'event'       => $event,
    'temp_c'      => $temp,
    'note'        => $note,
    'prev_hash'   => $prev,
    'record_hash' => $hash,
  ], $prevCommit);

  $pdo->prepare(
    'INSERT INTO handoffs (unit_id,event,from_org,to_org,temp_c,note,created_at,prev_hash,record_hash,midnight_commitment,midnight_nullifier,midnight_proof_hash,midnight_tx_hash,midnight_status,zk_temp_ok)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
  )->execute([
    $unit['id'], $event, $from, $to, $temp, $note, $r['created_at'], $prev, $hash,
    $zk['commitment'], $zk['nullifier'], $zk['proof_hash'], $zk['tx_hash'], $zk['status'], $zk['zk_temp_ok'],
  ]);

  $status = status_after($event, $temp, $unit['expires_at']);
  $pdo->prepare('UPDATE units SET status=? WHERE id=?')->execute([$status, $unit['id']]);
  return $status;
}

// Re-compute every hash. Returns [true] or [false, id of first broken record].
function verify_chain(PDO $pdo, array $unit): array {
  $q = $pdo->prepare('SELECT * FROM handoffs WHERE unit_id=? ORDER BY id');
  $q->execute([$unit['id']]);
  $prev = GENESIS;
  foreach ($q as $r) {
    if ($r['prev_hash'] !== $prev || record_hash($unit['unit_code'], $r, $prev) !== $r['record_hash']) return [false, $r['id']];
    $prev = $r['record_hash'];
  }
  return [true];
}

function page_head(string $title): void { ?>
<!doctype html>
<html lang="en"><head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> · BloodChain</title>
<link rel="stylesheet" href="style.css">
</head><body data-cardano-network="<?= h(CARDANO_NETWORK) ?>" data-midnight-network="<?= h(MIDNIGHT_NETWORK) ?>" data-midnight-mode="<?= h(MIDNIGHT_MODE) ?>">
<header class="top">
  <div class="top-brand">
    <a href="index.php" class="brand">BloodChain</a>
    <span>Blood unit custody · Cardano + Midnight</span>
  </div>
  <div class="wallet-bar">
    <div class="wallet-group">
      <span class="chain-chip" title="Cardano L1 anchoring network">Cardano: <b id="cardano-net-badge"><?= h(CARDANO_NETWORK) ?></b></span>
      <button type="button" class="btn-wallet" id="btn-connect-cardano">Connect Cardano</button>
    </div>
    <div class="wallet-group">
      <span class="chain-chip midnight" title="Midnight Network ZK privacy layer">Midnight: <b id="midnight-net-badge"><?= h(MIDNIGHT_NETWORK) ?></b></span>
      <button type="button" class="btn-wallet midnight" id="btn-connect-midnight">Connect Midnight</button>
    </div>
  </div>
</header>
<div class="wallet-status-strip" id="wallet-status-strip" hidden></div>
<main>
<?php }

function page_foot(): void { ?>
</main>
<script src="app.js"></script>
<script src="chain.js"></script>
</body></html>
<?php }
