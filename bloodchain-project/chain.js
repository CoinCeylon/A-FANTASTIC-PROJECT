// Cardano CIP-30 + Midnight Lace DApp connector & API actions.
(() => {
  const strip = document.getElementById('wallet-status-strip');
  const btnCardano = document.getElementById('btn-connect-cardano');
  const btnMidnight = document.getElementById('btn-connect-midnight');
  const body = document.body;

  const state = {
    cardanoWalletName: null,
    cardanoApi: null,
    cardanoNetId: null,
    midnightApi: null,
    midnightState: null,
  };

  function showNotice(msg, isError = false) {
    if (!strip) return;
    strip.hidden = false;
    strip.textContent = msg;
    strip.classList.toggle('error', isError);
  }

  function toHex(str) {
    return Array.from(new TextEncoder().encode(str))
      .map(b => b.toString(16).padStart(2, '0'))
      .join('');
  }

  async function postChain(payload) {
    const res = await fetch('api_chain.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
    const data = await res.json();
    if (!res.ok || !data.ok) {
      throw new Error(data.error || 'Chain API request failed');
    }
    return data;
  }

  function discoverCardanoWallets() {
    if (!window.cardano || typeof window.cardano !== 'object') return [];
    const preferred = ['lace', 'eternl', 'vespr', 'nami', 'flint', 'typhon', 'yoroi', 'gerowallet'];
    const found = [];
    for (const key of Object.keys(window.cardano)) {
      const w = window.cardano[key];
      if (w && typeof w.enable === 'function' && w.name) {
        found.push({ key, wallet: w });
      }
    }
    found.sort((a, b) => {
      const ia = preferred.indexOf(a.key);
      const ib = preferred.indexOf(b.key);
      return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
    });
    return found;
  }

  async function connectCardano() {
    const wallets = discoverCardanoWallets();
    if (!wallets.length) {
      showNotice('No Cardano CIP-30 wallet extension detected (Lace, Eternl, Nami, Vespr). Using server/demo fallback.', true);
      return;
    }
    let chosen = wallets[0];
    if (wallets.length > 1) {
      const names = wallets.map((w, i) => `${i + 1}: ${w.wallet.name}`).join('\n');
      const pick = prompt(`Select Cardano wallet:\n${names}`, '1');
      if (pick === null) return;
      const idx = parseInt(pick, 10) - 1;
      if (wallets[idx]) chosen = wallets[idx];
    }
    try {
      const api = await chosen.wallet.enable();
      const netId = typeof api.getNetworkId === 'function' ? await api.getNetworkId() : null;
      state.cardanoWalletName = chosen.wallet.name;
      state.cardanoApi = api;
      state.cardanoNetId = netId;
      const netLabel = netId === 1 ? 'Mainnet' : (netId === 0 ? 'Testnet' : body.dataset.cardanoNetwork || 'Connected');
      if (btnCardano) btnCardano.textContent = `${chosen.wallet.name} (${netLabel})`;
      showNotice(`Connected Cardano wallet: ${chosen.wallet.name} (${netLabel}).`);
    } catch (err) {
      showNotice(`Cardano wallet connection cancelled: ${err.message || err}`, true);
    }
  }

  async function connectMidnight() {
    const mn = window.midnight && window.midnight.mnLace;
    if (!mn || typeof mn.enable !== 'function') {
      showNotice('Midnight Lace wallet extension not detected. Midnight ZK proofs will use Proof Server / local deterministic mode.', true);
      return;
    }
    try {
      const api = await mn.enable();
      state.midnightApi = api;
      if (typeof api.state === 'function') {
        state.midnightState = await api.state();
      }
      if (btnMidnight) btnMidnight.textContent = 'Midnight Lace (Connected)';
      const addr = state.midnightState?.address ? ` · ${state.midnightState.address.slice(0, 14)}…` : '';
      showNotice(`Connected Midnight Lace DApp Connector${addr}.`);
    } catch (err) {
      showNotice(`Midnight wallet connection cancelled: ${err.message || err}`, true);
    }
  }

  if (btnCardano) btnCardano.addEventListener('click', connectCardano);
  if (btnMidnight) btnMidnight.addEventListener('click', connectMidnight);

  // Midnight Prove button per handoff
  document.querySelectorAll('[data-mn-prove]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const id = parseInt(btn.dataset.mnProve, 10);
      btn.disabled = true;
      try {
        const res = await postChain({ action: 'midnight_prove', handoff_id: id });
        showNotice(`Midnight ZK proof updated (${res.midnight.status}): ${res.midnight.proof_hash.slice(0, 16)}…`);
        location.reload();
      } catch (err) {
        showNotice(err.message, true);
        btn.disabled = false;
      }
    });
  });

  // Cardano Anchor button per handoff
  document.querySelectorAll('[data-cardano-anchor]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const id = parseInt(btn.dataset.cardanoAnchor, 10);
      const metadataStr = btn.dataset.metadata || '{}';
      btn.disabled = true;

      try {
        let txHash = null;
        let network = body.dataset.cardanoNetwork || 'preprod';

        if (state.cardanoApi) {
          // Sign canonical metadata payload with CIP-8 if supported, then allow live tx hash or demo anchor.
          if (typeof state.cardanoApi.getChangeAddress === 'function' && typeof state.cardanoApi.signData === 'function') {
            const addr = await state.cardanoApi.getChangeAddress();
            await state.cardanoApi.signData(addr, toHex(metadataStr));
          }
          const entered = prompt(
            `Cardano metadata signed with ${state.cardanoWalletName}.\n` +
            'Paste a submitted 64-char Cardano tx hash to record & verify on-chain, or leave empty to save a Demo simulation anchor:',
            ''
          );
          if (entered === null) {
            btn.disabled = false;
            return;
          }
          txHash = entered.trim() || null;
          if (!txHash) network = 'demo';
        }

        const res = await postChain({
          action: 'cardano_anchor',
          handoff_id: id,
          tx_hash: txHash,
          network,
          mode: 'auto',
        });
        showNotice(`Cardano anchor saved (${res.status}): ${res.tx_hash.slice(0, 18)}…`);
        location.reload();
      } catch (err) {
        showNotice(err.message, true);
        btn.disabled = false;
      }
    });
  });

  // Verify Cardano Tx button
  document.querySelectorAll('[data-cardano-verify]').forEach(btn => {
    btn.addEventListener('click', async () => {
      const id = parseInt(btn.dataset.cardanoVerify, 10);
      btn.disabled = true;
      try {
        const res = await postChain({ action: 'cardano_verify', handoff_id: id });
        if (res.verified) {
          showNotice(`Verified on Cardano via ${res.source} (slot ${res.slot ?? '—'}).`);
          location.reload();
        } else {
          showNotice(res.error || 'Transaction not yet confirmed on Cardano.', true);
          btn.disabled = false;
        }
      } catch (err) {
        showNotice(err.message, true);
        btn.disabled = false;
      }
    });
  });

  // Batch anchor all pending events on a unit
  const anchorAllBtn = document.getElementById('btn-anchor-all');
  if (anchorAllBtn) {
    anchorAllBtn.addEventListener('click', async () => {
      const unitCode = anchorAllBtn.dataset.unitCode;
      anchorAllBtn.disabled = true;
      try {
        const res = await postChain({
          action: 'cardano_anchor_all',
          unit_code: unitCode,
          network: body.dataset.cardanoNetwork || 'preprod',
          mode: 'auto',
        });
        showNotice(`Anchored ${res.anchored_count} pending event(s) to Cardano.`);
        location.reload();
      } catch (err) {
        showNotice(err.message, true);
        anchorAllBtn.disabled = false;
      }
    });
  }
})();
