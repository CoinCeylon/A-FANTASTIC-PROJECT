<?php
// Cardano L1 anchoring + Midnight Network ZK privacy helpers.

function ensure_chain_schema(PDO $pdo): void {
  static $checked = false;
  if ($checked) return;
  $checked = true;

  $existing = [];
  $q = $pdo->prepare(
    "SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('units','handoffs')"
  );
  $q->execute();
  foreach ($q as $row) {
    $existing[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
  }

  $alters = [
    'units' => [
      'midnight_commitment' => "ALTER TABLE units ADD COLUMN midnight_commitment CHAR(64) NULL",
      'midnight_proof_id'   => "ALTER TABLE units ADD COLUMN midnight_proof_id VARCHAR(128) NULL",
      'midnight_status'     => "ALTER TABLE units ADD COLUMN midnight_status ENUM('unshielded','shielded','verified','simulated') NOT NULL DEFAULT 'unshielded'",
    ],
    'handoffs' => [
      'cardano_network'     => "ALTER TABLE handoffs ADD COLUMN cardano_network VARCHAR(24) NULL",
      'cardano_slot'        => "ALTER TABLE handoffs ADD COLUMN cardano_slot BIGINT NULL",
      'cardano_status'      => "ALTER TABLE handoffs ADD COLUMN cardano_status ENUM('pending','submitted','confirmed','simulated') NOT NULL DEFAULT 'pending'",
      'anchored_at'         => "ALTER TABLE handoffs ADD COLUMN anchored_at DATETIME NULL",
      'midnight_commitment' => "ALTER TABLE handoffs ADD COLUMN midnight_commitment CHAR(64) NULL",
      'midnight_nullifier'  => "ALTER TABLE handoffs ADD COLUMN midnight_nullifier CHAR(64) NULL",
      'midnight_proof_hash' => "ALTER TABLE handoffs ADD COLUMN midnight_proof_hash CHAR(64) NULL",
      'midnight_tx_hash'    => "ALTER TABLE handoffs ADD COLUMN midnight_tx_hash CHAR(64) NULL",
      'midnight_status'     => "ALTER TABLE handoffs ADD COLUMN midnight_status ENUM('pending','proven','verified','simulated') NOT NULL DEFAULT 'pending'",
      'zk_temp_ok'          => "ALTER TABLE handoffs ADD COLUMN zk_temp_ok TINYINT(1) NOT NULL DEFAULT 1",
    ],
  ];

  foreach ($alters as $table => $cols) {
    foreach ($cols as $col => $sql) {
      if (empty($existing[$table][$col])) {
        $pdo->exec($sql);
      }
    }
  }
}

function http_json_request(string $method, string $url, array $headers = [], ?array $body = null, int $timeoutSec = 3): array {
  $payload = $body !== null ? json_encode($body, JSON_UNESCAPED_SLASHES) : null;
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    $hdrs = $headers;
    if ($payload !== null) {
      $hdrs[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
      CURLOPT_CUSTOMREQUEST  => strtoupper($method),
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT        => $timeoutSec,
      CURLOPT_CONNECTTIMEOUT => min(2, $timeoutSec),
      CURLOPT_HTTPHEADER     => $hdrs,
      CURLOPT_POSTFIELDS     => $payload,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
      return ['ok' => false, 'status' => 0, 'error' => $err ?: 'Request failed', 'data' => null];
    }
    $decoded = json_decode($resp, true);
    return ['ok' => ($code >= 200 && $code < 300), 'status' => $code, 'error' => $code >= 400 ? $resp : null, 'data' => $decoded, 'raw' => $resp];
  }

  $hdrText = implode("\r\n", array_merge($headers, $payload !== null ? ['Content-Type: application/json'] : []));
  $ctx = stream_context_create([
    'http' => [
      'method'  => strtoupper($method),
      'header'  => $hdrText,
      'content' => $payload ?? '',
      'timeout' => $timeoutSec,
      'ignore_errors' => true,
    ],
  ]);
  $resp = @file_get_contents($url, false, $ctx);
  $code = 0;
  if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
    $code = (int)$m[1];
  }
  if ($resp === false) {
    return ['ok' => false, 'status' => $code, 'error' => 'HTTP request failed', 'data' => null];
  }
  return ['ok' => ($code >= 200 && $code < 300), 'status' => $code, 'error' => $code >= 400 ? $resp : null, 'data' => json_decode($resp, true), 'raw' => $resp];
}

