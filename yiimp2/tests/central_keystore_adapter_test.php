<?php
// Offline only. First generate the PUBLIC TEST KEY fixture with keystore_signer_test.py.
// php central_keystore_adapter_test.php /tmp/.../test-keystore /path/to/test/helper
$fixture = realpath($argv[1] ?? '') ?: '';
$binary = realpath($argv[2] ?? '') ?: '';
$address = '0x7e5f4552091a69125d5dfcb7b8c2659029395bdf';
if (!str_starts_with($fixture,'/tmp/') || basename($fixture) !== 'test-keystore' ||
    strtolower(json_decode(file_get_contents($fixture.'/keystore.json'),true)['address'] ?? '') !== $address) {
    throw new RuntimeException('Only the public test-key fixture in /tmp/.../test-keystore is accepted');
}
define('YIIMP_CENTRAL_PAYOUT_MODE','keystore');
define('YIIMP_CENTRAL_KEYSTORE_FILE',$fixture.'/keystore.json');
define('YIIMP_CENTRAL_PASSWORD_FILE',$fixture.'/password');
define('YIIMP_CENTRAL_SIGNER_BIN',$binary);
require dirname(__DIR__).'/components/rpc/BscWalletReader.php';
require dirname(__DIR__).'/components/rpc/BscPayoutRpc.php';
require dirname(__DIR__).'/components/rpc/BscBatchPayoutRpc.php';
require dirname(__DIR__).'/components/rpc/CentralKeystoreSigner.php';
require dirname(__DIR__).'/components/rpc/BscTransactionBroadcaster.php';
use app\components\rpc\BscPayoutRpc;
use app\components\rpc\CentralKeystoreSigner;
use app\components\rpc\BscTransactionBroadcaster;
$checks=0;
function adapterCheck(bool $passed,string $message):void{global $checks;++$checks;if(!$passed)throw new RuntimeException($message);}
function adapterThrows(callable $callback):void{
    try{$callback();}catch(Throwable $e){adapterCheck(true,'rejected');return;}adapterCheck(false,'Expected rejection');
}
$signer=new CentralKeystoreSigner();
adapterCheck($signer->status()['ready'],'Only fixture file permissions are checked during status');
chmod($fixture.'/keystore.json',0644);adapterCheck(!$signer->status()['ready'],'Reject permissive keystore files');chmod($fixture.'/keystore.json',0600);
$intent=['sender'=>$address,'recipient'=>'0x'.str_repeat('2',40),'amount_atoms'=>'10000000000','nonce'=>'0'];
$transaction=['from'=>$address,'to'=>BscPayoutRpc::USDT_CONTRACT,'chainId'=>'0x38','nonce'=>'0x0',
    'value'=>'0x0','data'=>BscPayoutRpc::transferData($intent['recipient'],$intent['amount_atoms']),'gasPrice'=>'0x2faf080','gas'=>'0xfde8'];
$signed=$signer->sign($intent,$transaction);
adapterCheck(preg_match('/^0x[0-9a-f]{64}$/D',$signed['tx_hash'])===1,'Real subprocess signs the public test fixture');
adapterCheck(array_keys($signed)===['raw_transaction','tx_hash'],'Adapter exposes no private key or password');
foreach (['chainId'=>'0x1','from'=>'0x'.str_repeat('3',40),'to'=>'0x'.str_repeat('3',40),
    'value'=>'0x1','nonce'=>'0x1','data'=>'0xa9059cbb'] as $field=>$value) {
    $bad=$transaction;$bad[$field]=$value;adapterThrows(fn()=>$signer->sign($intent,$bad));
}
$raw=$signed['raw_transaction'];$hash=$signed['tx_hash'];$mode='ok';$writes=0;
$broadcaster=new BscTransactionBroadcaster(null,function($request)use(&$mode,&$writes,$raw,$hash){
    if($request['method']==='eth_chainId')return ['id'=>1,'result'=>$mode==='wrong-chain'?'0x1':'0x38'];
    adapterCheck($request['method']==='eth_sendRawTransaction' && $request['params']===[$raw],'Broadcasts only saved exact signed bytes');
    ++$writes;
    if($mode==='offline')throw new RuntimeException('Simulated network failure');
    if($mode==='known')return ['id'=>1,'error'=>['code'=>-32000,'message'=>'already known']];
    if($mode==='rejected')return ['id'=>1,'error'=>['code'=>-32000,'message'=>'nonce too low']];
    return ['id'=>$mode==='wrong-id'?2:1,'result'=>$mode==='wrong-hash'?'0x'.str_repeat('f',64):$hash];
});
adapterCheck($broadcaster->send($raw,$hash)===$hash,'Accept matching hash through mocked RPC');
$mode='wrong-chain';$before=$writes;adapterThrows(fn()=>$broadcaster->send($raw,$hash));adapterCheck($writes===$before,'Wrong chain cannot broadcast');
foreach(['offline','rejected','wrong-id','wrong-hash'] as $mode)adapterThrows(fn()=>$broadcaster->send($raw,$hash));
$mode='known';adapterCheck($broadcaster->send($raw,$hash)===$hash,'Already-known transaction keeps the same hash');
adapterThrows(fn()=>$broadcaster->send('malformed',$hash));
$items=[];
for($i=1;$i<=50;++$i) $items[]=['account_id'=>$i,'coin_id'=>1,
    'recipient'=>'0x'.str_pad(dechex($i+100),40,'0',STR_PAD_LEFT),'amount'=>'0.00000001'];
$batchRpc=app\components\rpc\BscBatchPayoutRpc::class;
$batch=['payout_kind'=>'batch','sender'=>$address,'recipient'=>'0x'.str_repeat('a',40),'nonce'=>'0',
    'batch_reference'=>'0x'.str_repeat('1',64),'manifest_sha256'=>$batchRpc::manifest($items),
    'batch_code_sha256'=>hash('sha256',hex2bin(substr($batchRpc::expectedCode($address),2)))];
$batchTx=$transaction;$batchTx['to']=$batch['recipient'];
$batchTx['data']=$batchRpc::batchData($batch['batch_reference'],$items);$batchTx['gas']='0x1e8480';
$batchSigned=$signer->signBatch($batch,$batchTx,$items);
adapterCheck(strlen($batchSigned['raw_transaction'])>6500 && strlen($batchSigned['raw_transaction'])<=8194,
    'Actual helper signs all 50 recipients using the public test key');
adapterCheck(preg_match('/^0x[0-9a-f]{64}$/D',$batchSigned['tx_hash'])===1,'Batch helper returns one hash');
adapterThrows(fn()=>$broadcaster->send($batchSigned['raw_transaction'],$batchSigned['tx_hash']));
echo "OK: {$checks} offline signer adapter and mocked submission checks\n";
