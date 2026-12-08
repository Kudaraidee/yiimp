<?php

/** @var yii\web\View $this */
/** @var string $content */

use app\assets\AppAsset;
use app\components\SiteBranding;
use app\widgets\Alert;
use yii\bootstrap5\Breadcrumbs;
use yii\bootstrap5\Html;
use yii\bootstrap5\Nav;
use yii\bootstrap5\NavBar;

use app\models\Mining;

AppAsset::register($this);

$pageTitle = empty($this->title) ? YIIMP_SITE_NAME : YIIMP_SITE_NAME." - ".$this->title;

$this->registerCsrfMetaTags();
$this->registerMetaTag(['charset' => Yii::$app->charset], 'charset');
$this->registerMetaTag(['name' => 'viewport', 'content' => 'width=device-width, initial-scale=1, shrink-to-fit=no']);
$this->registerMetaTag(['name' => 'description', 'content' => $this->params['meta_description'] ?? '']);
$this->registerMetaTag(['name' => 'keywords', 'content' => $this->params['meta_keywords'] ?? '']);
SiteBranding::register($this);
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html lang="<?= Yii::$app->language ?>" class="h-100">
<head>
    <title><?= Html::encode($pageTitle) ?></title>
    <?php $this->head() ?>
</head>
<body class="d-flex flex-column h-100">
<?php $this->beginBody() ?>

