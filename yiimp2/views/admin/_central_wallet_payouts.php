<?php
use yii\helpers\Html;
use yii\web\JqueryAsset;
$this->registerJsFile('/js/central-wallet.js?v=20261215-batch1', ['depends'=>[JqueryAsset::class]]);
$keystoreMode = (new \app\components\rpc\CentralKeystoreSigner())->mode() === 'keystore';
?>
<style>
#central-payouts { margin:20px 0; padding:18px; border:1px solid #d8e2ef; border-radius:8px; overflow:auto; }
#central-payouts h2 { font-size:18px; font-weight:700; margin:0 0 12px; }
#central-payouts button,#central-payouts input,#central-payouts select { padding:7px 10px; margin:4px; border:1px solid #94a3b8; border-radius:4px; color:#1e293b; background:#fff; }
#central-payouts button { cursor:pointer; }
#central-payouts button:disabled { opacity:.5; cursor:default; }
#central-payouts table { width:100%; border-collapse:collapse; margin-top:14px; }
#central-payouts th,#central-payouts td { text-align:left; padding:8px; border-bottom:1px solid #94a3b8; overflow-wrap:anywhere; }
#central-payouts .payout-address { font-family:monospace; font-size:12px; }
#central-payouts .payout-message { margin:12px 0; white-space:pre-wrap; overflow-wrap:anywhere; }
#central-payouts #payout-preview { padding:12px; border:1px solid #94a3b8; margin:12px 0; }
#central-payouts .payout-policy { padding:14px; background:#f8fafc; border:1px solid #d8e2ef; border-radius:6px; margin-bottom:20px; }
#central-payouts .payout-policy label { display:inline-flex; flex-direction:column; max-width:100%; margin:4px 12px 4px 0; font-size:13px; }
#central-payouts .payout-policy input,#central-payouts .payout-policy select { box-sizing:border-box; max-width:100%; margin:4px 0; }
#central-payouts h3 { font-size:16px; margin:12px 0; }
#central-payouts .payout-small { font-size:12px; color:#64748b; }
#central-payouts #payout-batch-accounts { display:block; width:100%; max-width:100%; min-height:110px; }
#central-payouts #payout-preview { max-height:480px; overflow:auto; }
</style>
<section id="central-payouts" data-sender="<?= Html::encode(strtolower($wallet['address'])) ?>"
 data-mode="<?= $keystoreMode ? 'keystore' : 'browser' ?>"
 data-csrf-param="<?= Html::encode(Yii::$app->request->csrfParam) ?>"
 data-csrf-token="<?= Html::encode(Yii::$app->request->getCsrfToken()) ?>">
    <h2>Pay miners · USDT BEP-20</h2>
    <div class="payout-policy">
        <h3>Automatic payouts</h3>
        <label>Mode
            <select id="payout-mode" disabled>
                <option value="off">Off · manual payouts only</option>
                <option value="prepare">Prepare for administrator approval</option>
                <option value="automatic">Send automatically</option>
            </select>
        </label>
        <label>Minimum USDT
            <input id="payout-minimum" type="text" inputmode="decimal" autocomplete="off" disabled>
        </label>
        <label>Minimum minutes between payments to each miner
            <input id="payout-interval" type="number" min="1" max="10080" step="1" disabled>
        </label>
        <button type="button" id="payout-policy-save" disabled>Save payout settings</button>
        <button type="button" id="payout-plan" disabled>Preview queue</button>
        <p id="payout-automation-status" class="payout-message" role="status">Loading payout settings…</p>
        <p class="payout-small">The queue is checked every minute. Miner and coin minimums still apply.
            Prepared entries reserve the wallet until approved or cancelled. Switching off stops new automatic payments;
            transactions already sent continue to confirmation.</p>
        <h3>Group payments · one transaction</h3>
        <label><span><input id="payout-batch-enabled" type="checkbox" disabled> Group automatic payments</span></label>
        <label>Maximum wallets per automatic transaction
            <input id="payout-batch-size" type="number" min="2" max="50" step="1" value="20" disabled>
        </label>
        <label>Verified pool batch contract
            <input id="payout-batch-contract" type="text" placeholder="0x…" autocomplete="off" disabled>
        </label>
        <button type="button" id="payout-batch-save" disabled>Save batch settings</button>
        <p id="payout-batch-status" class="payout-message" role="status">Checking batch support…</p>
        <p class="payout-small">The pool contract requires one-time deployment and a separately approved USDT allowance.
            Each payment batch then uses one transaction and one network fee. With only one eligible miner,
            the regular single payment is used. All recipients must be verified before any batch balance is deducted.</p>
        <h3>Eligible queue</h3>
        <p class="payout-small">Next eligible miners, up to 200. A single payout is processed at a time.</p>
        <table><thead><tr><th>Miner</th><th>Available USDT</th><th>Minimum USDT</th><th>Last paid</th></tr></thead>
            <tbody id="payout-queue"></tbody></table>
    </div>
    <h3>Manual payout</h3>
    <p class="payout-small">Manual payouts remain available in every mode. Review the full available balance before confirming;
        automatic minimums and intervals do not prevent a manual payment.</p>
    <?php if ($keystoreMode): ?>
    <p>Select a miner, review the recipient and amount, then choose <b>Confirm and pay</b>.
        The server signs using the existing encrypted keystore. No browser wallet is required.
        BNB network fees are paid by the central wallet; no USDT fee is deducted.</p>
    <?php else: ?>
    <p>Select a miner, review the full available balance, then confirm in your browser wallet.
        Connect the central address shown above on BNB Smart Chain (56). You need access to that wallet.
        BNB network fees are paid by the central wallet; no USDT fee is deducted.</p>
    <?php endif ?>
    <p>Balances are deducted after 12 on-chain confirmations. An unfinished payout reserves the wallet;
        recover its transaction hash before starting another payment.</p>
    <button type="button" id="payout-connect" <?= $keystoreMode ? 'hidden' : '' ?>>Connect wallet</button>
    <span id="payout-connected" class="payout-address"></span>
    <div>
        <label for="payout-account">Miner</label>
        <select id="payout-account" disabled><option>Loading accounts…</option></select>
        <button type="button" id="payout-prepare" disabled>Prepare payout</button>
        <button type="button" id="payout-refresh">Refresh payouts</button>
    </div>
    <div>
        <h3>Manual group payment</h3>
        <label for="payout-batch-accounts">Select 2–50 miners · their full available balances</label>
        <select id="payout-batch-accounts" multiple size="5" disabled></select>
        <button type="button" id="payout-batch-select" disabled>Select up to 50 miners</button>
        <button type="button" id="payout-batch-prepare" disabled>Review group payment</button>
    </div>
    <p id="payout-message" class="payout-message" role="status"></p>
    <div id="payout-preview" hidden>
        <p id="payout-details" class="payout-message"></p>
        <button type="button" id="payout-sign"><?= $keystoreMode ? 'Confirm and pay' : 'Confirm in wallet' ?></button>
    </div>
    <table>
        <thead><tr><th>ID / status / source</th><th>Recipient</th><th>USDT</th><th>Transaction / confirmations</th><th>Actions</th></tr></thead>
        <tbody id="payout-history"></tbody>
    </table>
    <?php if ($keystoreMode): ?>
    <p>The signed transaction and hash are saved before submission. If submission is interrupted,
        check confirmation or retry the saved transaction from its existing entry.</p>
    <?php else: ?>
    <p>If you reload while signing, do not send again. Attach the hash from your wallet's activity.
        Only cancel a prepared entry if you have never signed or sent that transaction.</p>
    <?php endif ?>
</section>
