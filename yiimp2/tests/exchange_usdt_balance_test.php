<?php
// Standalone: fake private API replies and an in-memory settings store. No network or funds.
require dirname(__DIR__).'/services/ExchangeBalanceService.php';
require dirname(__DIR__).'/exchanges/ExchangeDriver.php';
require dirname(__DIR__).'/exchanges/drivers/SafeTradeDriver.php';
require dirname(__DIR__).'/exchanges/drivers/NestexDriver.php';
require dirname(__DIR__).'/exchanges/drivers/NonKycDriver.php';
use app\services\ExchangeBalanceService;
class Yii { public static $app; }
class UsdtTestSettings {
 public array $values=[];public bool $disabled=false;
 public function get($key,$default=null){return $this->values[$key]??$default;}
 public function set($key,$value){$this->values[$key]=$value;}
 public function exchangeGet($exchange,$key,$default=null){return $key==='disabled'?$this->disabled:$default;}
}
trait ReadOnlyUsdtApiFixture {
 public mixed $fixture=[];public array $calls=[];
 protected function authenticatedRequest(string $method,mixed $params=[],string $httpMethod='GET',string $returnType='object'):mixed {
  $this->calls[]=[$method,$httpMethod];return $this->fixture;
 }
}
class UsdtSafeTradeFixture extends app\exchanges\drivers\SafeTradeDriver{use ReadOnlyUsdtApiFixture;}
class UsdtNestexFixture extends app\exchanges\drivers\NestexDriver{use ReadOnlyUsdtApiFixture;}
class UsdtNonKycFixture extends app\exchanges\drivers\NonKycDriver{use ReadOnlyUsdtApiFixture;}
$checks=0;
function usdtCheck(bool $value,string $label):void{global $checks;++$checks;if(!$value)throw new RuntimeException($label);}
$settings=new UsdtTestSettings();Yii::$app=(object)['settings'=>$settings];$service=new ExchangeBalanceService();
$normal=ExchangeBalanceService::normalise('1.234567890123456789','0.1');
usdtCheck($normal['total']==='1.334567890123456789','Exact 18-decimal native units');
$normal=ExchangeBalanceService::normalise('10','2',true);
usdtCheck($normal['available']==='8.000000000000000000'&&$normal['total']==='10.000000000000000000','NestEx total includes locked funds once');
usdtCheck(ExchangeBalanceService::normalise('1','2',true)===null,'Impossible locked balance is rejected');
foreach([null,false,[],NAN,INF,-1,'-0.1','1e2','invalid','1.0000000000000000001'] as $bad)usdtCheck(ExchangeBalanceService::normalise($bad,'0')===null,'Reject missing or invalid amounts');
$cases=[
 [new UsdtSafeTradeFixture(),[['currency'=>'btc','balance'=>'5','locked'=>'0'],['currency'=>'usdt','balance'=>'3.25','locked'=>'0.5']],['trade/account/balances/spot','GET'],'3.750000000000000000'],
 [new UsdtNestexFixture(),['balances'=>['USDT'=>'10'],'locked'=>['USDT'=>'2']],['balances','POST'],'10.000000000000000000'],
 [new UsdtNonKycFixture(),[['asset'=>'USDT','available'=>'4','held'=>'1']],['balances','GET'],'5.000000000000000000'],
];
foreach($cases as [$driver,$fixture,$expected,$total]){
 $driver->fixture=$fixture;$balance=$driver->usdtBalance();
 usdtCheck(is_array($balance),'Reported native USDT');
 usdtCheck($driver->calls===[$expected],'Only a read-only balances endpoint is requested');
 usdtCheck($service->storeUsdt($driver->name(),$balance),'Snapshot persisted independently of market rows');
 $result=$service->usdtForExchanges([$driver->name()]);usdtCheck($result[$driver->name()]['total']===$total,'Available and locked are not double counted');
 $settings->disabled=true;$driver->calls=[];usdtCheck($driver->usdtBalance()===false && !$driver->calls,'Disabled exchange makes no API call');$settings->disabled=false;
 $driver->fixture=[];usdtCheck($driver->usdtBalance()===false,'Missing USDT is unknown, not zero');
 $driver->fixture=false;usdtCheck($driver->usdtBalance()===false,'API failure is unknown, not zero');
}
$before=$settings->values['safetrade-usdt_balance_snapshot'];
usdtCheck(!$service->storeUsdt('safetrade',['available'=>null,'locked'=>'0']),'Invalid refresh cannot overwrite last good balance');
usdtCheck($settings->values['safetrade-usdt_balance_snapshot']===$before,'Failed refresh retains original timestamp and amounts');
$rows=$service->usdtForExchanges(['safetrade','nestex','nonkyc','exbitron']);
usdtCheck($rows['exbitron']===null && $rows['safetrade']['total']!==$rows['nestex']['total'],'Exchange accounts stay separate; unsupported data stays unknown');
$service->storeUsdt('safetrade',['available'=>'0','locked'=>'0']);
usdtCheck($service->usdtForExchanges(['safetrade'])['safetrade']['total']==='0.000000000000000000','Reported zero is a known balance');
$snapshot=json_decode($before,true);$snapshot['updated_at']=time()-901;$settings->set('safetrade-usdt_balance_snapshot',json_encode($snapshot));
usdtCheck($service->usdtForExchanges(['safetrade'])['safetrade']['stale'],'Old data explicitly marked stale');
$snapshot['updated_at']=time()+10000;$settings->set('safetrade-usdt_balance_snapshot',json_encode($snapshot));
usdtCheck($service->usdtForExchanges(['safetrade'])['safetrade']===null,'Future timestamp rejected');
$settings->set('safetrade-usdt_balance_snapshot','not-json');usdtCheck($service->usdtForExchanges(['safetrade'])['safetrade']===null,'Malformed snapshot rejected');
echo "OK: {$checks} exchange USDT balance checks (offline)\n";
