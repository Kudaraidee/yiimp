<?php
use yii\helpers\Html;
use yii\web\JqueryAsset;
$this->registerJsFile('/js/central-wallet.js?v=20261204-keystore1', ['depends'=>[JqueryAsset::class]]);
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
</style>
<section id="central-payouts" data-sender="<?= Html::encode(strtolower($wallet['address'])) ?>"
 data-mode="<?= $keystoreMode ? 'keystore' : 'browser' ?>"
 data-csrf-param="<?= Html::encode(Yii::$app->request->csrfParam) ?>"
 data-csrf-token="<?= Html::encode(Yii::$app->request->getCsrfToken()) ?>">
    <h2>Pay miners · USDT BEP-20</h2>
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
    <p id="payout-message" class="payout-message" role="status"></p>
    <div id="payout-preview" hidden>
        <p id="payout-details" class="payout-message"></p>
        <button type="button" id="payout-sign"><?= $keystoreMode ? 'Confirm and pay' : 'Confirm in wallet' ?></button>
    </div>
    <table>
        <thead><tr><th>ID / status</th><th>Recipient</th><th>USDT</th><th>Transaction / confirmations</th><th>Actions</th></tr></thead>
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
