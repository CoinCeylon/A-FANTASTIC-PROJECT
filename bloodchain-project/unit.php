<?php
require 'lib.php';
$pdo = db();

$q = $pdo->prepare('SELECT * FROM units WHERE unit_code=?');
$q->execute([$_GET['code'] ?? '']);
$unit = $q->fetch();
if (!$unit) { http_response_code(404); page_head('Not found'); echo '<p class="error">Unit not found.</p>'; page_foot(); exit; }

$locked = in_array($unit['status'], ['transfused','quarantined'], true);
$err = '';
$notice = '';

$hist = $pdo->prepare('SELECT * FROM handoffs WHERE unit_id=? ORDER BY id');
$hist->execute([$unit['id']]);
$records = $hist->fetchAll();
$holder = $records ? end($records)['to_org'] : '—';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $formAction = $_POST['form_action'] ?? 'handoff';

  if ($formAction === 'manual_tx') {
    $hid = (int)($_POST['handoff_id'] ?? 0);
    $txHash = trim((string)($_POST['tx_hash'] ?? ''));
    $net = trim((string)($_POST['cardano_network'] ?? CARDANO_NETWORK));
    foreach ($records as $rec) {
      if ((int)$rec['id'] === $hid) {
        $res = cardano_anchor_handoff($pdo, $unit, $rec, $txHash, $net);
        if ($res['ok']) {
          header('Location: unit.php?code=' . urlencode($unit['unit_code']));
          exit;
        }
        $err = $res['error'] ?? 'Could not record Cardano transaction.';
        break;
      }
    }
  } elseif (!$locked) {
    $event = $_POST['event'] ?? '';
    $temp  = (float)($_POST['temp_c'] ?? 0);
    $to    = $_POST['to_org'] ?? '';
    $ok = $pdo->prepare('SELECT COUNT(*) FROM orgs WHERE name=?');
    $ok->execute([$to]);
    if (!isset(EVENTS[$event]) || !$ok->fetchColumn()) {
      $err = 'Choose an event and a receiving organisation.';
    } else {
      log_event($pdo, $unit, $event, $holder, $to, $temp, substr(trim($_POST['note'] ?? ''), 0, 200));
      header('Location: unit.php?code=' . urlencode($unit['unit_code']));
      exit;
    }
  }
}

