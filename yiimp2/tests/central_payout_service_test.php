<?php
// MySQL integration in a disposable, EMPTY database only. No live RPC or signatures.
// Set CENTRAL_PAYOUT_TEST_DSN=mysql:unix_socket=...;dbname=yiimp_central_test_NAME
// and YIIMP_TEST_VENDOR=/path/to/vendor. The caller creates/drops that database.
$dsn = getenv('CENTRAL_PAYOUT_TEST_DSN') ?: '';
if (!preg_match('/;dbname=yiimp_central_test_[a-z0-9_]+$/D', $dsn)) {
    fwrite(STDERR, "An isolated yiimp_central_test_* database is required.\n"); exit(2);
}
$vendor = getenv('YIIMP_TEST_VENDOR') ?: dirname(__DIR__).'/vendor';
require $vendor.'/autoload.php'; require $vendor.'/yiisoft/yii2/Yii.php';
require dirname(__DIR__).'/components/rpc/BscWalletReader.php';
require dirname(__DIR__).'/components/rpc/BscPayoutRpc.php';
require dirname(__DIR__).'/components/rpc/CentralKeystoreSigner.php';
require dirname(__DIR__).'/components/rpc/BscTransactionBroadcaster.php';
require dirname(__DIR__).'/services/CentralPayoutService.php';
use app\components\rpc\BscPayoutRpc;
use app\services\CentralPayoutService;
use app\components\rpc\CentralKeystoreSigner;
use app\components\rpc\BscTransactionBroadcaster;
use yii\db\Connection;
$db = new Connection(['dsn'=>$dsn,'username'=>getenv('CENTRAL_PAYOUT_TEST_USER') ?: 'root',
    'password'=>getenv('CENTRAL_PAYOUT_TEST_PASSWORD') ?: '']);