<header id="header">
    <?php
    NavBar::begin([
        'brandLabel' => SiteBranding::label(),
        'brandUrl' => Yii::$app->homeUrl,
        'options' => ['class' => 'navbar-expand-md navbar-dark bg-dark fixed-top']
    ]);

    $mining = Mining::find()->one();
    $nextTimestamp = $mining ? (int) ($mining->last_payout + YIIMP_PAYMENTS_FREQ) : 0;
    $nextpayment = $nextTimestamp ? date('H:i T', $nextTimestamp) : '';
    $eta = $nextTimestamp ? $nextTimestamp - time() : 0;
    $eta_mn = $eta > 0 ? 'in '.round($eta / 60).' minutes' : 'due';
    $eta_text = $eta > 0
        ? ($eta >= 86400 ? floor($eta / 86400).'d '.gmdate('H:i:s', $eta % 86400) : gmdate('H:i:s', $eta))
        : 'due';

    $items_navbar = [
            ['label' => 'Home', 'url' => ['/site/index']],
            ['label' => 'Pool', 'url' => '/pool/',
             'active' => Yii::$app->controller->id === 'site' && Yii::$app->controller->action->id === 'pool'],
            ['label' => 'Difficulty', 'url' => ['/site/diff'],
             'active' => Yii::$app->controller->id === 'site' && Yii::$app->controller->action->id === 'diff'],
            ['label' => 'Coins', 'url' => ['/site/coins'],
             'active' => Yii::$app->controller->id === 'site' && Yii::$app->controller->action->id === 'coins'],
            ['label' => 'Wallet', 'url' => ['/wallet']],
            ['label' => 'Graphs', 'url' => ['/stats'], 'active' => in_array(\Yii::$app->controller->id, ['stats']),],
            ['label' => 'API', 'url' => ['/site/api']],
            ['label' => 'Explorers', 'url' => ['/explorer'], 'active' => in_array(\Yii::$app->controller->id, ['explorer']),],
    ];

    if (defined('YIIMP_PUBLIC_BENCHMARK') && YIIMP_PUBLIC_BENCHMARK) {
        $items_navbar[] = [
            'label'  => 'Benchmarks',
            'url'    => ['/bench'],
            'active' => \Yii::$app->controller->id === 'bench',
        ];
    }

    if (defined('YIIMP_RENTAL') && YIIMP_RENTAL) {
        $items_navbar[] = [
            'label'  => 'Rental',
            'url'    => ['/renting'],
            'active' => \Yii::$app->controller->id === 'renting',
        ];
    }

    if ((!is_null(Yii::$app->user->identity)) && (Yii::$app->user->identity->is_admin)) {
        $admin_navbar = [
            '&nbsp;&nbsp;&nbsp;&nbsp;',
            ['label' => 'Dashboard', 'url' => ['/admin/dashboard']],
            ['label' => 'Wallets',   'url' => ['/admin/coinwallets']],
            ['label' => 'Coins',     'url' => ['/admin/coinlist']],
            ['label' => 'Jobs',      'url' => ['/jobs/index'],
             'active' => \Yii::$app->controller->id === 'jobs'],
            ...(defined('YIIMP_RENTAL') && YIIMP_RENTAL ? [[
                'label'  => 'Renting',
                'url'    => ['/renting/admin'],
                'active' => \Yii::$app->controller->id === 'renting',
            ]] : []),
            ...(defined('YIIMP_USE_NICEHASH_API') && YIIMP_USE_NICEHASH_API ? [[
                'label'  => 'NiceHash',
                'url'    => ['/nicehash'],
                'active' => \Yii::$app->controller->id === 'nicehash',
            ]] : []),
             '<li class="nav-item">'
                    . Html::beginForm(['/admin/logout'])
                    . Html::submitButton(
                        'Logout (' . Yii::$app->user->identity->username . ')',
                        ['class' => 'nav-link btn btn-link logout']
                    )
                    . Html::endForm()
                    . '</li>'
        ];
    }
    else {
         $admin_navbar = [
            ['label' => 'Login', 'url' => ['/admin/login'], 'active' => in_array(\Yii::$app->controller->id, ['admin']),]
         ];
    }

    $items = array_merge($items_navbar, $admin_navbar);
    echo Nav::widget([
        'options' => ['class' => 'navbar-nav'],
        'items' => $items
    ]);
    $nextPayoutHtml = 'Next Payout: '.Html::encode($nextpayment);
    if ($nextTimestamp) {
        $nextPayoutHtml .= ' <span class="nextpayout-countdown" data-next-payout="'.$nextTimestamp.'">'
            . '('.$eta_text.')</span>';

        $this->registerJs(<<<'JS'
(function () {
    var el = document.getElementById('nextpayout');
    if (!el) return;
    var countdown = el.querySelector('.nextpayout-countdown');
    if (!countdown) return;

    var target = parseInt(countdown.getAttribute('data-next-payout'), 10) * 1000;
    if (!target) return;

    function pad(n) { return n < 10 ? '0' + n : '' + n; }
    function format(left) {
        if (left <= 0) return 'due';
        var days = Math.floor(left / 86400);
        left %= 86400;
        var h = Math.floor(left / 3600);
        left %= 3600;
        var m = Math.floor(left / 60);
        return (days ? days + 'd ' : '') + pad(h) + ':' + pad(m) + ':' + pad(left % 60);
    }
    function tick() {
        var left = Math.max(0, Math.floor((target - Date.now()) / 1000));
        var text = '(' + format(left) + ')';
        if (countdown.textContent !== text) countdown.textContent = text;
        el.setAttribute('title', left > 0 ? 'in ' + format(left) : 'due');
    }

    tick();
    setInterval(tick, 1000);
})();
JS, \yii\web\View::POS_END);
    }

    echo Html::tag('div', $nextPayoutHtml, [
        'id' => 'nextpayout',
        'class' => 'navbar-text ms-auto',
        'title' => $eta_mn,
    ]);
    NavBar::end();
   ?>
</header>

<main id="main" class="flex-shrink-0" role="main">
    <div class="container">
        <?php if (!empty($this->params['breadcrumbs'])): ?>
            <?= Breadcrumbs::widget(['links' => $this->params['breadcrumbs']]) ?>
        <?php endif ?>
        <?= Alert::widget() ?>
        <?= $content ?>
    </div>
</main>

<footer id="footer" class="mt-auto py-3 bg-light">
    <div class="container">
        <div class="row text-muted">
            <div class="text-center">&copy; <?php echo date('Y').' '.YIIMP_SITE_NAME ?> - <a href="https://github.com/tpfuemp/yiimp">Open source Project</a></p></div>
        </div>
    </div>
</footer>

<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
