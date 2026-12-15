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
require dirname(__DIR__).'/components/rpc/BscBatchPayoutRpc.php';
require dirname(__DIR__).'/services/CentralBatchPayoutService.php';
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
    file_get_contents(dirname(__DIR__,2).'/sql/2026-12-15-central-wallet-batches.sql'),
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
class LedgerBatchRpc extends app\components\rpc\BscBatchPayoutRpc {
 public string $state='pending';public bool $unused=true;
 public function inspectContract(string $sender,string $contract):array {
  if(strtolower($contract)!=='0x'.str_repeat('2',40))throw new RuntimeException('Unrecognized test contract');
  return ['contract'=>strtolower($contract),'code_sha256'=>hash('sha256',hex2bin(substr(self::expectedCode($sender),2))),'allowance_atoms'=>'1000000000000000000000'];
 }
 public function previewBatch(string $sender,string $contract,string $reference,array $items):array {
  $items=self::items($items);$total='0.00000000';foreach($items as $i)$total=bcadd($total,$i['amount'],8);
  $verified=$this->inspectContract($sender,$contract);
  return ['amount'=>$total,'amount_atoms'=>self::atoms($total),'nonce'=>'0','estimated_fee_bnb'=>'0.000003','batch_code_sha256'=>$verified['code_sha256'],
   'transaction'=>['from'=>$sender,'to'=>$contract,'chainId'=>'0x38','value'=>'0x0','nonce'=>'0x0','gasPrice'=>'0x1','gas'=>'0x7a120','data'=>self::batchData($reference,$items)]];
 }
 public function preview(string $sender,string $recipient,string $amount):array {
  return ['amount'=>$amount,'amount_atoms'=>self::atoms($amount),'nonce'=>'0','estimated_fee_bnb'=>'0.000003',
   'transaction'=>['from'=>$sender,'to'=>self::USDT_CONTRACT,'chainId'=>'0x38','value'=>'0x0','nonce'=>'0x0','gasPrice'=>'0x1','gas'=>'0x7a120','data'=>self::transferData($recipient,self::atoms($amount))]];
 }
 public function verifyBatch(array $intent,array $items,int $required=12):array {
  return ['state'=>$this->state,'confirmations'=>$this->state==='pending'?3:12,'block'=>100,'fee_bnb'=>'0.000002','error'=>in_array($this->state,['review','failed'])?'Simulated review or revert':null];
 }
 public function nonceUnused(string $sender,string $nonce):bool{return $this->unused;}
}
class LedgerBatchSigner extends app\components\rpc\CentralKeystoreSigner {
 public string $testMode='keystore';public int $calls=0;public bool $fail=false;
 public function mode():string{return $this->testMode;}
 public function status():array{return ['mode'=>$this->testMode,'ready'=>$this->testMode==='keystore','error'=>null];}
 public function signBatch(array $intent,array $transaction,array $items):array {
  ++$this->calls;if($this->fail)throw new RuntimeException('Simulated signing failure');
  checkBatchLedger($intent['manifest_sha256']===app\components\rpc\BscBatchPayoutRpc::manifest($items),'Signer receives immutable complete manifest');
  return ['raw_transaction'=>'0x'.str_repeat('ab',1800),'tx_hash'=>'0x'.str_pad(dechex($intent['id']),64,'0',STR_PAD_LEFT)];
 }
}
class LedgerBatchBroadcaster extends app\components\rpc\BscTransactionBroadcaster {
 public array $sent=[];public bool $failOnce=false;
 public function __construct(private yii\db\Connection $db){}
 public function sendBatch(string $raw,string $hash):string {
  $row=$this->db->createCommand('SELECT status,raw_transaction FROM central_wallet_payouts WHERE tx_hash=:hash',[':hash'=>$hash])->queryOne();
  checkBatchLedger(!$this->db->getTransaction()&&$row['status']==='signed'&&$row['raw_transaction']===$raw,'Batch bytes and hash durable before broadcast');
  $this->sent[]=[$raw,$hash];if($this->failOnce){$this->failOnce=false;throw new RuntimeException('Simulated lost response');}return $hash;
 }
}
$checks=0;
function checkBatchLedger(bool $ok,string $message):void{global $checks;++$checks;if(!$ok)throw new RuntimeException($message);}
function rejectBatchLedger(callable $fn):void{try{$fn();}catch(Throwable $e){checkBatchLedger(true,'Rejected');return;}checkBatchLedger(false,'Expected rejection');}
function batchParent(int $id):array{global $db;return $db->createCommand('SELECT * FROM central_wallet_payouts WHERE id=:id',[':id'=>$id])->queryOne();}
function batchReservations():int{global $db;return (int)$db->createCommand('SELECT COUNT(*) FROM central_wallet_account_reservations')->queryScalar();}
function batchPaid():int{global $db;return (int)$db->createCommand("SELECT COUNT(*) FROM payouts WHERE memoid='bsc-batch'")->queryScalar();}
function batchBalance(int $id):string{global $db;return (string)$db->createCommand('SELECT CAST(balance AS DECIMAL(36,18)) FROM accounts WHERE id=:id',[':id'=>$id])->queryScalar();}
function payLedgerBatch($svc,int $id):array{$r=batchParent($id);return $svc->pay($id,$r['recipient'],$r['amount'],$r['manifest_sha256']);}
$rpc=new LedgerBatchRpc();$signer=new LedgerBatchSigner();$broadcast=new LedgerBatchBroadcaster($db);
$batch=new app\services\CentralBatchPayoutService($db,$rpc,$signer,$broadcast);$single=new CentralPayoutService($db,$rpc,$signer,$broadcast);
$contract='0x'.str_repeat('2',40);$batch->configure(false,20,$contract,0,false,1);
foreach([[1],[1,1],[1,999],[1,4],[1,5],[1,6],[1.5,9]] as $ids)rejectBatchLedger(fn()=>$batch->prepare($ids));
$r=$batch->prepare([9,1]);$id=(int)$r['id'];
checkBatchLedger($r['amount']==='15.00000000'&&$r['recipient_count']===2&&array_column($r['items'],'account_id')==[1,9],'Selected balances form one ordered batch');
checkBatchLedger(batchReservations()===2&&batchPaid()===0&&batchBalance(1)==='5.000000000000000000','Preparation reserves accounts without debiting balances');
rejectBatchLedger(fn()=>$batch->prepare([1,2]));rejectBatchLedger(fn()=>$single->prepare(2));
$db->createCommand("UPDATE settings SET value=:sender WHERE param='safetrade-withdraw_usdt_address'",[':sender'=>'0x'.str_repeat('e',40)])->execute();
rejectBatchLedger(fn()=>$single->prepare(1));
$db->createCommand("UPDATE settings SET value=:sender WHERE param='safetrade-withdraw_usdt_address'",[':sender'=>$sender])->execute();
rejectBatchLedger(fn()=>$batch->cancel($id,false));$rpc->unused=false;rejectBatchLedger(fn()=>$batch->cancel($id,true));$rpc->unused=true;
$batch->cancel($id,true);checkBatchLedger(batchReservations()===0&&batchParent($id)['status']==='cancelled','Unsigned cancellation releases every batch account');
$legacy=$single->prepare(1);$single->cancel($legacy['id'],true);checkBatchLedger(batchReservations()===0,'Single payout still works after batch cancellation');
$r=$batch->prepare([1,9]);$id=(int)$r['id'];
rejectBatchLedger(fn()=>$batch->pay($id,$contract,$r['amount'],str_repeat('0',64)));
$signer->fail=true;rejectBatchLedger(fn()=>payLedgerBatch($batch,$id));$signer->fail=false;
checkBatchLedger(batchParent($id)['status']==='prepared'&&batchParent($id)['raw_transaction']===null&&batchReservations()===2,'Signing failure rolls back safely and retains reservations');
$broadcast->failOnce=true;$r=payLedgerBatch($batch,$id);$calls=$signer->calls;
checkBatchLedger($r['status']==='signed'&&count($broadcast->sent)===1,'Ambiguous submission retains exactly one signed transaction');
$r=payLedgerBatch($batch,$id);
checkBatchLedger($r['status']==='submitted'&&$signer->calls===$calls&&$broadcast->sent[0]===$broadcast->sent[1],'Retry sends identical saved bytes without a second signature');
rejectBatchLedger(fn()=>$batch->cancel($id,true));$batch->reconcile($id);
checkBatchLedger(batchPaid()===0&&batchBalance(1)==='5.000000000000000000','Pending batch does not debit any miner');
$rpc->state='review';$batch->reconcile($id);checkBatchLedger(batchParent($id)['status']==='review'&&batchReservations()===2,'Incomplete proof retains all reservations');
$rpc->state='confirmed';$db->createCommand('UPDATE accounts SET balance=0 WHERE id=9')->execute();$batch->reconcile($id);
checkBatchLedger(batchParent($id)['status']==='review'&&batchPaid()===0&&batchBalance(1)==='5.000000000000000000','One changed account prevents every ledger deduction');
checkBatchLedger(str_contains(batchParent($id)['error_message'],'No batch balances were deducted'),'Review explains that the entire ledger batch was retained');
$db->createCommand('UPDATE accounts SET balance=10 WHERE id=9')->execute();
$db->createCommand("CREATE TRIGGER fail_batch_second BEFORE UPDATE ON accounts FOR EACH ROW BEGIN IF OLD.id=9 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='simulated second-account failure'; END IF; END")->execute();
rejectBatchLedger(fn()=>$batch->reconcile($id));
checkBatchLedger(batchPaid()===0&&batchBalance(1)==='5.000000000000000000'&&batchReservations()===2,'Partial settlement failure rolls back all payout rows and balances');
$db->createCommand('DROP TRIGGER fail_batch_second')->execute();$r=$batch->reconcile($id);
checkBatchLedger($r['status']==='confirmed'&&batchPaid()===2&&batchReservations()===0&&bccomp(batchBalance(1),'0',18)===0&&bccomp(batchBalance(9),'0',18)===0,'All miners settle atomically after verification');
$hashes=$db->createCommand("SELECT DISTINCT tx FROM payouts WHERE memoid='bsc-batch'")->queryColumn();
checkBatchLedger(count($hashes)===1&&$hashes[0]===$r['tx_hash'],'Every child payout shares the single parent transaction ID');
$batch->reconcile($id);payLedgerBatch($batch,$id);checkBatchLedger(batchPaid()===2&&$signer->calls===$calls,'Confirmed batch is idempotent');
$r=$batch->prepare([2,8]);$id=(int)$r['id'];payLedgerBatch($batch,$id);$rpc->state='failed';$batch->reconcile($id);
checkBatchLedger(batchParent($id)['status']==='failed'&&batchReservations()===0&&batchPaid()===2&&bccomp(batchBalance(2),'3',18)===0,'Reverted batch releases reservations without deductions');
$signer->testMode='browser';$rpc->state='pending';$r=$batch->prepare([2,8]);$id=(int)$r['id'];$before=count($broadcast->sent);$calls=$signer->calls;
checkBatchLedger(isset($r['transaction'])&&$r['signing_mode']==='browser','Browser batch returns one unsigned transaction');
$batch->submit($id,'0x'.str_repeat('f',64));$rpc->state='confirmed';$batch->reconcile($id);
checkBatchLedger(batchPaid()===4&&$signer->calls===$calls&&count($broadcast->sent)===$before,'Browser batch settles without invoking server signing');
$signer->testMode='keystore';$db->createCommand('UPDATE accounts SET balance=CASE id WHEN 1 THEN 5 WHEN 9 THEN 10 ELSE balance END WHERE id IN(1,9)')->execute();
$db->createCommand('UPDATE payouts SET time=:old WHERE account_id IN(1,9)',[':old'=>time()-120])->execute();
$revision=(int)$db->createCommand('SELECT revision FROM central_wallet_automation WHERE id=1')->queryScalar();
$batch->configure(true,20,$contract,$revision,true,1);$auto=new CentralPayoutAutomationService($db,$single,$batch);
$auto->save('automatic','1',60,$auto->policy()['revision'],true,1);$rpc->state='pending';$before=count($broadcast->sent);$r=$auto->run();
checkBatchLedger($r['state']==='submitted'&&$r['intent']['payout_kind']==='batch'&&$r['intent']['recipient_count']===2&&count($broadcast->sent)===$before+1,'Automatic queue combines eligible miners into one transaction');
checkBatchLedger($auto->run()['state']==='awaiting_confirmation','Automatic batch waits for confirmations before advancing');
$rpc->state='confirmed';$auto->run();checkBatchLedger(batchPaid()===6&&batchReservations()===0,'Automatic batch settles every eligible account');
$auto->save('off','1',60,$auto->policy()['revision'],false,1);
checkBatchLedger($auto->run()['state']==='disabled','Automatic grouping still respects the off gate');
echo "OK: {$checks} isolated batch payout ledger checks\n";
