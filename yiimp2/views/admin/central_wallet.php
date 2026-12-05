<?php
use yii\helpers\Html;

$this->title = 'Central Wallet';
echo Yii::$app->ViewUtils->getAdminMiningToolbar('Central Wallet', 'USDT · BNB Smart Chain', 'BEP-20', 'refresh · 60s');
?>
<style>
#central-wallet { color:#334155; margin:14px 0; }
#central-wallet .central-panel { background:#fff; border:1px solid #d8e2ef; border-radius:8px; padding:18px; }
#central-wallet .central-heading { display:flex; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:16px; }
#central-wallet h2 { margin:0; font-size:18px; font-weight:700; }
#central-wallet .central-badge { padding:4px 9px; border-radius:20px; font-size:12px; background:#e8f7ee; color:#187d46; }
#central-wallet .central-badge.warning { background:#fff4dc; color:#895b00; }
#central-wallet .central-badge.offline { background:#fdecec; color:#a62d2d; }
#central-wallet .central-actions { margin-left:auto; display:flex; gap:14px; }
#central-wallet .central-address { overflow-wrap:anywhere; font-family:monospace; font-size:14px; }
#central-wallet .central-balances { display:grid; grid-template-columns:repeat(auto-fit,minmax(180px,1fr)); gap:14px; margin:18px 0; }
#central-wallet .central-balance { background:#f8fafc; border:1px solid #e8eef6; border-radius:7px; padding:16px; }
#central-wallet .central-label { color:#64748b; font-size:12px; margin-bottom:8px; }
#central-wallet .central-amount { font-size:25px; font-weight:700; overflow-wrap:anywhere; }
#central-wallet .central-meta { display:flex; flex-wrap:wrap; gap:10px 24px; font-size:12px; color:#64748b; }
#central-wallet .central-error { margin:14px 0; color:#a62d2d; }
.dark #central-wallet { color:#e2e8f0; }
.dark #central-wallet .central-panel { background:#1f2937; border-color:#374151; }
.dark #central-wallet .central-balance { background:#111827; border-color:#374151; }
.dark #central-wallet .central-label,.dark #central-wallet .central-meta { color:#94a3b8; }
</style>
<div id="central-wallet">
    <?= $this->render('_central_wallet_status', ['wallet'=>$wallet]) ?>
    <p id="central-refresh-error" class="central-error" role="status" hidden>Could not refresh. Reload the page to check your session and connection.</p>
</div>
<?= $this->render('_central_wallet_payouts', ['wallet'=>$wallet]) ?>
<?php
$this->registerJs(<<<'JS'
function refreshCentralWallet() {
    $.get('/admin/central_wallet', function (html) {
        var view = $('<div>').append($.parseHTML(html, document, false)).find('#central-wallet-status');
        if (view.length !== 1) { $('#central-refresh-error').prop('hidden', false); return; }
        $('#central-wallet-status').replaceWith(view);
        $('#central-refresh-error').prop('hidden', true);
    }).fail(function () {
        $('#central-refresh-error').prop('hidden', false);
    }).always(function () { setTimeout(refreshCentralWallet, 60000); });
}
setTimeout(refreshCentralWallet, 60000);
JS);
?>