// ---------- Midnight Network ZK Privacy Layer ----------

function midnight_health(): array {
  if (MIDNIGHT_MODE === 'demo' || MIDNIGHT_PROOF_SERVER_URL === '') {
    return ['reachable' => false, 'mode' => 'demo', 'url' => MIDNIGHT_PROOF_SERVER_URL];
  }
  $res = http_json_request('GET', rtrim(MIDNIGHT_PROOF_SERVER_URL, '/') . '/health', [], null, 1);
  if (!$res['ok']) {
    $res = http_json_request('GET', rtrim(MIDNIGHT_PROOF_SERVER_URL, '/') . '/', [], null, 1);
  }
  return [
    'reachable' => $res['ok'],
    'mode'      => $res['ok'] ? 'live' : (MIDNIGHT_MODE === 'auto' ? 'auto-fallback' : 'offline'),
    'url'       => MIDNIGHT_PROOF_SERVER_URL,
  ];
}

function midnight_unit_commitment(string $unitCode, string $bloodType, string $collectedAt, string $donorRef = ''): array {
  $salt = bin2hex(random_bytes(16));
  $donorDigest = $donorRef !== '' ? hash('sha256', 'donor|' . trim($donorRef)) : hash('sha256', 'anonymous|' . $salt);
  $commitment = hash('sha256', implode('|', ['midnight:unit:v1', MIDNIGHT_NETWORK, $unitCode, $bloodType, $collectedAt, $donorDigest, $salt]));
  $proofId = 'mn_unit_' . substr(hash('sha256', $commitment . '|' . $salt), 0, 24);
  $status = (MIDNIGHT_MODE === 'live' && midnight_health()['reachable']) ? 'shielded' : 'simulated';
  return [
    'commitment' => $commitment,
    'proof_id'   => $proofId,
    'status'     => $status,
  ];
}

function midnight_handoff_proof(array $unit, array $handoff, ?string $prevCommitment = null): array {
  $temp = (float)$handoff['temp_c'];
  $tempOk = ($temp >= TEMP_MIN && $temp <= TEMP_MAX) ? 1 : 0;
  $prevC = $prevCommitment ?: ($unit['midnight_commitment'] ?? GENESIS);

  // Commitment hides note & donor identity while binding record_hash and temperature bounds.
  $salt = bin2hex(random_bytes(16));
  $commitment = hash('sha256', implode('|', [
    'midnight:handoff:v1',
    MIDNIGHT_NETWORK,
    $unit['unit_code'],
    $handoff['record_hash'],
    $handoff['note'] ?? '',
    $prevC,
    $salt,
  ]));

  // Nullifier prevents replay / duplicate transition of the same chained record.
  $nullifier = hash('sha256', implode('|', [
    'midnight:nullifier:v1',
    $unit['unit_code'],
    $handoff['prev_hash'],
    $handoff['record_hash'],
  ]));

  // Public ZK proof digest attesting temp_c in [TEMP_MIN, TEMP_MAX] without revealing private note.
  $proofInputs = [
    'circuit'       => 'recordHandoff',
    'network'       => MIDNIGHT_NETWORK,
    'contract'      => MIDNIGHT_CONTRACT_ADDRESS ?: 'bloodchain.compact#v1',
    'unit_code'     => $unit['unit_code'],
    'event'         => $handoff['event'],
    'prev_commit'   => $prevC,
    'commitment'    => $commitment,
    'nullifier'     => $nullifier,
    'zk_temp_ok'    => (bool)$tempOk,
    'temp_bounds'   => [TEMP_MIN, TEMP_MAX],
    'record_hash'   => $handoff['record_hash'],
  ];

  $status = 'simulated';
  $proofHash = hash('sha256', 'zkp:v1|' . json_encode($proofInputs, JSON_UNESCAPED_SLASHES));
  $mnTxHash = null;

  if (MIDNIGHT_MODE !== 'demo' && MIDNIGHT_PROOF_SERVER_URL !== '') {
    $health = midnight_health();
    if ($health['reachable']) {
      // Attempt proof-server check/prove call if a local Midnight Proof Server is running.
      $res = http_json_request('POST', rtrim(MIDNIGHT_PROOF_SERVER_URL, '/') . '/prove-tx', [], $proofInputs, 2);
      if ($res['ok']) {
        $status = 'proven';
        if (!empty($res['data']['proofHash']) && preg_match('/^[a-f0-9]{64}$/i', $res['data']['proofHash'])) {
          $proofHash = strtolower($res['data']['proofHash']);
        }
        if (!empty($res['data']['txHash']) && preg_match('/^[a-f0-9]{64}$/i', $res['data']['txHash'])) {
          $mnTxHash = strtolower($res['data']['txHash']);
        }
      }
    }
  }

  return [
    'commitment' => $commitment,
    'nullifier'  => $nullifier,
    'proof_hash' => $proofHash,
    'tx_hash'    => $mnTxHash,
    'status'     => $status,
    'zk_temp_ok' => $tempOk,
    'public_inputs' => $proofInputs,
  ];
}

