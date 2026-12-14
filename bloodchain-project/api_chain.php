<?php
require_once __DIR__ . '/lib.php';

header('Content-Type: application/json; charset=utf-8');

$pdo = db();
$action = $_GET['action'] ?? ($_POST['action'] ?? '');

// Support JSON POST bodies as well as form-encoded requests.
$jsonBody = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') !== false) {
  $raw = file_get_contents('php://input');
  $decoded = json_decode($raw, true);
  if (is_array($decoded)) {
    $jsonBody = $decoded;
    $action = $decoded['action'] ?? $action;
  }
}
$in = array_merge($_POST, $jsonBody);

function json_out(array $payload, int $code = 200): void {
  http_response_code($code);
  echo json_encode($payload, JSON_UNESCAPED_SLASHES);
  exit;
}

if ($action === 'status') {
  $mn = midnight_health();
  $stats = $pdo->query(
    "SELECT
      COUNT(*) AS total_handoffs,
      SUM(CASE WHEN tx_hash IS NOT NULL AND tx_hash <> '' THEN 1 ELSE 0 END) AS anchored_handoffs,
      SUM(CASE WHEN cardano_status = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_handoffs,
      SUM(CASE WHEN midnight_proof_hash IS NOT NULL AND midnight_proof_hash <> '' THEN 1 ELSE 0 END) AS proven_handoffs
     FROM handoffs"
  )->fetch();
  json_out([
    'ok' => true,
    'cardano' => [
      'network' => CARDANO_NETWORK,
      'blockfrost_configured' => BLOCKFROST_API_KEY !== '',
      'metadata_label' => CARDANO_METADATA_LABEL,
    ],
    'midnight' => [
      'network' => MIDNIGHT_NETWORK,
      'mode' => MIDNIGHT_MODE,
      'proof_server_url' => MIDNIGHT_PROOF_SERVER_URL,
      'proof_server_reachable' => $mn['reachable'],
      'effective_mode' => $mn['mode'],
      'contract_address' => MIDNIGHT_CONTRACT_ADDRESS,
    ],
    'stats' => array_map('intval', $stats ?: []),
  ]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  json_out(['ok' => false, 'error' => 'POST required for this action.'], 405);
}

if ($action === 'midnight_prove') {
  $handoffId = (int)($in['handoff_id'] ?? 0);
  $q = $pdo->prepare('SELECT * FROM handoffs WHERE id=?');
  $q->execute([$handoffId]);
  $h = $q->fetch();
  if (!$h) json_out(['ok' => false, 'error' => 'Handoff not found.'], 404);

  $uq = $pdo->prepare('SELECT * FROM units WHERE id=?');
  $uq->execute([$h['unit_id']]);
  $unit = $uq->fetch();
  if (!$unit) json_out(['ok' => false, 'error' => 'Unit not found.'], 404);

  // Allow client-supplied Midnight Lace wallet tx/proof hashes when connected.
  $walletTx = trim((string)($in['midnight_tx_hash'] ?? ''));
  $walletProof = trim((string)($in['midnight_proof_hash'] ?? ''));

  $prevQ = $pdo->prepare('SELECT midnight_commitment FROM handoffs WHERE unit_id=? AND id < ? ORDER BY id DESC LIMIT 1');
  $prevQ->execute([$unit['id'], $h['id']]);
  $prevCommit = $prevQ->fetchColumn() ?: ($unit['midnight_commitment'] ?? null);

  $zk = midnight_handoff_proof($unit, $h, $prevCommit);
  if ($walletTx !== '' && preg_match('/^[a-f0-9]{64}$/i', $walletTx)) {
    $zk['tx_hash'] = strtolower($walletTx);
    $zk['status'] = 'verified';
  }
  if ($walletProof !== '' && preg_match('/^[a-f0-9]{64}$/i', $walletProof)) {
    $zk['proof_hash'] = strtolower($walletProof);
  }

  $pdo->prepare(
    'UPDATE handoffs SET midnight_commitment=?, midnight_nullifier=?, midnight_proof_hash=?, midnight_tx_hash=?, midnight_status=?, zk_temp_ok=? WHERE id=?'
  )->execute([
    $zk['commitment'], $zk['nullifier'], $zk['proof_hash'], $zk['tx_hash'], $zk['status'], $zk['zk_temp_ok'], $h['id'],
  ]);

  json_out([
    'ok' => true,
    'handoff_id' => $h['id'],
    'midnight' => $zk,
  ]);
}

if ($action === 'cardano_anchor') {
  $handoffId = (int)($in['handoff_id'] ?? 0);
  $q = $pdo->prepare('SELECT * FROM handoffs WHERE id=?');
  $q->execute([$handoffId]);
  $h = $q->fetch();
  if (!$h) json_out(['ok' => false, 'error' => 'Handoff not found.'], 404);

  $uq = $pdo->prepare('SELECT * FROM units WHERE id=?');
  $uq->execute([$h['unit_id']]);
  $unit = $uq->fetch();
  if (!$unit) json_out(['ok' => false, 'error' => 'Unit not found.'], 404);

  // Ensure Midnight commitment exists before anchoring to Cardano.
  if (empty($h['midnight_commitment']) || empty($h['midnight_proof_hash'])) {
    $zk = midnight_handoff_proof($unit, $h);
    $pdo->prepare(
      'UPDATE handoffs SET midnight_commitment=?, midnight_nullifier=?, midnight_proof_hash=?, midnight_tx_hash=?, midnight_status=?, zk_temp_ok=? WHERE id=?'
    )->execute([
      $zk['commitment'], $zk['nullifier'], $zk['proof_hash'], $zk['tx_hash'], $zk['status'], $zk['zk_temp_ok'], $h['id'],
    ]);
    $h['midnight_commitment'] = $zk['commitment'];
    $h['midnight_nullifier']  = $zk['nullifier'];
    $h['midnight_proof_hash'] = $zk['proof_hash'];
    $h['zk_temp_ok']          = $zk['zk_temp_ok'];
  }

  $txHash  = isset($in['tx_hash']) ? trim((string)$in['tx_hash']) : null;
  $network = isset($in['network']) ? trim((string)$in['network']) : CARDANO_NETWORK;
  $slot    = isset($in['slot']) && $in['slot'] !== '' ? (int)$in['slot'] : null;
  $mode    = trim((string)($in['mode'] ?? 'auto'));

  $res = cardano_anchor_handoff($pdo, $unit, $h, $txHash, $network, $slot, $mode);
  if (!$res['ok']) json_out($res, 400);

  $res['metadata'] = cardano_metadata_payload($unit, $h);
  json_out($res);
}

if ($action === 'cardano_anchor_all') {
  $unitCode = trim((string)($in['unit_code'] ?? ''));
  $uq = $pdo->prepare('SELECT * FROM units WHERE unit_code=?');
  $uq->execute([$unitCode]);
  $unit = $uq->fetch();
  if (!$unit) json_out(['ok' => false, 'error' => 'Unit not found.'], 404);

  $hq = $pdo->prepare("SELECT * FROM handoffs WHERE unit_id=? AND (tx_hash IS NULL OR tx_hash='') ORDER BY id");
  $hq->execute([$unit['id']]);
  $pending = $hq->fetchAll();

  $txHash  = isset($in['tx_hash']) ? trim((string)$in['tx_hash']) : null;
  $network = isset($in['network']) ? trim((string)$in['network']) : CARDANO_NETWORK;
  $mode    = trim((string)($in['mode'] ?? 'auto'));

  $results = [];
  foreach ($pending as $h) {
    if (empty($h['midnight_commitment']) || empty($h['midnight_proof_hash'])) {
      $zk = midnight_handoff_proof($unit, $h);
      $pdo->prepare(
        'UPDATE handoffs SET midnight_commitment=?, midnight_nullifier=?, midnight_proof_hash=?, midnight_tx_hash=?, midnight_status=?, zk_temp_ok=? WHERE id=?'
      )->execute([
        $zk['commitment'], $zk['nullifier'], $zk['proof_hash'], $zk['tx_hash'], $zk['status'], $zk['zk_temp_ok'], $h['id'],
      ]);
      $h['midnight_commitment'] = $zk['commitment'];
      $h['midnight_nullifier']  = $zk['nullifier'];
      $h['midnight_proof_hash'] = $zk['proof_hash'];
      $h['zk_temp_ok']          = $zk['zk_temp_ok'];
    }
    $results[] = cardano_anchor_handoff($pdo, $unit, $h, $txHash, $network, null, $mode);
  }

  json_out(['ok' => true, 'anchored_count' => count($results), 'results' => $results]);
}

if ($action === 'cardano_verify') {
  $handoffId = (int)($in['handoff_id'] ?? 0);
  $q = $pdo->prepare('SELECT * FROM handoffs WHERE id=?');
  $q->execute([$handoffId]);
  $h = $q->fetch();
  if (!$h || empty($h['tx_hash'])) {
    json_out(['ok' => false, 'error' => 'No Cardano transaction hash on this handoff.'], 404);
  }
  $net = $h['cardano_network'] ?: CARDANO_NETWORK;
  $check = cardano_verify_tx($h['tx_hash'], $net);
  if (!empty($check['verified'])) {
    $pdo->prepare("UPDATE handoffs SET cardano_status='confirmed', cardano_slot=COALESCE(?, cardano_slot) WHERE id=?")
        ->execute([$check['slot'] ?? null, $h['id']]);
  }
  $check['explorer'] = cardano_explorer_url($h['tx_hash'], $net);
  json_out($check);
}

json_out(['ok' => false, 'error' => 'Unknown action.'], 400);