$orgs = $pdo->query('SELECT name FROM orgs ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
$chain = verify_chain($pdo, $unit);
$anchoredCount = count(array_filter($records, fn($r) => !empty($r['tx_hash'])));
$pendingCount  = count($records) - $anchoredCount;

page_head($unit['unit_code']); ?>
<p><a href="index.php">← All units</a></p>
<div class="unit-head">
  <h1><?= h($unit['unit_code']) ?></h1>
  <span class="pill <?= h($unit['status']) ?>"><?= h(str_replace('_',' ',$unit['status'])) ?></span>
  <span class="badge midnight">Midnight: <?= h($unit['midnight_status'] ?? 'unshielded') ?></span>
  <span class="badge cardano">Cardano: <?= $anchoredCount ?>/<?= count($records) ?> anchored</span>
</div>
<p class="meta">Type <b><?= h($unit['blood_type']) ?></b> · Expires <?= h(substr($unit['expires_at'],0,10)) ?> · Currently with <b><?= h($holder) ?></b></p>

<section class="chain-panel">
  <div>
    <strong>Midnight Shielded Unit Commitment</strong>
    <?php if (!empty($unit['midnight_commitment'])): ?>
      <code title="<?= h($unit['midnight_commitment']) ?>"><?= h($unit['midnight_commitment']) ?></code>
      <small>Proof ID: <?= h($unit['midnight_proof_id'] ?? '—') ?> · Donor identity &amp; private notes stay off public Cardano.</small>
    <?php else: ?>
      <small>Unit created before Midnight shielding was enabled.</small>
    <?php endif; ?>
  </div>
  <div class="chain-panel-actions">
    <?php if ($pendingCount > 0): ?>
      <button type="button" class="btn-secondary" id="btn-anchor-all" data-unit-code="<?= h($unit['unit_code']) ?>">Anchor <?= $pendingCount ?> pending to Cardano</button>
    <?php endif; ?>
  </div>
</section>

<?php if ($chain[0]): ?>
  <p class="verify ok">Record chain verified: no entry has been altered.</p>
<?php else: ?>
  <p class="verify bad">Tampering detected at record #<?= (int)$chain[1] ?>.</p>
<?php endif; ?>

<?php if ($err): ?><p class="error"><?= h($err) ?></p><?php endif; ?>
<?php if ($notice): ?><p class="verify ok"><?= h($notice) ?></p><?php endif; ?>

<div class="cols">
  <section>
    <div class="section-head">
      <h2>Custody timeline</h2>
      <?php if (!$locked): ?><a href="#log-handoff" class="mobile-jump">+ Log handoff</a><?php endif; ?>
    </div>
    <ol class="timeline">
    <?php foreach ($records as $r):
      $meta = cardano_metadata_payload($unit, $r);
      $explorerUrl = cardano_explorer_url($r['tx_hash'] ?? null, $r['cardano_network'] ?? CARDANO_NETWORK);
      $mnStatus = $r['midnight_status'] ?? 'pending';
      $cStatus  = $r['cardano_status'] ?? ($r['tx_hash'] ? 'submitted' : 'pending');
    ?>
      <li class="<?= ($r['temp_c'] < TEMP_MIN || $r['temp_c'] > TEMP_MAX) ? 'alert' : '' ?>" data-handoff-row="<?= (int)$r['id'] ?>">
        <div class="tl-top">
          <b><?= h(EVENTS[$r['event']] ?? $r['event']) ?></b>
          <span class="tl-badges">
            <span class="badge midnight">ZK: <?= h($mnStatus) ?></span>
            <span class="badge cardano">Cardano: <?= h($cStatus) ?></span>
          </span>
        </div>
        <span><?= h($r['from_org']) ?> → <?= h($r['to_org']) ?></span>
        <span><?= h($r['temp_c']) ?> °C · <?= h($r['created_at']) ?> UTC</span>
        <?php if ($r['note']): ?><span><?= h($r['note']) ?></span><?php endif; ?>
        <code title="<?= h($r['record_hash']) ?>">hash <?= h(substr($r['record_hash'],0,16)) ?>…</code>

        <div class="chain-box midnight">
          <div class="chain-box-head">
            <strong>Midnight ZK Privacy</strong>
            <span><?= !empty($r['zk_temp_ok']) ? 'Cold-chain 1.0–6.0 °C proven' : 'Cold-chain breach attested' ?></span>
          </div>
          <?php if (!empty($r['midnight_commitment'])): ?>
            <small>Commitment: <code title="<?= h($r['midnight_commitment']) ?>"><?= h(substr($r['midnight_commitment'],0,16)) ?>…</code> · Nullifier: <code title="<?= h($r['midnight_nullifier']) ?>"><?= h(substr((string)$r['midnight_nullifier'],0,16)) ?>…</code></small>
            <small>ZK Proof: <code title="<?= h($r['midnight_proof_hash']) ?>"><?= h(substr((string)$r['midnight_proof_hash'],0,16)) ?>…</code><?php if (!empty($r['midnight_tx_hash'])): ?> · Midnight Tx: <code><?= h(substr($r['midnight_tx_hash'],0,16)) ?>…</code><?php endif; ?></small>
          <?php else: ?>
            <small>No Midnight proof generated yet.</small>
          <?php endif; ?>
          <div class="chain-actions">
            <button type="button" class="btn-mini midnight" data-mn-prove="<?= (int)$r['id'] ?>">Prove on Midnight</button>
          </div>
        </div>

        <div class="chain-box cardano">
          <div class="chain-box-head">
            <strong>Cardano L1 Anchor</strong>
            <?php if (!empty($r['cardano_slot'])): ?><span>Slot <?= (int)$r['cardano_slot'] ?></span><?php endif; ?>
          </div>
          <?php if (!empty($r['tx_hash'])): ?>
            <small>
              <?= ($r['cardano_network'] ?? '') === 'demo' ? 'Simulated anchor' : 'On Cardano (' . h($r['cardano_network'] ?: CARDANO_NETWORK) . ')' ?>:
              <code title="<?= h($r['tx_hash']) ?>"><?= h(substr($r['tx_hash'],0,20)) ?>…</code>
              <?php if ($explorerUrl): ?>
                · <a href="<?= h($explorerUrl) ?>" target="_blank" rel="noopener">Cardanoscan ↗</a>
              <?php endif; ?>
            </small>
            <div class="chain-actions">
              <?php if (($r['cardano_network'] ?? '') !== 'demo'): ?>
                <button type="button" class="btn-mini" data-cardano-verify="<?= (int)$r['id'] ?>">Verify Tx</button>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <small>Not yet anchored on Cardano.</small>
            <div class="chain-actions">
              <button type="button" class="btn-mini" data-cardano-anchor="<?= (int)$r['id'] ?>" data-metadata="<?= h(json_encode($meta, JSON_UNESCAPED_SLASHES)) ?>">Anchor to Cardano</button>
            </div>
          <?php endif; ?>
        </div>

        <details class="meta-details">
          <summary>Cardano label <?= (int)CARDANO_METADATA_LABEL ?> metadata &amp; manual tx hash</summary>
          <pre><?= h(json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
          <?php if (empty($r['tx_hash'])): ?>
            <form method="post" class="inline-tx-form">
              <input type="hidden" name="form_action" value="manual_tx">
              <input type="hidden" name="handoff_id" value="<?= (int)$r['id'] ?>">
              <input type="text" name="tx_hash" placeholder="Paste 64-char Cardano tx hash" pattern="[A-Fa-f0-9]{64}" required>
              <select name="cardano_network">
                <?php foreach (['preprod','preview','mainnet'] as $netOpt): ?>
                  <option value="<?= $netOpt ?>" <?= CARDANO_NETWORK === $netOpt ? 'selected' : '' ?>><?= $netOpt ?></option>
                <?php endforeach; ?>
              </select>
              <button type="submit" class="btn-mini">Attach Tx</button>
            </form>
          <?php endif; ?>
        </details>
      </li>
    <?php endforeach; ?>
    </ol>
  </section>

  <aside id="log-handoff">
    <h2>Log a handoff</h2>
    <?php if ($locked): ?>
      <p class="hint">This unit is <?= h($unit['status']) ?> and can't receive new events.</p>
    <?php else: ?>
      <form method="post" class="card">
        <input type="hidden" name="form_action" value="handoff">
        <label>Event
          <select name="event"><?php foreach (EVENTS as $k=>$v): ?><option value="<?= h($k) ?>"><?= h($v) ?></option><?php endforeach; ?></select>
        </label>
        <label>Handed to
          <select name="to_org"><?php foreach ($orgs as $o): ?><option><?= h($o) ?></option><?php endforeach; ?></select>
        </label>
        <label>Temperature (°C)
          <input type="number" name="temp_c" step="0.1" inputmode="decimal" value="4.0" data-temp required>
        </label>
        <p class="hint" data-temp-hint></p>
        <label>Note <small>(shielded by Midnight, omitted from Cardano)</small>
          <input type="text" name="note" maxlength="200">
        </label>
        <button type="submit">Save handoff + ZK proof</button>
      </form>
    <?php endif; ?>
  </aside>
</div>
<?php page_foot();
