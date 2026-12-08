<?php

// include serverconfig
require_once(file_exists('/etc/yiimp/serverconfig.php') ? '/etc/yiimp/serverconfig.php' : 'serverconfig.php');
require_once(__DIR__ . '/constants.php');   // promote YAAMP_* → YIIMP_* if serverconfig is old

// yiimp2 views print this constant verbatim (no scheme), unlike YAAMP_SITE_URL.
if (!defined('YIIMP_API_URL')) {
    define('YIIMP_API_URL', preg_replace('#^https?://#', '', YAAMP_SITE_URL));
}
// Older Yiimp configs do not define these; yiimp2's api view expects them.
if (!defined('YIIMP_API_PAYOUTS')) define('YIIMP_API_PAYOUTS', false);
if (!defined('YIIMP_API_PAYOUTS_PERIOD')) define('YIIMP_API_PAYOUTS_PERIOD', 24 * 3600);
if (!defined('YIIMP_RENTAL')) define('YIIMP_RENTAL', false);

if (defined('YIIMP_DEBUG') && (YIIMP_DEBUG === true)) {
    define('YII_DEBUG', true);
    define('YII_ENV', 'dev');
}
else {
    define('YII_DEBUG', false);
    define('YII_ENV', 'prod');
}

$params = require __DIR__ . '/params.php';
$db = require __DIR__ . '/db.php';

// The cookie signing key is a secret. Load it from the environment or a
// runtime-only file; never keep the value in source control.
$cookieValidationKey = getenv('YIIMP_COOKIE_VALIDATION_KEY');
if (!$cookieValidationKey) {
    $cookieKeyFile = defined('YIIMP_COOKIE_KEY_FILE')
        ? YIIMP_COOKIE_KEY_FILE
        : getenv('YIIMP_COOKIE_KEY_FILE');
    if (!$cookieKeyFile) {
        $cookieKeyFile = '/etc/yiimp/cookie-validation.key';
    }
    if ($cookieKeyFile && is_readable($cookieKeyFile)) {
        $cookieValidationKey = trim(file_get_contents($cookieKeyFile));
    }
}
if (!$cookieValidationKey) {
    throw new RuntimeException(
        'Missing cookie validation key. Set YIIMP_COOKIE_VALIDATION_KEY or YIIMP_COOKIE_KEY_FILE.'
    );
}

if ((defined('YIIMP_MEMCACHE_HOST')) && (YIIMP_MEMCACHE_HOST != '')) {
    $cache_config = [
            'class' => 'yii\caching\MemCache',
            'servers' => [
                [
                    'host' => YIIMP_MEMCACHE_HOST,
                    'port' => YIIMP_MEMCACHE_PORT,
                    'weight' => 60,
                ],
            ],
        ];
}
else {
    $cache_config = [
            'class' => 'yii\caching\FileCache',
        ];
}

