<?php
// Disposable MySQL database only. Every signer, broadcast and chain response is a fake.
$dsn = getenv('CENTRAL_PAYOUT_TEST_DSN') ?: '';
if (!preg_match('/;dbname=yiimp_central_test_[a-z0-9_]+$/D', $dsn)) {
    fwrite(STDERR, "An isolated yiimp_central_test_* database is required.\n"); exit(2);
}
$vendor = getenv('YIIMP_TEST_VENDOR') ?: dirname(__DIR__).'/vendor';
require $vendor.'/autoload.php'; require $vendor.'/yiisoft/yii2/Yii.php';
foreach (['rpc/BscWalletReader','rpc/BscPayoutRpc','rpc/CentralKeystoreSigner','rpc/BscTransactionBroadcaster'] as $file) require dirname(__DIR__).'/components/'.$file.'.php';
require dirname(__DIR__).'/services/CentralPayoutService.php';
require dirname(__DIR__).'/services/CentralPayoutAutomationService.php';
use app\components\rpc\BscPayoutRpc;
use app\components\rpc\CentralKeystoreSigner;
use app\components\rpc\BscTransactionBroadcaster;
use app\services\CentralPayoutService;
use app\services\CentralPayoutAutomationService;
use yii\db\Connection;
$db = new Connection(['dsn'=>$dsn,'username'=>getenv('CENTRAL_PAYOUT_TEST_USER') ?: 'root','password'=>getenv('CENTRAL_PAYOUT_TEST_PASSWORD') ?: '']);
$db->open();
if ($db->createCommand('SHOW TABLES')->queryColumn()) throw new RuntimeException('Test database must be empty');
new yii\console\Application(['id'=>'central-automation-tests','basePath'=>dirname(__DIR__),'components'=>['db'=>$db]]);
foreach ([
    'CREATE TABLE coins(id INT PRIMARY KEY,symbol VARCHAR(16),payout_min DOUBLE NULL) ENGINE=InnoDB',
    'CREATE TABLE accounts(id INT PRIMARY KEY,coinid INT,is_locked TINYINT DEFAULT 0,balance DOUBLE,username VARCHAR(128),payout_threshold DOUBLE NULL) ENGINE=InnoDB',
    'CREATE TABLE payouts(id INT AUTO_INCREMENT PRIMARY KEY,account_id INT,idcoin INT,time INT,amount DOUBLE,fee DOUBLE,tx VARCHAR(128),memoid VARCHAR(128),completed TINYINT) ENGINE=InnoDB',
    'CREATE TABLE settings(param VARCHAR(255) PRIMARY KEY,value TEXT) ENGINE=InnoDB',
    file_get_contents(dirname(__DIR__,2).'/sql/2026-12-04-central-wallet-payouts.sql'),
    file_get_contents(dirname(__DIR__,2).'/sql/2026-12-15-central-wallet-automation.sql'),
] as $sql) $db->createCommand($sql)->execute();
$sender='0x'.str_repeat('f',40);
$db->createCommand()->batchInsert('coins',['id','symbol','payout_min'],[[9,'USDT',0.5],[2,'OTHER',0]])->execute();
$accounts=[];foreach ([1=>[9,0,5,null],2=>[9,0,3,10],3=>[9,0,0.4,null],4=>[2,0,100,null],5=>[9,1,100,null],6=>[9,0,100,null],7=>[9,0,100,null],8=>[9,0,2,null],9=>[9,0,10,null],10=>[9,0,0.999999999,null]] as $id=>[$coin,$locked,$amount,$threshold]) {
    $accounts[]=[$id,$coin,$locked,$amount,$id===6?'invalid':($id===7?$sender:'0x'.str_pad(dechex($id),40,'0',STR_PAD_LEFT)),$threshold];
}
$db->createCommand()->batchInsert('accounts',['id','coinid','is_locked','balance','username','payout_threshold'],$accounts)->execute();
$db->createCommand()->insert('payouts',['account_id'=>8,'idcoin'=>9,'time'=>time(),'amount'=>1,'completed'=>1])->execute();
$db->createCommand()->batchInsert('settings',['param','value'],[
    ['safetrade-withdraw_usdt_address',$sender],['safetrade-withdraw_usdt_blockchain_key','bsc-tokens'],['safetrade-usdt_payout_enabled','0'],
])->execute();
class AutoFakeRpc extends BscPayoutRpc {
    public string $state='pending'; public $onPreview=null;
    public function preview(string $sender,string $recipient,string $amount):array {
        if ($this->onPreview) { $call=$this->onPreview; $this->onPreview=null; $call(); }
        return ['amount'=>$amount,'amount_atoms'=>self::atoms($amount),'nonce'=>'0','estimated_fee_bnb'=>'0.000003',
            'transaction'=>['from'=>$sender,'to'=>self::USDT_CONTRACT,'chainId'=>'0x38','value'=>'0x0','nonce'=>'0x0','gasPrice'=>'0x1','gas'=>'0xfde8','data'=>self::transferData($recipient,self::atoms($amount))]];
    }
    public function verify(array $intent,int $required=12):array {
        return ['state'=>$this->state,'confirmations'=>$this->state==='confirmed'?12:3,'block'=>100,'fee_bnb'=>'0.000002','error'=>null];
    }
    public function nonceUnused(string $sender,string $nonce):bool { return true; }
}
class AutoFakeSigner extends CentralKeystoreSigner {
    public int $calls=0; public bool $ready=true; public bool $fail=false;
    public function mode():string { return 'keystore'; }
    public function status():array { return ['mode'=>'keystore','ready'=>$this->ready,'error'=>$this->ready?null:'Unavailable test signer']; }
    public function sign(array $intent,array $transaction):array {
        ++$this->calls; if ($this->fail) throw new RuntimeException('Simulated offline-signing failure');
        return ['raw_transaction'=>'0x'.str_repeat('ab',180),'tx_hash'=>'0x'.str_pad(dechex($intent['id']),64,'0',STR_PAD_LEFT)];
    }
}
class AutoFakeBroadcaster extends BscTransactionBroadcaster {
    public array $sent=[]; public bool $failOnce=false;
    public function __construct(private Connection $db) {}
    public function send(string $raw,string $hash):string {
        $row=$this->db->createCommand('SELECT * FROM central_wallet_payouts WHERE tx_hash=:hash',[':hash'=>$hash])->queryOne();
        autoCheck(!$this->db->getTransaction() && $row && $row['raw_transaction']===$raw && $row['status']==='signed','Signed intent is durable before broadcast');
        $this->sent[]=[$raw,$hash];
        if ($this->failOnce) { $this->failOnce=false; throw new RuntimeException('Simulated lost response'); }
        return $hash;
    }
}
$checks=0;
function autoCheck(bool $ok,string $message):void { global $checks; ++$checks; if (!$ok) throw new RuntimeException($message); }
function autoThrows(callable $fn):void { try {$fn();} catch (Throwable $e) {autoCheck(true,'Rejected');return;} autoCheck(false,'Expected rejection'); }
function autoJournal(int $id):array { global $db;return $db->createCommand('SELECT * FROM central_wallet_payouts WHERE id=:id',[':id'=>$id])->queryOne(); }
function autoCount():int {global $db;return (int)$db->createCommand('SELECT COUNT(*) FROM central_wallet_payouts')->queryScalar();}
$rpc=new AutoFakeRpc();$signer=new AutoFakeSigner();$send=new AutoFakeBroadcaster($db);
$payouts=new CentralPayoutService($db,$rpc,$signer,$send);$auto=new CentralPayoutAutomationService($db,$payouts);
autoCheck($auto->policy()['mode']==='off','Installation defaults to disabled');
$auto->save('off','1',60,0,false,1);
autoCheck($auto->run()['state']==='disabled' && autoCount()===0 && !$signer->calls && !$send->sent,'Disabled worker cannot prepare or send');
$plan=$auto->plan();
autoCheck(array_column($plan['eligible'],'id')==[1,9],'Minimum, personal threshold, coin threshold, cooldown, address and lock filters');
autoCheck(autoCount()===0 && !$signer->calls,'Read-only planning creates no reservations or signatures');
autoThrows(fn()=>$auto->save('automatic','1',60,1,false,1));
autoThrows(fn()=>$auto->save('prepare','1',60,0,false,1));
foreach (['0','-1','1e-3','0.000000001'] as $bad) autoThrows(fn()=>$auto->save('off',$bad,60,1,false,1));
$auto->save('prepare','1',60,1,false,1);
$r=$auto->run();$id=$r['intent']['id'];
autoCheck($r['state']==='waiting_approval' && autoJournal($id)['origin']==='automatic','Preparation mode creates an approval entry');
autoCheck(!$signer->calls && !$send->sent && autoJournal($id)['raw_transaction']===null,'Preparation mode never signs or broadcasts');
$auto->run();autoCheck(autoCount()===1,'Repeated ticks do not duplicate a reservation');
autoThrows(fn()=>$payouts->prepare(9));
$auto->save('off','1',60,2,false,1);$auto->run();
autoCheck(autoCount()===1 && !$send->sent,'Disabling preserves the unsigned entry without sending it');
$signer->ready=false;autoThrows(fn()=>$auto->save('automatic','1',60,3,true,1));$signer->ready=true;
$auto->save('automatic','1',60,3,true,1);
$signer->fail=true;$r=$auto->run();$signer->fail=false;
autoCheck($r['state']==='blocked' && autoJournal($id)['status']==='prepared' && !$send->sent,'Signing failure leaves unsigned reservation and balances intact');
$send->failOnce=true;$r=$auto->run();$signed=autoJournal($id);$calls=$signer->calls;
autoCheck($r['state']==='signed' && $signed['tx_hash'] && $signed['active_sender']!==null,'Lost response retains signed intent and reservation');
$r=$auto->run();
autoCheck($r['state']==='submitted' && $signer->calls===$calls && $send->sent[0]===$send->sent[1],'Retry reuses the exact saved transaction without signing twice');
autoCheck($auto->run()['state']==='awaiting_confirmation' && autoCount()===1,'Pending confirmation prevents another payment');
$db->createCommand('UPDATE accounts SET is_locked=1 WHERE id=9')->execute();$rpc->state='confirmed';$auto->run();
autoCheck(autoJournal($id)['status']==='confirmed' && (float)$db->createCommand('SELECT balance FROM accounts WHERE id=1')->queryScalar()===0.0,'Only confirmed receipt settles the miner balance');
$paid=(int)$db->createCommand('SELECT COUNT(*) FROM payouts')->queryScalar();$auto->run();
autoCheck((int)$db->createCommand('SELECT COUNT(*) FROM payouts')->queryScalar()===$paid,'Confirmed payment settles once');
$manual=$payouts->prepare(2);$before=count($send->sent);
autoCheck($auto->run()['state']==='waiting_manual' && count($send->sent)===$before,'Automation does not send a manual prepared payout');
$payouts->cancel($manual['id'],true);
$db->createCommand('UPDATE accounts SET is_locked=0 WHERE id=9')->execute();
$auto->save('prepare','1',60,4,false,1);$r=$auto->run();$id=$r['intent']['id'];
$db->createCommand('UPDATE accounts SET payout_threshold=20 WHERE id=9')->execute();
$auto->save('automatic','1',60,5,true,1);
autoCheck($auto->run()['state']==='review' && count($send->sent)===$before,'Changed minimum retains the unsigned entry for review');
$payouts->cancel($id,true);$db->createCommand('UPDATE accounts SET payout_threshold=NULL WHERE id=9')->execute();
$other=new Connection(['dsn'=>$dsn,'username'=>getenv('CENTRAL_PAYOUT_TEST_USER') ?: 'root','password'=>getenv('CENTRAL_PAYOUT_TEST_PASSWORD') ?: '']);
// Disable from another connection during the second (signing) RPC preflight.
$auto->save('prepare','1',60,6,false,1);$r=$auto->run();$id=$r['intent']['id'];
$auto->save('automatic','1',60,7,true,1);
$rpc->onPreview=fn()=>$other->createCommand("UPDATE central_wallet_automation SET mode='off' WHERE id=1")->execute();
autoCheck($auto->run()['state']==='blocked' && autoJournal($id)['status']==='prepared' && count($send->sent)===$before,
    'Disable during signing preflight is seen by the locking policy read');