$db->open();
if ($db->createCommand('SHOW TABLES')->queryColumn()) throw new RuntimeException('Test database must be empty');
foreach ([
    'CREATE TABLE coins (id INT PRIMARY KEY,symbol VARCHAR(16),payout_min DOUBLE NULL) ENGINE=InnoDB',
    'CREATE TABLE accounts (id INT PRIMARY KEY,coinid INT,is_locked TINYINT DEFAULT 0,balance DOUBLE,username VARCHAR(128),payout_threshold DOUBLE NULL) ENGINE=InnoDB',
    'CREATE TABLE payouts (id INT AUTO_INCREMENT PRIMARY KEY,account_id INT,idcoin INT,time INT,amount DOUBLE,fee DOUBLE,tx VARCHAR(128),memoid VARCHAR(128),completed TINYINT) ENGINE=InnoDB',
    'CREATE TABLE settings (param VARCHAR(255) PRIMARY KEY,value TEXT) ENGINE=InnoDB',
    file_get_contents(dirname(__DIR__,2).'/sql/2026-12-04-central-wallet-payouts.sql'),
    file_get_contents(dirname(__DIR__,2).'/sql/2026-12-04-central-wallet-signing.sql'),
    file_get_contents(dirname(__DIR__,2).'/sql/2026-12-15-central-wallet-automation.sql'),
] as $sql) $db->createCommand($sql)->execute();
$sender='0xf44ebc5feaf6741d3bff256bfd44678db4500692';
$recipient='0xee018ccd95c6ba79b4e50694eff1ea6ce576012f';
$db->createCommand()->batchInsert('coins',['id','symbol'],[[9,'USDT'],[1,'TLS']])->execute();
$db->createCommand()->batchInsert('accounts',['id','coinid','balance','username','is_locked'],[
    [19,9,'0.046078420502563',$recipient,0],[20,9,'10','0x'.str_repeat('a',40),0],
    [21,9,'0.00000001','0x'.str_repeat('b',40),0],[22,1,'5','0x'.str_repeat('c',40),0],
    [23,9,'5','not-an-address',0],[24,9,'5','0x'.str_repeat('d',40),1],
])->execute();
$db->createCommand()->batchInsert('settings',['param','value'],[
    ['safetrade-withdraw_usdt_address',$sender],['safetrade-withdraw_usdt_blockchain_key','bsc-tokens'],['safetrade-usdt_payout_enabled','0'],
])->execute();
class CentralFakePayoutRpc extends BscPayoutRpc {
    public string $state='pending'; public bool $unused=true; public bool $offline=false; public string $fee='0.000003';
    public function preview(string $sender,string $recipient,string $amount):array {
        if (!$this->unused) throw new RuntimeException('Pending nonce');
        return ['amount'=>$amount,'amount_atoms'=>self::atoms($amount),'nonce'=>'0','estimated_fee_bnb'=>$this->fee,
            'transaction'=>['from'=>$sender,'to'=>self::USDT_CONTRACT,'chainId'=>'0x38','value'=>'0x0','nonce'=>'0x0',
                'gasPrice'=>'0x2faf080','gas'=>'0xfde8','data'=>self::transferData($recipient,self::atoms($amount))]];
    }
    public function verify(array $intent,int $required=12):array {
        if ($this->offline) throw new RuntimeException('RPC unavailable');
        return ['state'=>$this->state,'confirmations'=>$this->state==='pending'?3:12,'block'=>100,'fee_bnb'=>'0.0000026',
            'error'=>in_array($this->state,['review','failed'])?'Simulated '.$this->state:null];
    }
    public function nonceUnused(string $sender,string $nonce):bool{return $this->unused;}
}
class CentralBrowserTestSigner extends CentralKeystoreSigner {
    // The test launcher may load a runtime configured for real server signing.
    // Browser-mode fixtures must never inherit that mode or touch its wallet.
    public function mode():string{return 'browser';}
    public function status():array{return ['mode'=>'browser','ready'=>false,'error'=>null];}
    public function sign(array $intent,array $transaction):array{throw new RuntimeException('Browser test must never invoke signing');}
}
$rpc=new CentralFakePayoutRpc();$service=new CentralPayoutService($db,$rpc,new CentralBrowserTestSigner());$checks=0;
function serviceCheck(bool $ok,string $message):void{global $checks;++$checks;if(!$ok)throw new RuntimeException($message);}
function serviceThrows(callable $callback):void{
    try{$callback();}catch(Throwable $e){serviceCheck(true,'rejected');return;}serviceCheck(false,'Expected rejection');
}
function countPaid():int{global $db;return (int)$db->createCommand('SELECT COUNT(*) FROM payouts')->queryScalar();}
function balance(int $id):string{global $db;return (string)$db->createCommand('SELECT CAST(balance AS DECIMAL(36,18)) FROM accounts WHERE id=:id',[':id'=>$id])->queryScalar();}
function journal(int $id):array{global $db;return $db->createCommand('SELECT * FROM central_wallet_payouts WHERE id=:id',[':id'=>$id])->queryOne();}
$set = fn($key,$value)=>$db->createCommand()->update('settings',['value'=>$value],['param'=>'safetrade-'.$key])->execute();
foreach([22,23,24,999] as $id) serviceThrows(fn()=>$service->prepare($id));
$set('usdt_payout_enabled','1');serviceThrows(fn()=>$service->prepare(19));$set('usdt_payout_enabled','0');
$set('withdraw_usdt_blockchain_key','ethereum');serviceThrows(fn()=>$service->prepare(19));$set('withdraw_usdt_blockchain_key','bsc-tokens');
$intent=$service->prepare(19);$id=$intent['id'];$before=balance(19);
serviceCheck($intent['amount']==='0.04607842','Truncate dust conservatively');
serviceCheck(countPaid()===0 && balance(19)===$before,'Preparation does not debit or mark paid');
serviceThrows(fn()=>$service->prepare(19));serviceThrows(fn()=>$service->prepare(20));
serviceCheck(count($service->overview()['intents'])===1,'Unique reservations');
serviceThrows(fn()=>$service->cancel($id,false));$rpc->unused=false;serviceThrows(fn()=>$service->cancel($id,true));$rpc->unused=true;
$hash='0x'.str_repeat('1',64);$row=$service->submit($id,$hash);
serviceCheck($row['status']==='submitted' && $row['confirmations']===3,'Pending hash stored');
serviceCheck(countPaid()===0 && balance(19)===$before,'Pending does not debit');
serviceThrows(fn()=>$service->cancel($id,true));serviceThrows(fn()=>$service->submit($id,'0x'.str_repeat('2',64)));
$rpc->offline=true;serviceThrows(fn()=>$service->reconcile($id));$rpc->offline=false;
serviceCheck(journal($id)['active_sender']===$sender && countPaid()===0,'RPC outage retains reservation and balance');
$rpc->state='review';$service->reconcile($id);
serviceCheck(journal($id)['status']==='review' && journal($id)['active_sender']===$sender && countPaid()===0,'Mismatch requires review, no debit');
$db->createCommand('UPDATE accounts SET balance=balance+5 WHERE id=19')->execute();
$rpc->state='confirmed';$row=$service->reconcile($id);
serviceCheck($row['status']==='confirmed' && countPaid()===1,'Confirmed receipt creates one paid row');
serviceCheck(bccomp(balance(19),'5',8)===0,'Settlement preserves earnings added after preparation');
$paid=$db->createCommand('SELECT * FROM payouts')->queryOne();
serviceCheck($paid['tx']===$hash && $paid['memoid']==='bsc-central' && (int)$paid['completed']===1 && (float)$paid['fee']===0.0,'Correct explorer hash and zero USDT fee');
$service->reconcile($id);$service->submit($id,$hash);
serviceCheck(countPaid()===1 && bccomp(balance(19),'5',8)===0,'Repeated confirmations are idempotent');
serviceCheck(journal($id)['active_sender']===null && journal($id)['payout_id']==$paid['id'],'Confirmed releases reservation');
$next=$service->prepare(20);serviceThrows(fn()=>$service->submit($next['id'],$hash));
serviceCheck(journal($next['id'])['tx_hash']===null,'Duplicate hash rejected atomically');
$service->cancel($next['id'],true);serviceCheck(journal($next['id'])['status']==='cancelled','Unsigned cancellation releases reservation');
$next=$service->prepare(20);$rpc->state='failed';$service->submit($next['id'],'0x'.str_repeat('2',64));
serviceCheck(balance(20)==='10.000000000000000000' && countPaid()===1 && journal($next['id'])['active_sender']===null,'Reverted transfer never debits');
$next=$service->prepare(20);$db->createCommand('UPDATE accounts SET balance=1 WHERE id=20')->execute();
$rpc->state='confirmed';$service->submit($next['id'],'0x'.str_repeat('3',64));
serviceCheck(journal($next['id'])['status']==='review' && countPaid()===1 && journal($next['id'])['active_sender']===$sender,'Insufficient ledger balance retains review reservation');
// Restore funds to test retrying settlement after ledger review.
$db->createCommand('UPDATE accounts SET balance=10 WHERE id=20')->execute();
// Force a failure AFTER the payouts INSERT, proving all ledger writes roll back together.
$db->createCommand("CREATE TRIGGER central_test_rollback BEFORE UPDATE ON accounts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated failure'")->execute();
serviceThrows(fn()=>$service->reconcile($next['id']));
serviceCheck(countPaid()===1 && journal($next['id'])['status']==='review' && balance(20)==='10.000000000000000000','Atomic settlement rollback');
$db->createCommand('DROP TRIGGER central_test_rollback')->execute();$service->reconcile($next['id']);
serviceCheck(countPaid()===2 && bccomp(balance(20),'0',18)===0,'Review can settle once after account repair');
$tiny=$service->prepare(21);$service->submit($tiny['id'],'0x'.str_repeat('4',64));
serviceCheck(countPaid()===3 && bccomp(balance(21),'0',18)===0,'Smallest ledger amount settles without scientific notation errors');

