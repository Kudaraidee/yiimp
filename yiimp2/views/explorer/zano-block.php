<?php
// Shared native block view for Yii1 and Yii2. Values come from Zano, not
// Bitcoin fields such as bits, merkle roots or a synthetic coinbase tx.
$zanoEscape = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$zanoRpcClass = class_exists('Yii', false) && is_a($this, 'yii\web\View')
    ? \app\components\rpc\WalletRPC::class : 'WalletRPC';
$zanoRemote = new $zanoRpcClass($coin);
$zanoBlock = $zanoRemote->getblock($hash);
if (!$zanoBlock) {
    echo '<p>' . $zanoEscape($zanoRemote->error ?: 'Zano block is unavailable') . '</p>';
    return;
}
$zanoDetails = $zanoRemote->getzanoblockdetails($hash);
$zanoFields = ['Height'=>$zanoBlock['height'], 'Hash'=>$zanoBlock['hash'],
    'Time'=>gmdate('Y-m-d H:i:s', $zanoBlock['time']) . ' UTC',
    'Confirmations'=>$zanoBlock['confirmations'], 'Difficulty'=>$zanoBlock['difficulty'],
    'Reward'=>number_format($zanoBlock['reward'], 12, '.', '') . ' ZANO',
    'Previous hash'=>$zanoBlock['previousblockhash']];
?>
<div class="main-left-box">
    <h2><?= $zanoEscape($coin->name) ?> block</h2>
    <table class="dataGrid2">
        <?php foreach ($zanoFields as $zanoLabel=>$zanoValue): ?>
        <tr><th><?= $zanoEscape($zanoLabel) ?></th><td style="overflow-wrap:anywhere"><?= $zanoEscape($zanoValue) ?></td></tr>
        <?php endforeach ?>
    </table>
    <?php if (is_array($zanoDetails)): ?>
    <details><summary>Native block details</summary><pre style="overflow:auto"><?= $zanoEscape(json_encode($zanoDetails, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre></details>
    <?php endif ?>
</div>
