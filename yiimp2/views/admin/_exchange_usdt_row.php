<?php
use yii\helpers\Html;

$snapshots = (new \app\services\ExchangeBalanceService())->usdtForExchanges(array_map(static fn($market)=>(string)$market->name,$markets));
$available = $locked = '0'; $known = 0; $stale = false;
$format = static fn(string $value)=>bcadd($value,'0',8);
$cell = static function (?array $balance, string $title) use ($isLegacy,$isTailwind,$format): string {
    $class = $isLegacy ? '' : ($isTailwind ? 'px-3 py-1.5 text-right font-mono tabular-nums text-gray-600 dark:text-gray-300' : 'text-end small font-monospace');
    $text = $balance === null ? '—' : Html::encode($format($balance['total'])) . ' USDT';
    if (!empty($balance['stale'])) $text .= ' <small style="color:#b7791f">stale</small>';
    return Html::tag('td',$text,['class'=>$class,'style'=>$isLegacy ? 'text-align:right' : null,'title'=>$title]);
};
?>
<tr id="exchange-usdt-balances">
    <td class="<?= $isLegacy ? '' : ($isTailwind ? 'px-3 py-1.5 font-medium text-gray-700 dark:text-gray-300' : 'small fw-bold') ?>"
        title="Native USDT held on each exchange; available plus locked funds. Reported separately from the BTC-equivalent rows above.">USDT balance</td>
    <?php foreach ($markets as $market):
        $balance = $snapshots[$market->name] ?? null;
        $title = 'USDT balance has not been reported';
        if ($balance !== null) {
            ++$known; $available = bcadd($available,$balance['available'],18); $locked = bcadd($locked,$balance['locked'],18);
            $stale = $stale || $balance['stale'];
            $title = 'Available: '.$format($balance['available']).' USDT; locked: '.$format($balance['locked'])
                .' USDT; updated: '.gmdate('Y-m-d H:i:s',$balance['updated_at']).' UTC';
        }
        echo $cell($balance,$title);
    endforeach;
    $total = $known ? ['total'=>bcadd($available,$locked,18),'stale'=>$stale] : null;
    echo $cell($total,'Sum of reported USDT balances. '.$known.'/'.count($markets).' exchanges reported; available: '
        .$format($available).' USDT; locked: '.$format($locked).' USDT'); ?>
</tr>