// ---------- Cardano L1 Public Anchoring Layer ----------

function cardano_explorer_url(?string $txHash, ?string $network): ?string {
  if (!$txHash || !preg_match('/^[a-f0-9]{64}$/i', $txHash)) return null;
  $net = strtolower((string)$network);
  if ($net === 'preprod') return 'https://preprod.cardanoscan.io/transaction/' . $txHash;
  if ($net === 'preview') return 'https://preview.cardanoscan.io/transaction/' . $txHash;
  if ($net === 'mainnet') return 'https://cardanoscan.io/transaction/' . $txHash;
  return null;
}

function cardano_blockfrost_base(string $network): ?string {
  return match (strtolower($network)) {
    'mainnet' => 'https://cardano-mainnet.blockfrost.io/api/v0',
    'preprod' => 'https://cardano-preprod.blockfrost.io/api/v0',
    'preview' => 'https://cardano-preview.blockfrost.io/api/v0',
    default   => null,
  };
}

function cardano_koios_base(string $network): ?string {
  return match (strtolower($network)) {
    'mainnet' => 'https://api.koios.rest/api/v1',
    'preprod' => 'https://preprod.koios.rest/api/v1',
    'preview' => 'https://preview.koios.rest/api/v1',
    default   => null,
  };
}

// Build canonical CIP-20 / label 7210 metadata payload (strictly free of donor PII or private notes).
function cardano_metadata_payload(array $unit, array $handoff): array {
  return [
    (string)CARDANO_METADATA_LABEL => [
      'app'                 => 'BloodChain',
      'v'                   => 2,
      'unit'                => $unit['unit_code'],
      'blood_type'          => $unit['blood_type'],
      'event'               => $handoff['event'],
      'from_org'            => $handoff['from_org'],
      'to_org'              => $handoff['to_org'],
      'created_at'          => $handoff['created_at'],
      'prev_hash'           => $handoff['prev_hash'],
      'record_hash'         => $handoff['record_hash'],
      'midnight_commitment' => $handoff['midnight_commitment'] ?? null,
      'midnight_nullifier'  => $handoff['midnight_nullifier'] ?? null,
      'midnight_proof_hash' => $handoff['midnight_proof_hash'] ?? null,
      'zk_temp_ok'          => (bool)($handoff['zk_temp_ok'] ?? true),
    ],
  ];
}

