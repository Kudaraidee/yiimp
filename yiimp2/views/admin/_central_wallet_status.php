<?php
use yii\helpers\Html;

$state = $wallet['online'] ? 'Connected' : ($wallet['stale'] ? 'Last known balance' : 'Unavailable');
$stateClass = $wallet['online'] ? '' : ($wallet['stale'] ? 'warning' : 'offline');
$validAddress = preg_match('/^0x[0-9a-f]{40}$/iD', $wallet['address']);
?>
<section id="central-wallet-status" class="central-panel">
    <div class="central-heading">
        <h2>USDT central wallet</h2>
        <span class="central-badge <?= $stateClass ?>"><?= Html::encode($state) ?></span>
        <span class="central-actions">
            <?= Html::a('Refresh', ['/admin/central_wallet']) ?>
            <?= Html::a('Coin wallets', ['/admin/coinwallets']) ?>
        </span>
    </div>
    <div class="central-label">Central address · BNB Smart Chain (BEP-20)</div>
    <div class="central-address">
        <?php if ($validAddress): ?>
            <?= Html::a(Html::encode($wallet['address']), 'https://bscscan.com/address/' . $wallet['address'], ['target'=>'_blank','rel'=>'noopener noreferrer']) ?>
        <?php else: ?>
            Not configured
        <?php endif ?>
    </div>
    <?php if ($wallet['error']): ?>
    <p class="central-error" role="status"><?= Html::encode($wallet['error']) ?></p>
    <?php endif ?>
    <div class="central-balances">
        <div class="central-balance">
            <div class="central-label">USDT balance</div>
            <div class="central-amount"><?= Html::encode($wallet['usdt_balance'] ?? '—') ?> <small>USDT</small></div>
        </div>
        <div class="central-balance">
            <div class="central-label">BNB balance · network fees</div>
            <div class="central-amount"><?= Html::encode($wallet['bnb_balance'] ?? '—') ?> <small>BNB</small></div>
        </div>
    </div>
    <div class="central-meta">
        <span>Chain ID <b><?= (int) $wallet['chain_id'] ?></b></span>
        <?php if ($wallet['block'] !== null): ?><span>Block <b><?= (int) $wallet['block'] ?></b></span><?php endif ?>
        <span>Last checked <b><?= $wallet['checked_at'] ? Html::encode(gmdate('Y-m-d H:i:s', $wallet['checked_at'])) . ' UTC' : '—' ?></b></span>
        <span><?= Html::a('USDT contract', 'https://bscscan.com/token/' . $wallet['token_contract'], ['target'=>'_blank','rel'=>'noopener noreferrer']) ?></span>
    </div>
    <p class="central-label" style="margin-top:16px;margin-bottom:0">Balances are monitored here. Confirm transfers in your wallet.</p>
</section>
