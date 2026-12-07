<?php
// php yiimp2/tests/explorer_urls_test.php (set YIIMP_TEST_VENDOR if needed)
$vendor = getenv('YIIMP_TEST_VENDOR') ?: dirname(__DIR__) . '/vendor';
require $vendor . '/autoload.php';
require $vendor . '/yiisoft/yii2/Yii.php';
require dirname(__DIR__) . '/models/Coins.php';

class ExplorerUrlCoin extends \app\models\Coins {
    public function attributes() { return ['id','symbol','symbol2','visible']; }
}
$app = new yii\web\Application(['id'=>'explorer-url-tests','basePath'=>dirname(__DIR__),
    'components'=>['request'=>['cookieValidationKey'=>'offline-test-only','scriptUrl'=>'/index.php','scriptFile'=>__FILE__,'hostInfo'=>'http://example.test','baseUrl'=>''],
        'urlManager'=>['enablePrettyUrl'=>true,'showScriptName'=>false,'rules'=>[
            'explorer/<symbol:[A-Za-z0-9_.-]{1,32}>/address/<address:[^/]+>'=>'explorer/address',
            'explorer/<symbol:[A-Za-z0-9_.-]{1,32}>/tx/<txid:[^/]+>'=>'explorer/tx',
            'explorer/<symbol:[A-Za-z0-9_.-]{1,32}>/hash/<hash:[^/]+>'=>'explorer/hash',
        ]]]]);
$checks=0;
function urlCheck($ok,$message){global $checks;++$checks;if(!$ok)throw new RuntimeException($message);}
$coin=new ExplorerUrlCoin();$coin->setAttributes(['id'=>11,'symbol'=>'EVR','symbol2'=>'','visible'=>1],false);
$address='EbW2fbT8CwqEMQ4yS8vHvQEgYoqcvkkCmd';$txid=str_repeat('a',64);
urlCheck($coin->getExplorerUrl(['address'=>$address])==='/explorer/EVR/address/'.$address,'Address URL uses path segments');
urlCheck($coin->getExplorerUrl(['txid'=>$txid])==='/explorer/EVR/tx/'.$txid,'Transaction URL uses path segments');
$withRange=$coin->getExplorerUrl(['address'=>$address,'end'=>200,'apage'=>2]);
parse_str(parse_url($withRange,PHP_URL_QUERY),$query);
urlCheck($query===['end'=>'200','apage'=>'2'],'Address ranges and pagination survive URL generation');
$withContext=$coin->getExplorerUrl(['txid'=>$txid,'block'=>str_repeat('b',64)]);
parse_str(parse_url($withContext,PHP_URL_QUERY),$query);
urlCheck($query===['block'=>str_repeat('b',64)],'Keep containing-block hint for nodes without txindex');
$hash='000000000920b202d33aee63fb840280c26991ea2e562c5856a96be5cbb594f1';
urlCheck($coin->getExplorerUrl(['hash'=>$hash])==='/explorer/EVR/hash/'.$hash,'Block hash URL uses path segments');
$withPage=$coin->getExplorerUrl(['hash'=>$hash,'txpage'=>2]);
parse_str(parse_url($withPage,PHP_URL_QUERY),$query);
urlCheck($query===['txpage'=>'2'],'Block transaction pagination survives URL generation');
$coin->visible=0;$hidden=$coin->getExplorerUrl(['address'=>$address]);
parse_str(parse_url($hidden,PHP_URL_QUERY),$query);
urlCheck($query===['id'=>'11'],'Hidden coin keeps explicit id');
$coin->visible=1;$coin->symbol='123';$numeric=$coin->getExplorerUrl(['txid'=>$txid]);
parse_str(parse_url($numeric,PHP_URL_QUERY),$query);
urlCheck($query===['id'=>'11'],'Numeric coin symbol keeps id');
$coin->symbol='EVR';
foreach ([['address',$address],['tx',$txid],['hash',$hash],['hash','0x'.str_repeat('b',64)],['address','bitcoincash:qpm2qsznhks23z7629mms6s4cwef74vcwvy22gdx6a']] as [$kind,$value]) {
    $key=$kind==='tx'?'txid':$kind;$url=$coin->getExplorerUrl([$key=>$value]);
    $app->request->setPathInfo(rawurldecode(ltrim((string)parse_url($url,PHP_URL_PATH),'/')));
    $app->request->setQueryParams([$key=>'query-must-not-override-path','symbol'=>'TLS']);
    [$route,$params]=$app->request->resolve();
    urlCheck($route==='explorer/'.$kind && $params[$key]===$value && $params['symbol']==='EVR','Pretty route round-trip and path parameter precedence');
}
$coin->id=6;$coin->symbol='BTC';
urlCheck($coin->getExplorerUrl(['txid'=>$txid])==='https://blockchain.info/tx/'.$txid,'Existing external Bitcoin transaction links remain supported');
echo "OK: $checks explorer URL checks\n";
