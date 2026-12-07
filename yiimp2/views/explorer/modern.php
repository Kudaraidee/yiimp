<?php
/** Original Yii2 implementation; explorer layout inspired by team-exor/eiquidus. */
use yii\helpers\Html;
use yii\helpers\Url;
use app\services\ExplorerDataService;

$this->title = $coin->symbol . ' Explorer';
$this->params['hidePageTitle'] = true;
$this->registerCssFile(Yii::getAlias('@web/css/explorer.css?v=1'));
$e = static fn($value) => Html::encode((string) $value);
$url = static fn(array $params = []) => $coin->getExplorerUrl($params);
$short = static fn($hash) => strlen((string) $hash) > 26 ? substr($hash, 0, 14) . '…' . substr($hash, -10) : $hash;
$number = static function ($value, string $suffix = '') {
    if (!is_numeric($value) || (float) $value < 0) return '—';
    if ((float) $value === 0.0) return '0' . $suffix;
    $v = (float) $value;
    foreach ([1e18 => 'E', 1e15 => 'P', 1e12 => 'T', 1e9 => 'G', 1e6 => 'M', 1e3 => 'k'] as $scale => $unit) {
        if ($v >= $scale) return number_format($v / $scale, 2) . ' ' . $unit . $suffix;
    }
    return number_format($v, 2) . $suffix;
};
$size = static fn($value) => $value === null ? '—' : ((int) $value >= 1024 ? number_format((float) $value / 1024, 2) . ' KiB' : (int) $value . ' B');
$date = static fn($value) => (int) $value > 0 ? gmdate('Y-m-d H:i:s', (int) $value) . ' UTC' : '—';
$copy = static fn($value) => Html::button('Copy', ['type' => 'button', 'class' => 'ex-copy', 'data-ex-copy' => (string) $value, 'aria-label' => 'Copy ' . $value]);
$summary = $data['summary'];
$tip = $summary['height'] ?? null;
$kind = $data['kind'];
$syncing = $summary && $summary['target'] !== null && $tip !== null && $summary['target'] > $tip;
$state = !$summary || !$summary['online'] ? 'Node unavailable' : ($syncing ? 'Synchronizing' : 'Node online');
$stateClass = !$summary || !$summary['online'] || $syncing ? 'ex-warning' : 'ex-online';
$details = static function (array $rows) use ($e) {
    echo '<dl class="ex-details">';
    foreach ($rows as $label => $value) {
        if ($value === null || $value === '') continue;
        echo '<div><dt>' . $e($label) . '</dt><dd>' . $e($value) . '</dd></div>';
    }
    echo '</dl>';
};
?>
<div class="explorer-modern">
    <nav class="ex-breadcrumb" aria-label="Explorer breadcrumb">
        <a href="<?= $e(Url::to(['/explorer'])) ?>">Explorers</a><span>/</span>
        <a href="<?= $e($url()) ?>"><?= $e($coin->symbol) ?></a>
        <?php if ($kind !== 'overview'): ?><span>/</span><span><?= $e(ucfirst($kind)) ?></span><?php endif ?>
    </nav>

    <header class="ex-hero">
        <div class="ex-identity">
            <span class="ex-coin-icon">
                <?php if ($coin->image): ?><?= Html::img($coin->image, ['alt' => '', 'width' => 48, 'height' => 48]) ?>
                <?php else: ?><?= $e(substr($coin->symbol, 0, 3)) ?><?php endif ?>
            </span>
            <div><span class="ex-eyebrow">Blockchain explorer</span><h1><?= $e($coin->name) ?> <small><?= $e($coin->symbol) ?></small></h1></div>
        </div>
        <div class="ex-state <?= $stateClass ?>"><i></i><?= $e($state) ?></div>
    </header>

    <form class="ex-search" action="<?= $e($url()) ?>" method="get" role="search">
        <input type="hidden" name="id" value="<?= (int) $coin->id ?>">
        <label for="explorer-search">Search <?= $e($coin->symbol) ?></label>
        <div><input id="explorer-search" name="q" type="search" maxlength="128" placeholder="Block height, block hash or transaction ID" required autocomplete="off"><button type="submit">Search</button></div>
        <small>Search within this blockchain. All times are shown in UTC.</small>
    </form>

    <nav class="ex-tabs" aria-label="Explorer navigation">
        <a href="<?= $e($url()) ?>"<?= $kind === 'overview' ? ' class="active" aria-current="page"' : '' ?>>Overview</a>
        <?php if ($kind !== 'overview'): ?><span class="active" aria-current="page"><?= $e(ucfirst($kind)) ?></span><?php endif ?>
        <a href="<?= $e(Url::to(['/explorer/peers', 'id' => $coin->id])) ?>" target="_blank" rel="noopener">Network peers ↗</a>
        <span class="ex-algo"><?= $e($coin->algo) ?></span>
    </nav>

    <?php if ($summary): ?>
    <section class="ex-stats" aria-label="Network summary">
        <div><span>Block height</span><strong><?= $tip === null ? '—' : number_format($tip) ?></strong><small><?= $syncing ? 'Target ' . number_format($summary['target']) : 'Latest height reported by node' ?></small></div>
        <div><span>Network hashrate</span><strong><?= $e($number($summary['hashrate'], 'H/s')) ?></strong><small><?= $e($coin->algo) ?></small></div>
        <div><span>Difficulty</span><strong title="<?= $e($summary['difficulty']) ?>"><?= $e($number($summary['difficulty'])) ?></strong><small>Network difficulty</small></div>
        <div><span>Connected peers</span><strong><?= $summary['connections'] === null ? '—' : number_format((int) $summary['connections']) ?></strong><small>Node connections</small></div>
    </section>
    <?php endif ?>

    <?php if ($syncing): ?>
    <div class="ex-notice" role="status">This node is synchronizing. Browse the blocks already downloaded; newer blocks will appear as synchronization continues.
        <progress value="<?= $tip + 1 ?>" max="<?= $summary['target'] + 1 ?>" aria-label="Blockchain synchronization"></progress>
    </div>
    <?php endif ?>

    <?php if ($data['message']): ?>
    <section class="ex-panel ex-empty" role="status"><h2><?= $e($data['message']) ?></h2><p><a href="<?= $e($url()) ?>">Return to <?= $e($coin->symbol) ?> overview</a></p>
        <?php if ($coin->no_explorer && filter_var($coin->link_explorer, FILTER_VALIDATE_URL) && in_array(strtolower((string) parse_url($coin->link_explorer, PHP_URL_SCHEME)), ['http', 'https'], true)): ?>
        <p><?= Html::a('Open external explorer ↗', $coin->link_explorer, ['target' => '_blank', 'rel' => 'noopener noreferrer']) ?></p>
        <?php endif ?>
    </section>

    <?php elseif ($kind === 'overview'): ?>
    <?php
    $blocks = $data['blocks'];
    $maxTransactions = max(1, ...array_column($blocks, 'tx_count'));
    $recent = [];
    foreach ($blocks as $block) {
        foreach ($block['txids'] as $id) {
            $recent[] = ['hash' => $id, 'height' => $block['height'], 'time' => $block['time'], 'blockhash' => $block['hash']];
            if (count($recent) >= 8) break 2;
        }
    }
    ?>
    <section class="ex-panel ex-activity">
        <div class="ex-panel-head"><div><h2>Block activity</h2><p>Transactions per block · <?= count($blocks) ?> recent blocks</p></div><span class="ex-tag"><?= $e($coin->symbol) ?></span></div>
        <div class="ex-bars" role="img" aria-label="Transaction counts in recent blocks, oldest to newest">
            <?php foreach (array_reverse($blocks) as $block): ?>
            <a href="<?= $e($url(['hash' => $block['hash']])) ?>" title="<?= $e('Block ' . $block['height'] . ': ' . $block['tx_count'] . ' transactions') ?>"><span style="height:<?= max(4, round(100 * $block['tx_count'] / $maxTransactions)) ?>%"></span></a>
            <?php endforeach ?>
        </div>
        <div class="ex-chart-labels"><span>Block <?= number_format($blocks[count($blocks) - 1]['height']) ?></span><span>Block <?= number_format($blocks[0]['height']) ?></span></div>
    </section>

    <section class="ex-panel">
        <div class="ex-panel-head"><div><h2><?= $data['start'] === $tip ? 'Latest blocks' : 'Blocks' ?></h2><p>Explore block contents and transactions</p></div><span class="ex-tag"><?= count($blocks) ?> blocks</span></div>
        <div class="ex-table-wrap"><table class="ex-table"><thead><tr><th>Height</th><th>Block hash</th><th>Transactions</th><th><?= $summary['family'] === 'zano' ? 'Tx data' : 'Size' ?></th><th>Time (UTC)</th></tr></thead><tbody>
        <?php foreach ($blocks as $block): ?>
        <tr><td><a class="ex-height" href="<?= $e($url(['hash' => $block['hash']])) ?>"><?= number_format($block['height']) ?></a><?php if ($block['type']): ?><small class="ex-block-type"><?= $e($block['type']) ?></small><?php endif ?></td>
            <td><a class="ex-mono" title="<?= $e($block['hash']) ?>" href="<?= $e($url(['hash' => $block['hash']])) ?>"><?= $e($short($block['hash'])) ?></a></td>
            <td><?= number_format($block['tx_count']) ?></td><td><?= $e($size($block['size'])) ?></td><td class="ex-nowrap"><?= $e($date($block['time'])) ?></td></tr>
        <?php endforeach ?>
        </tbody></table></div>
        <nav class="ex-pagination" aria-label="Block pages">
            <?php if ($data['start'] < $tip): ?><a href="<?= $e($url(['start' => min($tip, $data['start'] + ExplorerDataService::PAGE_SIZE)])) ?>">← Newer</a><a href="<?= $e($url()) ?>">Latest</a><?php endif ?>
            <?php if ($blocks[count($blocks) - 1]['height'] > 0): ?><a class="ex-next" href="<?= $e($url(['start' => max(0, $blocks[count($blocks) - 1]['height'] - 1)])) ?>">Older →</a><?php endif ?>
        </nav>
    </section>

    <section class="ex-panel">
        <div class="ex-panel-head"><div><h2>Transactions in these blocks</h2><p>Select a transaction to inspect its public details</p></div></div>
        <div class="ex-table-wrap"><table class="ex-table"><thead><tr><th>Transaction ID</th><th>Block</th><th>Time (UTC)</th></tr></thead><tbody>
        <?php foreach ($recent as $tx): ?><tr><td><a class="ex-mono" href="<?= $e($url(['txid' => $tx['hash'], 'block' => $tx['blockhash']])) ?>" title="<?= $e($tx['hash']) ?>"><?= $e($short($tx['hash'])) ?></a></td><td><a href="<?= $e($url(['height' => $tx['height']])) ?>"><?= number_format($tx['height']) ?></a></td><td class="ex-nowrap"><?= $e($date($tx['time'])) ?></td></tr><?php endforeach ?>
        <?php if (!$recent): ?><tr><td colspan="3" class="ex-empty">No transactions in these blocks.</td></tr><?php endif ?>
        </tbody></table></div>
    </section>

    <?php elseif ($kind === 'block'): ?>
    <?php $block = $data['block']; $confirmations = $block['canonical'] === true ? max(0, $tip - $block['height'] + 1) : null; ?>
    <section class="ex-panel">
        <div class="ex-panel-head"><div><h2>Block <?= number_format($block['height']) ?></h2><p><?= $e($date($block['time'])) ?></p></div><span class="ex-tag <?= $confirmations === null ? 'ex-warning' : 'ex-online' ?>"><?= $block['orphan'] ? 'Orphan block' : ($confirmations === null ? 'Chain status unavailable' : number_format($confirmations) . ' confirmations') ?></span></div>
        <div class="ex-hash-line"><span class="ex-mono"><?= $e($block['hash']) ?></span><?= $copy($block['hash']) ?></div>
        <?php $details(['Height' => number_format($block['height']), 'Transactions' => number_format($block['tx_count']),
            ($summary['family'] === 'zano' ? 'Transaction data size' : 'Size') => $size($block['size']), 'Difficulty' => $block['difficulty'], 'Block type' => $block['type'],
            'Version' => $block['version'], 'Nonce' => $block['nonce'], 'Merkle / transaction root' => $block['merkle_root'],
            'Gas used' => $block['gas_used'], 'Gas limit' => $block['gas_limit']]); ?>
        <nav class="ex-pagination" aria-label="Adjacent blocks">
            <?php if (ExplorerDataService::validHash($block['previous'])): ?><a href="<?= $e($url(['hash' => $block['previous']])) ?>">← Previous block</a><?php endif ?>
            <?php if (!$block['orphan'] && $block['height'] < $tip): ?><a class="ex-next" href="<?= $e($url(['height' => $block['height'] + 1])) ?>">Next block →</a><?php endif ?>
        </nav>
    </section>
    <?php
    $page = min($data['txpage'], max(0, (int) ceil(count($block['txids']) / 20) - 1));
    $transactions = array_slice($block['txids'], $page * 20, 20);
    ?>
    <section class="ex-panel"><div class="ex-panel-head"><div><h2>Block transactions</h2><p><?= number_format($block['tx_count']) ?> transactions · page <?= $page + 1 ?></p></div></div>
        <ul class="ex-tx-list"><?php foreach ($transactions as $id): ?><li><a class="ex-mono" href="<?= $e($url(['txid' => $id, 'block' => $block['hash']])) ?>"><?= $e($id) ?></a><?= $copy($id) ?></li><?php endforeach ?>
        <?php if (!$transactions): ?><li class="ex-empty">This block contains no transactions.</li><?php endif ?></ul>
        <?php if (count($block['txids']) > 20): ?><nav class="ex-pagination" aria-label="Transaction pages">
            <?php if ($page > 0): ?><a href="<?= $e($url(['hash' => $block['hash'], 'txpage' => $page - 1])) ?>">← Previous</a><?php endif ?>
            <?php if (($page + 1) * 20 < count($block['txids'])): ?><a class="ex-next" href="<?= $e($url(['hash' => $block['hash'], 'txpage' => $page + 1])) ?>">Next →</a><?php endif ?>
        </nav><?php endif ?>
    </section>

    <?php elseif ($kind === 'transaction'): ?>
    <?php
    $tx = $data['transaction'];
    $status = $tx['orphan'] ? 'Orphan block' : ($tx['confirmed'] ? 'Included in block' : ($tx['blockhash'] || $tx['height'] !== null ? 'Confirmation unavailable' : 'Unconfirmed'));
    $confirmations = $tx['confirmed'] ? max(0, $tip - $tx['height'] + 1) : null;
    ?>
    <section class="ex-panel">
        <div class="ex-panel-head"><div><h2>Transaction details</h2><p>Public transaction information</p></div><span class="ex-tag <?= $tx['confirmed'] ? 'ex-online' : 'ex-warning' ?>"><?= $e($status) ?></span></div>
        <div class="ex-hash-line"><span class="ex-mono"><?= $e($tx['hash']) ?></span><?= $copy($tx['hash']) ?></div>
        <?php if ($tx['private']): ?><p class="ex-notice ex-inset">Zano hides recipient addresses and confidential amounts. Only public transaction fields are displayed.</p><?php endif ?>
        <?php if ($tx['height'] !== null): ?><div class="ex-block-link">Block <a href="<?= $e($url(['height' => $tx['height']])) ?>"><?= number_format($tx['height']) ?></a></div><?php endif ?>
        <?php $details(['Confirmations' => $confirmations, 'Time' => $date($tx['time']), 'Size' => $size($tx['size']),
            'Version' => $tx['version'], 'Fee' => $tx['fee'] !== null ? $tx['fee'] . ' ' . $coin->symbol : null,
            'Gas limit' => $tx['gas'], 'Gas price' => $tx['gas_price'] !== null ? $tx['gas_price'] . ' ' . $coin->symbol . ' / gas' : null,
            'Nonce' => $tx['nonce']]); ?>
    </section>
    <?php if (!$tx['private']): ?>
    <div class="ex-io-grid">
        <section class="ex-panel"><div class="ex-panel-head"><div><h2><?= $summary['family'] === 'evm' ? 'From' : 'Inputs' ?></h2><p><?= $summary['family'] === 'evm' ? 'Sender' : 'Referenced previous outputs' ?></p></div></div>
            <ul class="ex-io-list"><?php foreach ($tx['inputs'] as $input): ?><li>
                <?php if (!empty($input['coinbase'])): ?><span class="ex-tag">Generation transaction</span>
                <?php elseif (!empty($input['txid']) && ExplorerDataService::validHash($input['txid'])): ?><a class="ex-mono" href="<?= $e($url(['txid' => $input['txid']])) ?>"><?= $e($input['txid']) ?></a><small>Output <?= $e($input['vout']) ?></small>
                <?php elseif ($input['address']): ?><span class="ex-mono"><?= $e($input['address']) ?></span><?= $copy($input['address']) ?>
                <?php else: ?><span>Input details unavailable</span><?php endif ?>
            </li><?php endforeach ?><?php if (!$tx['inputs']): ?><li>No public input details available.</li><?php endif ?></ul>
        </section>
        <section class="ex-panel"><div class="ex-panel-head"><div><h2><?= $summary['family'] === 'evm' ? 'To' : 'Outputs' ?></h2><p>Amounts in <?= $e($coin->symbol) ?></p></div></div>
            <ul class="ex-io-list"><?php foreach ($tx['outputs'] as $output): ?><li>
                <span class="ex-mono"><?= $e($output['address'] ?: ($summary['family'] === 'evm' ? 'Contract creation' : ($output['type'] ?? 'No address'))) ?></span>
                <?php if ($output['value'] !== null): ?><strong><?= $e($output['value']) ?> <?= $e($coin->symbol) ?></strong><?php endif ?>
                <?php if ($output['address']): ?><?= $copy($output['address']) ?><?php endif ?>
            </li><?php endforeach ?><?php if (!$tx['outputs']): ?><li>No public output details available.</li><?php endif ?></ul>
        </section>
    </div>
    <?php if ($tx['inputs_total'] > 100 || $tx['outputs_total'] > 100): ?><p class="ex-footnote">Showing the first 100 inputs and outputs of this transaction.</p><?php endif ?>
    <?php endif ?>
    <?php endif ?>

    <footer class="ex-footnote"><span>Data from <?= $e($coin->symbol) ?> node</span><?php if ($summary): ?><span>Snapshot <?= $e($date($summary['updated_at'])) ?> · refresh page for updates</span><?php endif ?></footer>
</div>
<?php
$this->registerJs(<<<'JS'
document.querySelectorAll('[data-ex-copy]').forEach(function (button) {
    button.addEventListener('click', async function () {
        try {
            await navigator.clipboard.writeText(button.dataset.exCopy);
            button.textContent = 'Copied';
            setTimeout(function () { button.textContent = 'Copy'; }, 1500);
        } catch (_) { button.textContent = 'Select to copy'; }
    });
});
JS);
