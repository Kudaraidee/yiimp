(function () {
    'use strict';
    const root = document.getElementById('central-payouts');
    if (!root) return;
    const el = id => document.getElementById('payout-' + id);
    let prepared = null, busy = false, entries = [], stopped = false;
    let policyRevision = 0, policyDirty = false, policyLoaded = false;
    let batchRevision = 0, batchDirty = false, batchInstalled = false, batchReady = false;
    const keystoreMode = root.dataset.mode === 'keystore';
    let signerReady = !keystoreMode;
    const sender = root.dataset.sender.toLowerCase();
    const storageKey = id => 'yiimp-bsc-payout-' + id;
    const message = text => { el('message').textContent = text; };
    function remember(id, hash) { try { localStorage.setItem(storageKey(id), hash); } catch (_) { /* hash remains visible */ } }
    function savedHash(id) { try { return localStorage.getItem(storageKey(id)) || ''; } catch (_) { return ''; } }
    async function api(operation, values = {}) {
        const body = new URLSearchParams({...values, operation});
        body.set(root.dataset.csrfParam, root.dataset.csrfToken);
        const response = await fetch('/admin/central_payout', {
            method: 'POST', credentials: 'same-origin', body, headers: {'Accept':'application/json'}
        });
        let result;
        try { result = await response.json(); } catch (_) { throw new Error('Session or server unavailable. Reload and check the payout before trying again.'); }
        if (!response.ok || !result.ok) throw new Error(result.error || 'Payout request failed');
        return result.result;
    }
    function setBusy(value) {
        busy = value;
        el('prepare').disabled = value || !signerReady || entries.some(row => row.active_sender) || !el('account').value;
        el('connect').disabled = value;
        el('refresh').disabled = value;
        el('sign').disabled = value || !prepared;
        ['mode','minimum','interval','policy-save','plan'].forEach(id => {
            el(id).disabled = value || !policyLoaded;
        });
        ['batch-enabled','batch-size','batch-contract','batch-save'].forEach(id => { el(id).disabled = value || !batchInstalled; });
        el('batch-accounts').disabled = value || !batchReady;
        el('batch-select').disabled = value || !batchReady;
        el('batch-prepare').disabled = value || !batchReady || !signerReady || entries.some(row => row.active_sender) ||
            el('batch-accounts').selectedOptions.length < 2 || el('batch-accounts').selectedOptions.length > 50;
        root.querySelectorAll('[data-payout-action]').forEach(button => { button.disabled = value; });
    }
    async function run(task) {
        if (busy) return;
        setBusy(true);
        try { await task(); } catch (error) { message(error.message); }
        finally { setBusy(false); }
    }
    async function wallet() {
        if (!window.ethereum) throw new Error('Open this HTTPS page in a wallet browser or install an Ethereum-compatible browser wallet.');
        const accounts = await window.ethereum.request({method:'eth_accounts'});
        const chain = await window.ethereum.request({method:'eth_chainId'});
        if (BigInt(chain) !== 56n) throw new Error('Switch your wallet to BNB Smart Chain (chain 56).');
        if (!accounts.length || accounts[0].toLowerCase() !== sender) throw new Error('Select the central wallet address in your browser wallet.');
        el('connected').textContent = accounts[0] + ' · BSC 56';
        return accounts[0];
    }
    function button(label, task) {
        const result = document.createElement('button'); result.type = 'button'; result.textContent = label;
        result.dataset.payoutAction = '1'; result.addEventListener('click', () => run(task)); return result;
    }
    function cell(row, text, className = '') {
        const td = document.createElement('td'); td.textContent = text; td.className = className; row.append(td); return td;
    }
    function renderAutomation(data) {
        if (!data || !data.policy) return;
        const policy = data.policy;
        batchInstalled = !!(data.batch && data.batch.installed);
        batchReady = !!(data.batch && data.batch.ready);
        if (!batchDirty) {
            batchRevision = policy.revision;
            el('batch-enabled').checked = !!policy.batch_enabled;
            el('batch-size').value = policy.batch_size || 20;
            el('batch-contract').value = policy.batch_contract || '';
        }
        let batchText = data.batch && data.batch.error || 'Batch contract is not configured';
        if (batchReady) {
            const atoms = BigInt(data.batch.allowance_atoms || '0'), unit = 10n ** 18n;
            const amount = (atoms / unit).toString() + '.' + (atoms % unit).toString().padStart(18, '0').replace(/0+$/, '');
            batchText = 'Contract verified · approved allowance: ' + amount.replace(/\.$/, '') + ' USDT';
        }
        if (batchDirty && policy.revision !== batchRevision) batchText += '\nSettings changed in another session. Refresh before saving.';
        el('batch-status').textContent = batchText;
        policyLoaded = true;
        if (!policyDirty) {
            policyRevision = policy.revision;
            el('mode').value = policy.mode;
            el('minimum').value = policy.minimum_amount;
            el('interval').value = policy.interval_seconds / 60;
        }
        const checked = policy.last_checked_at ? new Date(policy.last_checked_at * 1000).toLocaleString() : 'Not checked yet';
        const states = {disabled:'Off',idle:'Waiting for eligible balances',waiting_approval:'Waiting for approval',
            waiting_manual:'Manual payout in progress',awaiting_confirmation:'Waiting for confirmation',
            submitted:'Waiting for confirmation',signed:'Submission result unknown',review:'Needs review',blocked:'Paused'};
        let status = (states[policy.last_state] || policy.last_state || 'Ready') + ' · ' + checked;
        if (policy.last_message) status += '\n' + policy.last_message;
        if (data.readiness && data.readiness.error) status += '\n' + data.readiness.error;
        if (policyDirty && policy.revision !== policyRevision) status += '\nSettings changed in another session. Refresh before saving.';
        el('automation-status').textContent = status;
        el('queue').replaceChildren();
        for (const account of data.eligible) {
            const row = document.createElement('tr');
            cell(row, '#' + account.id + ' · ' + account.username, 'payout-address');
            cell(row, account.amount); cell(row, account.minimum);
            cell(row, account.last_paid_at > 0 ? new Date(account.last_paid_at * 1000).toLocaleString() : 'Never');
            el('queue').append(row);
        }
        if (!data.eligible.length) {
            const row = document.createElement('tr'); const td = cell(row, 'No balances currently meet the payment rules');
            td.colSpan = 4; el('queue').append(row);
        }
    }
    function review(intent) {
        prepared = intent;
        el('details').textContent = '#' + intent.id + '\nFrom: ' + (intent.sender || sender) + '\nTo: ' + intent.recipient +
            '\nAmount: ' + intent.amount + ' USDT (BEP-20)\nEstimated maximum network fee: ' + intent.estimated_fee_bnb + ' BNB';
        if (intent.payout_kind === 'batch') el('details').textContent += '\n\nOne transaction · ' + intent.items.length + ' wallets:\n' +
            intent.items.map(item => '#' + item.account_id + ' · ' + item.recipient + ' · ' + item.amount + ' USDT').join('\n');
        el('preview').hidden = false; el('sign').disabled = false;
        message(keystoreMode ? 'Review the recipient and amount before confirming payment from the server keystore.' :
            'Review the recipient and amount, then confirm once in your wallet.');
    }
    function render(data) {
        entries = data.intents;
        renderAutomation(data.automation);
        if (prepared && !entries.some(row => String(row.id) === String(prepared.id) && ['prepared','signed'].includes(row.status))) {
            prepared = null; el('preview').hidden = true;
        }
        if (keystoreMode) {
            signerReady = data.signer && data.signer.mode === 'keystore' && data.signer.ready;
            el('connected').textContent = signerReady ? 'Server keystore configured · BSC 56' : (data.signer && data.signer.error) || 'Server keystore unavailable';
        }
        const selected = el('account').value;
        const selectedBatch = new Set([...el('batch-accounts').selectedOptions].map(option => option.value));
        el('batch-accounts').replaceChildren();
        el('account').replaceChildren();
        for (const account of data.accounts) {
            const option = document.createElement('option'); option.value = account.id;
            option.textContent = '#' + account.id + ' · ' + account.amount + ' USDT · ' + account.username;
            el('account').append(option);
            const batchOption = option.cloneNode(true); batchOption.selected = selectedBatch.has(batchOption.value);
            el('batch-accounts').append(batchOption);
        }
        if (!data.accounts.length) {
            const option = document.createElement('option'); option.value = ''; option.textContent = 'No eligible USDT balances'; el('account').append(option);
        }
        if ([...el('account').options].some(option => option.value === selected)) el('account').value = selected;
        el('account').disabled = false;
        el('history').replaceChildren();
        for (const item of entries) {
            const row = document.createElement('tr');
            cell(row, '#' + item.id + ' · ' + item.status + ' · ' + (item.origin === 'automatic' ? 'automatic' : 'manual'));
            const recipients = cell(row, item.recipient, 'payout-address'); cell(row, item.amount);
            if (item.payout_kind === 'batch') {
                recipients.replaceChildren(); const details = document.createElement('details'), summary = document.createElement('summary');
                summary.textContent = item.items.length + ' wallets · one transaction'; details.append(summary);
                for (const member of item.items) { const p = document.createElement('p'); p.textContent = member.recipient + ' · ' + member.amount + ' USDT'; details.append(p); }
                recipients.append(details);
            }
            const transaction = cell(row, '', 'payout-address');
            if (item.tx_hash) {
                const link = document.createElement('a'); link.href = 'https://bscscan.com/tx/' + item.tx_hash;
                link.textContent = item.tx_hash; link.target = '_blank'; link.rel = 'noopener noreferrer'; transaction.append(link);
            } else transaction.textContent = 'Not attached';
            transaction.append(document.createTextNode(' · ' + item.confirmations + '/12'));
            if (item.error_message) transaction.append(document.createTextNode(' · ' + item.error_message));
            const actions = cell(row, '');
            if (item.active_sender && item.tx_hash) actions.append(button('Check confirmation', async () => {
                const result = await api('check', {id:item.id}); message('#' + result.id + ': ' + result.status); await refresh();
            }));
            if (item.status === 'prepared') {
                if (keystoreMode && item.signing_mode === 'keystore') {
                    actions.append(button('Review payout', async () => review(item)));
                } else if (item.signing_mode !== 'keystore') {
                const hash = document.createElement('input'); hash.type = 'text'; hash.placeholder = '0x transaction hash';
                hash.setAttribute('aria-label', 'Transaction hash for payout ' + item.id); hash.value = savedHash(item.id); actions.append(hash);
                actions.append(button('Attach hash', async () => {
                    remember(item.id, hash.value.trim());
                    const result = await api('submit', {id:item.id,hash:hash.value});
                    message('#' + result.id + ': ' + result.status); await refresh();
                }));
                }
                actions.append(button('Cancel unsigned entry', async () => {
                    if (!window.confirm('Only continue if you have NEVER signed or sent this transaction. If signing is in progress, or you are unsure, keep this entry and recover its hash from your wallet. Cancel this unsigned entry?')) return;
                    await api('cancel', {id:item.id,never_sent:'1'});
                    if (prepared && String(prepared.id) === String(item.id)) { prepared = null; el('preview').hidden = true; }
                    message('Unsigned entry cancelled.'); await refresh();
                }));
            }
            if (keystoreMode && item.signing_mode === 'keystore' && item.status === 'signed') {
                actions.append(button('Review retry submission', async () => review(item)));
            }
            el('history').append(row);
        }
        setBusy(busy);
    }
    async function refresh() { render(await api('overview')); }
    ['batch-enabled','batch-size','batch-contract'].forEach(id => el(id).addEventListener('input', () => { batchDirty = true; }));
    el('batch-save').addEventListener('click', () => run(async () => {
        const size = Number(el('batch-size').value), enabled = el('batch-enabled').checked;
        if (!Number.isInteger(size) || size < 2 || size > 50) throw new Error('Choose 2 to 50 wallets per transaction.');
        if (enabled && !window.confirm('Group eligible automatic payouts into one transaction using this verified pool contract?')) return;
        await api('batch_save', {batch_enabled:enabled ? '1' : '0',batch_size:String(size),batch_contract:el('batch-contract').value.trim(),
            revision:String(batchRevision),confirm_batch:enabled ? 'USDT' : ''});
        batchDirty = false; message('Batch settings saved.'); await refresh();
    }));
    el('batch-accounts').addEventListener('change', () => setBusy(busy));
    el('batch-select').addEventListener('click', () => {
        [...el('batch-accounts').options].forEach((option, index) => { option.selected = index < 50; }); setBusy(busy);
    });
    el('batch-prepare').addEventListener('click', () => run(async () => {
        const ids = [...el('batch-accounts').selectedOptions].map(option => Number(option.value));
        if (ids.length < 2 || ids.length > 50) throw new Error('Choose 2 to 50 miners.');
        const intent = await api('prepare_batch', {account_ids:JSON.stringify(ids)}); review(intent); await refresh();
    }));
    ['mode','minimum','interval'].forEach(id => el(id).addEventListener('input', () => { policyDirty = true; }));
    el('policy-save').addEventListener('click', () => run(async () => {
        const mode = el('mode').value, minimum = el('minimum').value.trim(), minutes = Number(el('interval').value);
        if (!/^\d{1,16}(?:\.\d{1,8})?$/.test(minimum) || !Number.isInteger(minutes) || minutes < 1 || minutes > 10080) {
            throw new Error('Enter a USDT amount with up to 8 decimal places and whole minutes from 1 to 10080.');
        }
        if (mode === 'automatic' && !window.confirm('Enable automatic USDT payments from the central wallet when the saved minimums and interval are met? Eligible prepared automatic entries can also be sent.')) return;
        await api('automation_save', {mode,minimum_amount:minimum,interval_seconds:String(minutes * 60),
            revision:String(policyRevision),confirm_automatic:mode === 'automatic' ? 'USDT' : ''});
        policyDirty = false;
        message('Payout settings saved.'); await refresh();
    }));
    el('plan').addEventListener('click', () => run(async () => {
        renderAutomation(await api('automation_plan'));
        message('Queue refreshed. No payout was prepared or sent.');
    }));
    el('connect').addEventListener('click', () => run(async () => {
        if (!window.ethereum) throw new Error('Use an Ethereum-compatible browser wallet.');
        await window.ethereum.request({method:'eth_requestAccounts'});
        if (BigInt(await window.ethereum.request({method:'eth_chainId'})) !== 56n) {
            await window.ethereum.request({method:'wallet_switchEthereumChain',params:[{chainId:'0x38'}]});
        }
        await wallet(); message('Central wallet connected.');
    }));
    el('account').addEventListener('change', () => setBusy(busy));
    el('refresh').addEventListener('click', () => run(refresh));
    el('prepare').addEventListener('click', () => run(async () => {
        if (!keystoreMode) await wallet();
        review(await api('prepare', {account_id:el('account').value})); await refresh();
    }));
    el('sign').addEventListener('click', () => run(async () => {
        if (!prepared) return;
        const intent = prepared;
        if (keystoreMode) {
            if (!window.confirm('Pay ' + intent.amount + ' USDT on BNB Smart Chain?' +
                (intent.payout_kind === 'batch' ? '\nOne transaction for all ' + intent.items.length + ' wallets listed above.' : '') +
                '\nFrom: ' + (intent.sender || sender) + '\nTo: ' + intent.recipient +
                '\nEstimated maximum fee: ' + intent.estimated_fee_bnb + ' BNB')) return;
            prepared = null; el('sign').disabled = true; el('preview').hidden = true;
            message('Submitting the confirmed payout. Its signed transaction and hash will be saved before submission.');
            try {
                const result = await api('pay', {id:intent.id,confirm_recipient:intent.recipient,confirm_amount:intent.amount,
                    confirm_batch_digest:intent.manifest_sha256 || ''});
                message('#' + result.id + ': ' + result.status + (result.tx_hash ? '\nTransaction: ' + result.tx_hash : '') +
                    (result.error_message ? '\n' + result.error_message : ''));
            } catch (error) {
                message(error.message + '\nRefresh this entry to check its saved status before continuing.');
            }
            await refresh(); return;
        }
        await wallet();
        const nonce = await window.ethereum.request({method:'eth_getTransactionCount',params:[sender,'pending']});
        if (BigInt(nonce) !== BigInt(intent.transaction.nonce)) throw new Error('Wallet nonce changed. Do not send; review the prepared entry.');
        // Never offer a second broadcast after an ambiguous wallet/network failure.
        prepared = null; el('sign').disabled = true; el('preview').hidden = true;
        message('Confirm in your wallet. Do not close this page.');
        let hash;
        try { hash = await window.ethereum.request({method:'eth_sendTransaction',params:[intent.transaction]}); }
        catch (error) {
            await refresh();
            throw new Error(error.code === 4001 ? 'Wallet request rejected. Cancel the unsigned entry if it was never sent.' :
                'Wallet result unknown. Do not send again. Recover the transaction hash from wallet activity and attach it to entry #' + intent.id + '.');
        }
        remember(intent.id, hash);
        message('Transaction sent: ' + hash + '\nWaiting for verification; keep this hash.');
        // A failed POST leaves the journal reserved; the saved hash can be attached after reload.
        try { await api('submit', {id:intent.id,hash}); }
        catch (error) { message('Transaction: ' + hash + '\nAttach this hash to entry #' + intent.id + '. ' + error.message); }
        await refresh();
    }));
    if (window.ethereum && window.ethereum.on) {
        const changed = () => { el('connected').textContent = 'Wallet changed — reconnect before continuing'; };
        window.ethereum.on('accountsChanged', changed); window.ethereum.on('chainChanged', changed);
    }
    async function poll() {
        if (stopped) return;
        if (!busy) await run(async () => {
            for (const item of entries.filter(row => ['signed','submitted'].includes(row.status))) await api('check', {id:item.id});
            await refresh();
        });
        setTimeout(poll, 15000);
    }
    window.addEventListener('pagehide', () => { stopped = true; });
    run(refresh).then(() => setTimeout(poll, 15000));
})();
