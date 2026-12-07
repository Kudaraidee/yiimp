<?php
namespace app\components;

use Yii;
use yii\helpers\Html;
use yii\web\View;

/** Shared, optional site artwork for all layouts. */
class SiteBranding
{
    public static function hasLogo(): bool
    {
        return defined('YIIMP_SITE_LOGO') && YIIMP_SITE_LOGO !== '';
    }

    public static function label(): string
    {
        if (!self::hasLogo()) return Html::encode(YIIMP_SITE_NAME);
        return Html::tag('span', Html::img(Yii::getAlias('@web' . YIIMP_SITE_LOGO), [
            'alt' => YIIMP_SITE_NAME,
            'class' => 'pool-brand-logo',
            'width' => 180,
            'height' => 60,
            'decoding' => 'async',
        ]), ['class' => 'pool-brand']);
    }

    public static function register(View $view): void
    {
        $icon = defined('YIIMP_SITE_FAVICON') && YIIMP_SITE_FAVICON !== ''
            ? YIIMP_SITE_FAVICON : '/favicon.ico';
        $isPng = strtolower(pathinfo((string) parse_url($icon, PHP_URL_PATH), PATHINFO_EXTENSION)) === 'png';
        $view->registerLinkTag(['rel' => 'icon', 'type' => $isPng ? 'image/png' : 'image/x-icon',
            'href' => Yii::getAlias('@web' . $icon)], 'site-favicon');
        if (!self::hasLogo()) return;
        // Clip only transparent canvas padding; retain the supplied artwork.
        // A white backing keeps the navy mark legible on dark navigation bars.
        $view->registerCss(<<<'CSS'
.pool-brand {
    display:inline-flex; align-items:center; justify-content:center;
    width:184px; height:40px; flex-shrink:0; overflow:hidden;
    vertical-align:middle; line-height:1; background:#fff; border-radius:6px;
}
.pool-brand .pool-brand-logo {
    display:block; width:180px; height:60px; max-width:none;
    object-fit:contain; flex-shrink:0;
}
@media (max-width:480px) {
    .pool-brand { width:148px; height:36px; }
    .pool-brand .pool-brand-logo { width:144px; height:48px; }
}
CSS, [], 'site-branding');
    }
}