$config = [
    'id' => 'basic',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log', 'queue'],
    // Global maintenance-mode guard — fires before every action.
    // Bypassed for admins and for the maintenance page itself.
    // Enable by setting YIIMP_MAINTENANCE_MODE = true in serverconfig.php.
    'on beforeAction' => function (\yii\base\ActionEvent $event) {
        if (!defined('YIIMP_MAINTENANCE_MODE') || !YIIMP_MAINTENANCE_MODE) return;
        if (!Yii::$app->user->isGuest && (Yii::$app->user->identity?->is_admin ?? false)) return;
        if ($event->action->uniqueId === 'site/maintenance') return;

        $event->isValid = false;
        Yii::$app->response->statusCode = 503;
        ob_start();
        include Yii::getAlias('@app/views/site/maintenance.php');
        Yii::$app->response->content = ob_get_clean();
        Yii::$app->end();
    },
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'components' => [
        'request' => [
            'cookieValidationKey' => $cookieValidationKey,
            'csrfCookie' => ['secure' => true, 'httpOnly' => true, 'sameSite' => 'Lax'],
        ],
        'session' => [
            'useStrictMode' => true,
            'useCookies' => true,
            'cookieParams' => ['secure' => true, 'httponly' => true, 'sameSite' => 'Lax'],
        ],
        'response' => [
            'on beforeSend' => static function ($event) {
                // The isolated PHP app is reached through the system nginx TLS
                // terminator, so X-Forwarded-Proto is the reliable HTTPS signal
                // here (no trusted proxy is configured for the Yii request).
                $forwarded = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
                if (Yii::$app->request->getIsSecureConnection() || $forwarded === 'https') {
                    $event->sender->headers->set('Strict-Transport-Security', 'max-age=31536000');
                }
            },
        ],
        'cache' => $cache_config,
        'user' => [
            'identityClass' => 'app\models\User',
            'enableAutoLogin' => true,
            'identityCookie' => ['name' => '_identity', 'secure' => true, 'httpOnly' => true, 'sameSite' => 'Lax'],
            'loginUrl' => ['/admin/login'],
        ],
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],
        'mailer' => [
            'class' => \yii\symfonymailer\Mailer::class,
            'viewPath' => '@app/mail',
            // send all mails to a file by default.
            'useFileTransport' => true,
        ],
        'log' => [
            'traceLevel' => YII_DEBUG ? 3 : 0,
            'targets' => [
                [
                    'class' => 'yii\log\FileTarget',
                    'levels' => ['error', 'warning'],
                    'logFile' => YIIMP_LOGS.'/yiimp2.log',
                ],
            ],
        ],
        'db' => $db,
        'queue' => [
            'class'     => \yii\queue\db\Queue::class,
            'db'        => 'db',
            'tableName' => '{{%queue}}',
            'channel'   => 'default',
            'mutex'     => \yii\mutex\MysqlMutex::class,
        ],
        'mutex' => [
            'class' => \yii\mutex\MysqlMutex::class,
        ],

        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            // Normalize trailing slashes so the pool URLs accept /pool/ as well
            // as /pool, and /pool/<algo> as well as /pool/<algo>/.
            'normalizer' => ['class' => 'yii\web\UrlNormalizer'],
            'rules' => [
                // Canonical pool pages: /pool/ and /pool/<algo>
                'pool/<algo:[^/]+>' => 'site/pool',
                'pool' => 'site/pool',

                // Canonical wallet pages: /wallet and /wallet/ADDRESS
                'wallet' => 'site/wallet',
                'wallet/<address:[^/]+>' => 'site/wallet',

                // Public coin catalog and canonical coin block pages
                'coins' => 'site/coins',
                'coins/<symbol:[A-Za-z0-9_.-]+>' => 'site/block',

                'explorer/<symbol:[A-Za-z0-9_.-]{1,32}>/address/<address:[^/]+>' => 'explorer/address',
                'explorer/<symbol:[A-Za-z0-9_.-]{1,32}>/tx/<txid:[^/]+>' => 'explorer/tx',
                'explorer/<symbol:[A-Za-z0-9_.-]{1,32}>/hash/<hash:[^/]+>' => 'explorer/hash',

                // Market actions live under /admin/market/* for access-control clarity
                'admin/market/<action:\w+>' => 'market/<action>',

                // Map the legacy camelCase/underscore API URLs to Yii2 hyphenated action IDs
                'api/walletEx'        => 'api/wallet-ex',
                'api/walletex'        => 'api/wallet-ex',
                'api/rental_price'    => 'api/rental-price',
                'api/rental_hashrate' => 'api/rental-hashrate',
                'api/rental_start'    => 'api/rental-start',
                'api/rental_stop'     => 'api/rental-stop',
            ],
        ],

        'settings' => [
            'class' => \app\services\SettingsService::class,
        ],
        'LayoutManager' => [
            'class'  => 'app\components\LayoutManager',
            'scheme' => YIIMP_LAYOUT,
        ],
        'YiimpUtils' => [
            'class' => 'app\components\YiimpUtils',
        ],
        'ViewUtils' => [
            'class' => 'app\components\ViewUtils',
        ],
        'ConversionUtils' => [
            'class' => 'app\components\ConversionUtils',
        ],
        'ExplorerUtils' => [
            'class' => 'app\components\ExplorerUtils',
        ],
    ],
    'params' => $params,
];

if (YII_ENV === 'dev') {
    // configuration adjustments for 'dev' environment
    $config['bootstrap'][] = 'debug';
    $config['modules']['debug'] = [
        'class' => 'yii\debug\Module',
        // uncomment the following to add your IP if you are not connecting from localhost.
        //'allowedIPs' => ['127.0.0.1', '::1'],
    ];

    $config['bootstrap'][] = 'gii';
    $config['modules']['gii'] = [
        'class' => 'yii\gii\Module',
        // uncomment the following to add your IP if you are not connecting from localhost.
        //'allowedIPs' => ['127.0.0.1', '::1'],
    ];
}

return $config;
