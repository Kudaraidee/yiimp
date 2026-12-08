<?php
namespace app\assets;

class WebSecurityAsset extends \yii\web\AssetBundle
{
    public $basePath = '@webroot';
    public $baseUrl = '@web';
    public $js = ['js/security-actions.js?v=1'];
    public $jsOptions = ['position' => \yii\web\View::POS_HEAD];
    public $depends = ['yii\web\YiiAsset'];
}
