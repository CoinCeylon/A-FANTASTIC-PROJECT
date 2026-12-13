<?php
require 'lib.php';
$pdo = db();
$err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $type = $_POST['blood_type'] ?? '';
  $temp = (float)($_POST['temp_c'] ?? 0);
  $donorRef = trim((string)($_POST['donor_ref'] ?? ''));
  $q = $pdo->prepare("SELECT name FROM orgs WHERE id=? AND type='collection'");
  $q->execute([(int)($_POST['org_id'] ?? 0)]);
  $site = $q->fetchColumn();

  if (!in_array($type, BLOOD_TYPES, true) || !$site) {
    $err = 'Choose a blood type and a collection site.';
  } else {
    $code = 'BU-' . strtoupper(bin2hex(random_bytes(4)));
    $collectedAt = gmdate('Y-m-d H:i:s');
    $expiresAt   = gmdate('Y-m-d H:i:s', time() + 42*86400);
    $mnUnit = midnight_unit_commitment($code, $type, $collectedAt, $donorRef);

    $unit = [
      'unit_code'           => $code,
      'blood_type'          => $type,
      'collected_at'        => $collectedAt,
      'expires_at'          => $expiresAt,
      'midnight_commitment' => $mnUnit['commitment'],
    ];

    $pdo->beginTransaction();
    $pdo->prepare(
      'INSERT INTO units (unit_code,blood_type,collected_at,expires_at,midnight_commitment,midnight_proof_id,midnight_status) VALUES (?,?,?,?,?,?,?)'
    )->execute([$code, $type, $collectedAt, $expiresAt, $mnUnit['commitment'], $mnUnit['proof_id'], $mnUnit['status']]);
    $unit['id'] = (int)$pdo->lastInsertId();
    log_event($pdo, $unit, 'collect', 'Donor (Midnight shielded)', $site, $temp, 'Unit registered');
    $pdo->commit();
    header('Location: unit.php?code=' . urlencode($code));
    exit;
  }
}

$units = $pdo->query(
  "SELECT u.*,
          COUNT(h.id) AS event_count,
          SUM(CASE WHEN h.tx_hash IS NOT NULL AND h.tx_hash <> '' THEN 1 ELSE 0 END) AS anchored_count,
          SUM(CASE WHEN h.midnight_proof_hash IS NOT NULL AND h.midnight_proof_hash <> '' THEN 1 ELSE 0 END) AS proven_count
   FROM units u
   LEFT JOIN handoffs h ON h.unit_id = u.id
   GROUP BY u.id
   ORDER BY u.id DESC
   LIMIT 50"
)->fetchAll();
$counts = $pdo->query('SELECT status, COUNT(*) n FROM units GROUP BY status')->fetchAll(PDO::FETCH_KEY_PAIR);
$chainStats = $pdo->query(
  "SELECT
     COUNT(*) AS total_events,
     SUM(CASE WHEN tx_hash IS NOT NULL AND tx_hash <> '' THEN 1 ELSE 0 END) AS cardano_anchored,
     SUM(CASE WHEN cardano_status = 'confirmed' THEN 1 ELSE 0 END) AS cardano_confirmed,
     SUM(CASE WHEN midnight_proof_hash IS NOT NULL AND midnight_proof_hash <> '' THEN 1 ELSE 0 END) AS midnight_proven
   FROM handoffs"
)->fetch();
$mnHealth = midnight_health();
$sites  = $pdo->query("SELECT id,name FROM orgs WHERE type='collection'")->fetchAll();

page_head('Dashboard'); ?>
<section class="chain-banner">
  <div>
    <strong>Dual-Chain Ledger</strong>
    <span>Midnight protects donor &amp; lab privacy via ZK proofs; Cardano anchors public custody hashes.</span>
  </div>
  <div class="chain-metrics">
    <span class="badge midnight">Midnight ZK: <?= (int)($chainStats['midnight_proven'] ?? 0) ?>/<?= (int)($chainStats['total_events'] ?? 0) ?> proven (<?= h($mnHealth['mode']) ?>)</span>
    <span class="badge cardano">Cardano L1 (<?= h(CARDANO_NETWORK) ?>): <?= (int)($chainStats['cardano_anchored'] ?? 0) ?>/<?= (int)($chainStats['total_events'] ?? 0) ?> anchored</span>
  </div>
</section>

<section class="stats">
  <?php foreach (['collected','in_transit','stored','cleared','transfused','quarantined'] as $s): ?>
    <div class="stat <?= $s ?>"><b><?= (int)($counts[$s] ?? 0) ?></b><?= str_replace('_',' ',$s) ?></div>
  <?php endforeach; ?>
</section>

<div class="cols">
  <section>
    <div class="section-head">
      <h2>Blood units</h2>
      <a href="#register-unit" class="mobile-jump">+ Register unit</a>
    </div>
    <?php if (!$units): ?><p class="empty">No units yet. Register the first one using the form.</p><?php endif; ?>
    <div class="table-wrap">
      <table class="units-table">
        <thead><tr><th>Unit</th><th>Type</th><th>Status</th><th>Midnight / Cardano</th><th>Expires (UTC)</th></tr></thead>
        <tbody>
        <?php foreach ($units as $u): ?>
          <tr>
            <td data-label="Unit"><a href="unit.php?code=<?= h($u['unit_code']) ?>"><?= h($u['unit_code']) ?></a></td>
            <td data-label="Type"><?= h($u['blood_type']) ?></td>
            <td data-label="Status"><span class="pill <?= h($u['status']) ?>"><?= h(str_replace('_',' ',$u['status'])) ?></span></td>
            <td data-label="Midnight / Cardano" class="chain-cell">
              <div class="chain-badges">
                <span class="badge midnight"><?= h($u['midnight_status'] ?? 'unshielded') ?></span>
                <span class="badge cardano"><?= (int)$u['anchored_count'] ?>/<?= (int)$u['event_count'] ?> tx</span>
              </div>
            </td>
            <td data-label="Expires (UTC)"><?= h(substr($u['expires_at'],0,10)) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <aside id="register-unit">
    <h2>Register a unit</h2>
    <?php if ($err): ?><p class="error"><?= h($err) ?></p><?php endif; ?>
    <form method="post" class="card">
      <label>Blood type
        <select name="blood_type" required>
          <option value="">Select…</option>
          <?php foreach (BLOOD_TYPES as $t): ?><option><?= h($t) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Collection site
        <select name="org_id" required>
          <?php foreach ($sites as $s): ?><option value="<?= (int)$s['id'] ?>"><?= h($s['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <label>Donor / screening ref <small>(optional, shielded via Midnight)</small>
        <input type="text" name="donor_ref" maxlength="80" placeholder="Never stored in plaintext" autocomplete="off">
      </label>
      <label>Temperature (°C)
        <input type="number" name="temp_c" step="0.1" inputmode="decimal" value="4.0" data-temp required>
      </label>
      <p class="hint" data-temp-hint></p>
      <button type="submit">Register unit &amp; shield</button>
    </form>
  </aside>
</div>
<?php page_foot();