class CentralFakeKeystoreSigner extends CentralKeystoreSigner {
    public int $calls=0; public bool $fail=false; public bool $ready=true;
    public function mode():string{return 'keystore';}
    public function status():array{return ['mode'=>'keystore','ready'=>$this->ready,'error'=>$this->ready?null:'Not configured'];}
    public function sign(array $intent,array $transaction):array {
        ++$this->calls;if($this->fail)throw new RuntimeException('Cannot unlock test fixture');
        return ['raw_transaction'=>'0x'.str_repeat('ab',180),'tx_hash'=>'0x'.str_repeat('5',64)];
    }
}
$signer=new CentralFakeKeystoreSigner();$sent=[];$ambiguous=true;
$broadcaster=new BscTransactionBroadcaster(null,function($request)use(&$sent,&$ambiguous,$db){
    if($request['method']==='eth_chainId')return ['id'=>1,'result'=>'0x38'];
    $row=$db->createCommand("SELECT * FROM central_wallet_payouts WHERE tx_hash=:hash",[':hash'=>'0x'.str_repeat('5',64)])->queryOne();
    serviceCheck(!$db->getTransaction() && $row && $row['status']==='signed' && $row['raw_transaction']===$request['params'][0],
        'Signed bytes and hash committed BEFORE broadcast');
    $sent[]=$request['params'][0];
    if($ambiguous)throw new RuntimeException('Submission response lost');
    return ['id'=>1,'result'=>'0x'.str_repeat('5',64)];
});
$server=new CentralPayoutService($db,$rpc,$signer,$broadcaster);$rpc->state='pending';
$signer->ready=false;serviceThrows(fn()=>$server->prepare(19));$signer->ready=true;
$next=$server->prepare(19);$id=$next['id'];$amount=$next['amount'];$before=balance(19);
serviceCheck($next['signing_mode']==='keystore' && !isset($next['transaction']),'Server mode does not expose unsigned transaction for browser signing');
serviceThrows(fn()=>$server->submit($id,'0x'.str_repeat('6',64)));
serviceThrows(fn()=>$server->payWithKeystore($id,$recipient,'1.00000000'));
serviceThrows(fn()=>$server->payWithKeystore($id,'0x'.str_repeat('a',40),$amount));
serviceCheck($signer->calls===0 && !$sent,'Recipient and amount must be explicitly confirmed before any signing');
$rpc->fee='0.000004';serviceThrows(fn()=>$server->payWithKeystore($id,$recipient,$amount));$rpc->fee='0.000003';
$rpc->unused=false;serviceThrows(fn()=>$server->payWithKeystore($id,$recipient,$amount));$rpc->unused=true;
serviceCheck($signer->calls===0 && !$sent,'Changed gas cap or pending nonce cannot sign or broadcast');
$signer->fail=true;serviceThrows(fn()=>$server->payWithKeystore($id,$recipient,$amount));$signer->fail=false;
serviceCheck(journal($id)['status']==='prepared' && journal($id)['raw_transaction']===null && countPaid()===3,'Signing errors roll back safely before any submission');
$signed=$server->payWithKeystore($id,$recipient,$amount);
serviceCheck($signed['status']==='signed' && $signed['tx_hash']==='0x'.str_repeat('5',64),'Ambiguous submission preserves signed status and exact hash');
serviceCheck(balance(19)===$before && countPaid()===3 && journal($id)['active_sender']===$sender,'Ambiguous submission retains reservation, no balance debit');
serviceCheck(!isset($signed['raw_transaction']) && !isset($server->overview()['intents'][0]['raw_transaction']),'Signed bytes never enter API responses');
serviceThrows(fn()=>$server->cancel($id,true));
$server->reconcile($id);serviceCheck(journal($id)['status']==='signed','Polling never triggers a broadcast or loses retry state');
$ambiguous=false;$signCalls=$signer->calls;$server->payWithKeystore($id,$recipient,$amount);
serviceCheck($signer->calls===$signCalls && count($sent)===2 && $sent[0]===$sent[1],'Retry reuses identical signed bytes without another signature');
serviceCheck(journal($id)['status']==='submitted' && countPaid()===3,'Accepted submission still waits before debit');
$server->payWithKeystore($id,$recipient,$amount);serviceCheck(count($sent)===2 && $signer->calls===$signCalls,'Repeated submitted confirmation neither signs nor sends again');
$rpc->state='confirmed';$server->reconcile($id);$server->reconcile($id);
serviceCheck(countPaid()===4 && bccomp(balance(19),'0',8)===0,'Keystore receipt settles once after on-chain confirmation');
$server->payWithKeystore($id,$recipient,$amount);serviceCheck(count($sent)===2,'Confirmed payout cannot send again');
echo "OK: {$checks} central payout MySQL checks (isolated database)\n";
