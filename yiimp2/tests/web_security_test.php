<?php
// Offline: YIIMP_TEST_VENDOR=/path/to/vendor php yiimp2/tests/web_security_test.php
$vendor=getenv('YIIMP_TEST_VENDOR')?:dirname(__DIR__).'/vendor';
define('YII_ENABLE_ERROR_HANDLER',false);
require $vendor.'/autoload.php';require $vendor.'/yiisoft/yii2/Yii.php';
Yii::setAlias('@app',dirname(__DIR__));
class SecurityIdentity extends yii\base\BaseObject implements yii\web\IdentityInterface {
 public $is_admin=true;
 public static function findIdentity($id){return new static();}
 public static function findIdentityByAccessToken($token,$type=null){return null;}
 public function getId(){return 100;}
 public function getAuthKey(){return 'offline-auth';}
 public function validateAuthKey($key){return $key==='offline-auth';}
}
class SecurityRequest extends yii\web\Request {
 public string $methodForTest='GET';
 public function getMethod(){return $this->methodForTest;}
 public function getIsSecureConnection(){return true;}
 public function getCookies(){return new yii\web\CookieCollection(['_csrf'=>new yii\web\Cookie(['name'=>'_csrf','value'=>str_repeat('s',32)])]);}
}
trait SecurityProbe {
 public function createAction($id){return new yii\base\InlineAction($id,$this,'actionProbe');}
 public function actionProbe(){return 'allowed';}
}
class SecurityAdmin extends app\controllers\AdminController {use SecurityProbe;}
class SecurityMarket extends app\controllers\MarketController {use SecurityProbe;}
class SecurityNicehash extends app\controllers\NicehashController {use SecurityProbe;}
class SecurityRenting extends app\controllers\RentingController {use SecurityProbe;}
$app=new yii\web\Application(['id'=>'security-tests','basePath'=>dirname(__DIR__),'vendorPath'=>$vendor,
 'aliases'=>['@bower'=>'@vendor/bower-asset','@npm'=>'@vendor/npm-asset'],'components'=>[
 'request'=>['class'=>SecurityRequest::class,'cookieValidationKey'=>'offline-key','scriptUrl'=>'/index.php','scriptFile'=>__FILE__,'baseUrl'=>''],
 'session'=>['class'=>yii\web\Session::class,'savePath'=>sys_get_temp_dir(),'useCookies'=>false],
 'user'=>['identityClass'=>SecurityIdentity::class,'enableSession'=>false],
 'LayoutManager'=>['class'=>app\components\LayoutManager::class],
 'assetManager'=>['basePath'=>sys_get_temp_dir(),'baseUrl'=>'/assets']]]);
$app->user->setIdentity(new SecurityIdentity());
$checks=0;
function securityCheck($ok,$message){global $checks;++$checks;if(!$ok)throw new RuntimeException($message);}
$classes=['admin'=>SecurityAdmin::class,'market'=>SecurityMarket::class,'nicehash'=>SecurityNicehash::class,'renting'=>SecurityRenting::class];
foreach(app\components\PostActionPolicy::ACTIONS as $id=>$actions){
 $controller=new $classes[$id]($id,$app);$app->controller=$controller;
 foreach($actions as $action){
  foreach(['GET'=>405,'HEAD'=>405,'POST'=>400] as $method=>$expected){
   $app->request->methodForTest=$method;$app->request->setBodyParams([]);
   try{$controller->runAction($action);securityCheck(false,"$id/$action accepted $method without protection");}
   catch(yii\web\HttpException $e){securityCheck($e->statusCode===$expected,"$id/$action rejects $method with $expected");}
  }
  $app->request->methodForTest='POST';$app->request->setBodyParams(['_csrf'=>$app->request->getCsrfToken()]);
  securityCheck($controller->runAction($action)==='allowed',"$id/$action accepts a valid CSRF-protected POST without running real mutations");
 }
 $app->request->methodForTest='GET';$app->request->setBodyParams([]);
 securityCheck($controller->runAction('index')==='allowed',"$id read-only view remains GET");
}
// Each policy ID must resolve to a real controller method; avoid silent gaps due to route spelling.
foreach(['admin'=>app\controllers\AdminController::class,'market'=>app\controllers\MarketController::class,
 'nicehash'=>app\controllers\NicehashController::class,'renting'=>app\controllers\RentingController::class] as $id=>$class){
 $controller=new $class($id,$app);
 foreach(app\components\PostActionPolicy::ACTIONS[$id] as $action)securityCheck($controller->createAction($action)!==null,"Policy route $id/$action exists");
}
// CamelCase route spellings cannot be resolved by Yii's pretty-URL action IDs;
// they would 404 before reaching the POST policy. Keep every hardened route
// hyphenated so the policy, the views and the shared JS all agree.
$camelRoutes = [];
foreach (['views', 'controllers'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(
        dirname(__DIR__) . '/' . $dir, FilesystemIterator::SKIP_DOTS
    ));
    foreach ($it as $file) {
        if (substr($file->getFilename(), -4) !== '.php') continue;
        $text = file_get_contents($file->getPathname());
        if (preg_match_all('~[\'"]/(?:admin|market|nicehash|renting)/[A-Za-z0-9_/-]*[A-Z][A-Za-z0-9_/-]*[\'"]~', $text, $m)) {
            foreach ($m[0] as $hit) $camelRoutes[] = $file->getPathname() . ': ' . $hit;
        }
    }
}
securityCheck(!$camelRoutes, 'Hardened routes must be hyphenated: ' . implode(', ', $camelRoutes));

// web/index.php requires config/web.php *before* the vendor autoloader, so
// dereferencing a Yii class constant there fatals every request (HTTP 500).
// Only ::class is safe; it is resolved at compile time without autoloading.
$webConfigSource = file_get_contents(dirname(__DIR__) . '/config/web.php');
securityCheck(!preg_match('~\\\\?yii\\\\[A-Za-z0-9_\\\\]+::(?!class\b)~', $webConfigSource),
    'config/web.php must not fetch Yii class constants before the autoloader runs');

$app->session->destroy();
echo "OK: $checks web security checks\n";