function cardano_verify_tx(string $txHash, string $network = CARDANO_NETWORK): array {
  if (!preg_match('/^[a-f0-9]{64}$/i', $txHash)) {
    return ['ok' => false, 'verified' => false, 'error' => 'Invalid 64-char hex transaction hash.'];
  }
  $net = strtolower($network);
  if ($net === 'demo') {
    return ['ok' => true, 'verified' => false, 'source' => 'demo', 'slot' => null, 'error' => 'Demo anchors are local simulations and do not exist on public Cardano.'];
  }

  $bfBase = cardano_blockfrost_base($net);
  if ($bfBase && BLOCKFROST_API_KEY !== '') {
    $res = http_json_request('GET', $bfBase . '/txs/' . $txHash, ['project_id: ' . BLOCKFROST_API_KEY], null, 4);
    if ($res['ok'] && is_array($res['data'])) {
      return [
        'ok'       => true,
        'verified' => true,
        'source'   => 'blockfrost',
        'slot'     => isset($res['data']['slot']) ? (int)$res['data']['slot'] : null,
        'block'    => $res['data']['block'] ?? null,
      ];
    }
    if ($res['status'] === 404) {
      return ['ok' => true, 'verified' => false, 'source' => 'blockfrost', 'error' => 'Transaction not found on Cardano ' . $net . ' yet.'];
    }
  }

  $koiosBase = cardano_koios_base($net);
  if ($koiosBase) {
    $res = http_json_request('POST', $koiosBase . '/tx_info', [], ['_tx_hashes' => [$txHash]], 4);
    if ($res['ok'] && is_array($res['data']) && !empty($res['data'][0])) {
      $tx = $res['data'][0];
      return [
        'ok'       => true,
        'verified' => true,
        'source'   => 'koios',
        'slot'     => isset($tx['absolute_slot']) ? (int)$tx['absolute_slot'] : null,
        'block'    => $tx['block_hash'] ?? null,
      ];
    }
    return ['ok' => false, 'verified' => false, 'source' => 'koios', 'error' => $res['error'] ?: 'Transaction not found or RPC unreachable.'];
  }

  return ['ok' => false, 'verified' => false, 'error' => 'Unsupported Cardano network: ' . $network];
}

function cardano_anchor_handoff(PDO $pdo, array $unit, array $handoff, ?string $txHash = null, ?string $network = null, ?int $slot = null, string $mode = 'auto'): array {
  $net = strtolower($network ?: CARDANO_NETWORK);
  $now = gmdate('Y-m-d H:i:s');

  if ($txHash !== null && $txHash !== '') {
    if (!preg_match('/^[a-f0-9]{64}$/i', $txHash)) {
      return ['ok' => false, 'error' => 'Transaction hash must be 64 hexadecimal characters.'];
    }
    $txHash = strtolower($txHash);
    $status = ($net === 'demo') ? 'simulated' : 'submitted';
    $verified = null;
    if ($net !== 'demo') {
      $check = cardano_verify_tx($txHash, $net);
      if (!empty($check['verified'])) {
        $status = 'confirmed';
        $slot = $check['slot'] ?? $slot;
        $verified = true;
      }
    }
    $pdo->prepare('UPDATE handoffs SET tx_hash=?, cardano_network=?, cardano_slot=?, cardano_status=?, anchored_at=? WHERE id=?')
        ->execute([$txHash, $net, $slot, $status, $now, $handoff['id']]);
    return [
      'ok'       => true,
      'tx_hash'  => $txHash,
      'network'  => $net,
      'slot'     => $slot,
      'status'   => $status,
      'verified' => $verified,
      'explorer' => cardano_explorer_url($txHash, $net),
    ];
  }

  if ($mode === 'live') {
    return ['ok' => false, 'error' => 'Live Cardano anchoring requires a signed wallet tx hash or submitted CBOR transaction.'];
  }

  // Deterministic demo anchor hash derived from the event metadata payload.
  $metaJson = json_encode(cardano_metadata_payload($unit, $handoff), JSON_UNESCAPED_SLASHES);
  $demoTx = hash('sha256', 'cardano:demo:v1|' . $metaJson);
  $pdo->prepare('UPDATE handoffs SET tx_hash=?, cardano_network=?, cardano_slot=NULL, cardano_status=?, anchored_at=? WHERE id=?')
      ->execute([$demoTx, 'demo', 'simulated', $now, $handoff['id']]);

  return [
    'ok'       => true,
    'tx_hash'  => $demoTx,
    'network'  => 'demo',
    'slot'     => null,
    'status'   => 'simulated',
    'verified' => false,
    'explorer' => null,
  ];
}
