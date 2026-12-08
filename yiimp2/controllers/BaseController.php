<?php

namespace app\controllers;

use Yii;
use yii\web\Controller;

/**
 * Base controller for all web controllers.
 *
 * Resolves the active layout scheme from LayoutManager so that individual
 * controllers never need to set $this->layout themselves.
 */
class BaseController extends Controller
{
    public function init(): void
    {
        parent::init();
        $this->layout = Yii::$app->LayoutManager->layoutPath();
    }

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        \app\assets\WebSecurityAsset::register($this->view);
        $this->view->registerJs('window.yiimpPostActions = ' . \yii\helpers\Json::htmlEncode(\app\components\PostActionPolicy::routes())
            . '; window.yiimpBaseUrl = ' . \yii\helpers\Json::htmlEncode(Yii::$app->request->baseUrl) . ';',
            \yii\web\View::POS_HEAD, 'post-action-policy');

        // Yii1 CommonController seeds the session with the default algo.
        // Without this, yiimp2 partials (miners/coins/hashrate) show
        // "No algo selected." for first-time/anonymous visitors.
        if (Yii::$app->has('session')) {
            $session = Yii::$app->session;
            // Reissue existing sessions/CSRF cookies once with the new cookie policy.
            // Only do this on full page loads: regenerating during parallel AJAX
            // requests would rotate the token under the already-rendered page.
            if (!$session->get('secure-cookie-policy-v1') && !Yii::$app->request->getIsAjax()) {
                // Reissue the cookie with the new policy without deleting the
                // current session data (a forced logout is not intended).
                $session->regenerateID();
                $session->set('secure-cookie-policy-v1', true);
                Yii::$app->request->getCsrfToken(true);
            }
            if (!$session->get('yaamp-algo')) {
                $default = defined('YIIMP_DEFAULT_ALGO') ? YIIMP_DEFAULT_ALGO : 'ethash';
                $session->set('yaamp-algo', $default);
            }
        }

        return true;
    }
}