$payouts->cancel($id,true);$auto->save('automatic','1',60,8,true,1);
$rpc->onPreview=fn()=>$db->createCommand("UPDATE central_wallet_automation SET mode='off' WHERE id=1")->execute();
autoCheck($auto->run()['state']==='disabled' && count($send->sent)===$before,'Disable during preparation prevents signing and sending');
$lock='central-usdt-'.substr(hash('sha256',$dsn),0,40);
$other->createCommand('SELECT GET_LOCK(:lock,0)',[':lock'=>$lock])->queryScalar();
autoCheck($auto->run()['state']==='busy','Overlapping scheduler cannot process a second payment');
$other->createCommand('SELECT RELEASE_LOCK(:lock)',[':lock'=>$lock])->queryScalar();$other->close();
$active=$auto->plan()['active'];$payouts->cancel($active['id'],true);
$auto->save('automatic','1',60,9,true,1);$rpc->state='pending';$r=$auto->run();$failedId=$r['intent']['id'];
$rpc->state='failed';$r=$auto->run();
autoCheck($r['state']==='review' && autoJournal($failedId)['status']==='failed','Failed on-chain transfer stops for review');
$count=autoCount();$auto->run();
autoCheck(autoCount()===$count && !$auto->plan()['eligible'],'A failed recipient is not retried automatically on every tick');
class AutoBrowserSigner extends AutoFakeSigner {
    public function mode():string {return 'browser';}
    public function status():array {return ['mode'=>'browser','ready'=>false,'error'=>null];}
    public function sign(array $intent,array $transaction):array {throw new RuntimeException('Browser preparation must never use server signing');}
}
// A manual review entry permits a deliberate retry; cancelling it resumes eligibility.
$manual=$payouts->prepare(9);$payouts->cancel($manual['id'],true);
$browserPayouts=new CentralPayoutService($db,$rpc,new AutoBrowserSigner(),$send);
$browserAuto=new CentralPayoutAutomationService($db,$browserPayouts);
$browserAuto->save('prepare','1',60,10,false,1);$before=count($send->sent);$r=$browserAuto->run();
autoCheck($r['state']==='waiting_approval' && $r['intent']['signing_mode']==='browser' && count($send->sent)===$before,
    'Browser mode supports preparation without server signing');
autoThrows(fn()=>$browserAuto->save('automatic','1',60,11,true,1));
$db->createCommand("UPDATE settings SET value='1' WHERE param='safetrade-usdt_payout_enabled'")->execute();
autoCheck($browserAuto->run()['state']==='blocked' && count($send->sent)===$before,'Automatic queue cannot overlap SafeTrade payouts');
echo "OK: {$checks} central payout automation checks\n";
