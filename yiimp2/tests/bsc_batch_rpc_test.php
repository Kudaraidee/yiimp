<?php
// Recorded local EVM proof and fake transports only; never contacts a live RPC.
foreach (['BscWalletReader','BscPayoutRpc','BscBatchPayoutRpc','CentralKeystoreSigner','BscTransactionBroadcaster'] as $file) require dirname(__DIR__).'/components/rpc/'.$file.'.php';
use app\components\rpc\BscBatchPayoutRpc as Batch;
use app\components\rpc\CentralKeystoreSigner;
use app\components\rpc\BscTransactionBroadcaster;
$fixture=json_decode(file_get_contents(__DIR__.'/fixtures/usdt-batch-receipt.json'),true);
$mode='';$checks=0;$requests=[];
function batchCheck(bool $ok,string $message):void {global $checks;++$checks;if(!$ok)throw new RuntimeException($message);}
function batchThrows(callable $call):void {try{$call();}catch(Throwable $e){batchCheck(true,'Rejected');return;}batchCheck(false,'Expected rejection');}
$rpc=new Batch(Batch::DEFAULT_RPC,function($payload)use(&$mode,&$requests,$fixture){
    $tx=$fixture['transaction'];$rc=$fixture['receipt'];$latest=$fixture['latest'];$code=$fixture['code'];$block=$fixture['block'];
    if (str_starts_with($mode,'tx-')) {[$unused,$field]=explode('-',$mode,2);$tx[$field]=$field==='value'?'0x1':($field==='nonce'?'0x99':($field==='input'?'0x00':'0x'.str_repeat('a',strlen($tx[$field])-2)));}
    if ($mode==='no-tx')$tx=null;
    if ($mode==='no-receipt')$rc=null;
    if ($mode==='young')$latest=Batch::quantity((string)(hexdec($fixture['receipt']['blockNumber'])+10));
    if ($mode==='reverted')$rc['status']='0x0';
    if ($mode==='reorg')$block['hash']='0x'.str_repeat('1',64);
    if ($mode==='code')$code='0x6000';
    if ($mode==='missing')array_shift($rc['logs']);
    if ($mode==='duplicate')$rc['logs'][]=$rc['logs'][0];
    if ($mode==='extra'){$l=$rc['logs'][0];$l['topics'][2]='0x'.str_repeat('0',24).str_repeat('a',40);$rc['logs'][]=$l;}
    if ($mode==='amount')$rc['logs'][0]['data']='0x1';
    if ($mode==='removed')$rc['logs'][0]['removed']=true;
    if ($mode==='other-token')$rc['logs'][0]['address']='0x'.str_repeat('a',40);
    if ($mode==='other-sender')$rc['logs'][0]['topics'][1]='0x'.str_repeat('a',64);
    $result=[];foreach($payload as $call){
        $method=$call['method'];$requests[]=$method;
        if (str_starts_with($method,'eth_send'))throw new RuntimeException('Unexpected real-write RPC in receipt verifier');
        $value=match($method){
            'eth_chainId'=>$mode==='chain'?'0x1':'0x38','eth_getTransactionByHash'=>$tx,'eth_getTransactionReceipt'=>$rc,
            'eth_blockNumber'=>$latest,'eth_getBlockByNumber'=>$block,'eth_getBalance'=>$mode==='no-bnb'?'0x0':Batch::quantity('1000000000000000000'),
            'eth_getCode'=>strtolower($call['params'][0])===Batch::USDT_CONTRACT?'0x6000':$code,
            'eth_getTransactionCount'=>$mode==='pending-nonce'&&$call['params'][1]==='pending'?'0x999':$fixture['transaction']['nonce'],
            'eth_gasPrice'=>'0x3b9aca00','eth_estimateGas'=>$mode==='zero-gas'?'0x0':'0x7a120',
            'eth_call'=>(function()use($call,$fixture,&$mode){
                $data=$call['params'][0]['data'];$prefix=substr($data,0,10);$methods=Batch::artifact()['methods'];
                if($data==='0x'.$methods['TOKEN()'])return '0x'.str_pad(substr(Batch::USDT_CONTRACT,2),64,'0',STR_PAD_LEFT);
                if($data==='0x'.$methods['sender()'])return '0x'.str_pad(substr($fixture['sender'],2),64,'0',STR_PAD_LEFT);
                return match($prefix){'0x313ce567'=>'0x12','0xdd62ed3e'=>$mode==='no-allowance'?'0x0':Batch::quantity('1000000000000000000000'),
                    '0x70a08231'=>$mode==='no-usdt'?'0x0':Batch::quantity('1000000000000000000000'),default=>throw new RuntimeException('Unexpected call')};
            })(),default=>throw new RuntimeException('Unexpected method '.$method),
        };$result[]=['jsonrpc'=>'2.0','id'=>$call['id'],'result'=>$value];
    }return $result;
});
$items=Batch::items($fixture['items']);$intent=['sender'=>$fixture['sender'],'recipient'=>$fixture['contract'],
    'tx_hash'=>$fixture['transaction']['hash'],'nonce'=>Batch::units($fixture['transaction']['nonce'],0),
    'batch_reference'=>$fixture['reference'],'manifest_sha256'=>Batch::manifest($items),
    'batch_code_sha256'=>hash('sha256',hex2bin(substr($fixture['code'],2))),'payout_kind'=>'batch'];
batchCheck(Batch::batchData($fixture['reference'],$items)===$fixture['transaction']['input'],'ABI matches a transaction executed on the local EVM');
batchCheck($rpc->verifyBatch($intent,$items)['state']==='confirmed','Both exact transfers verify from one real-format receipt');
$preview=$rpc->previewBatch($fixture['sender'],$fixture['contract'],$fixture['reference'],$items);
batchCheck($preview['amount']==='3.75000000'&&$preview['transaction']['to']===$fixture['contract'],'One unsigned transaction covers the exact total');
foreach(['no-allowance','no-usdt','no-bnb','pending-nonce','zero-gas','code','chain'] as $mode)batchThrows(fn()=>$rpc->previewBatch($fixture['sender'],$fixture['contract'],$fixture['reference'],$items));
foreach(['no-tx','no-receipt','young','reorg'] as $mode)batchCheck($rpc->verifyBatch($intent,$items)['state']==='pending','Unfinalized receipt cannot pay: '.$mode);
$mode='reverted';batchCheck($rpc->verifyBatch($intent,$items)['state']==='failed','Reverted batch is not a successful payment');
foreach(['tx-hash','tx-from','tx-to','tx-input','tx-value','tx-nonce','code','missing','duplicate','extra','amount','removed','other-token','other-sender'] as $mode)batchCheck($rpc->verifyBatch($intent,$items)['state']==='review','Bad proof is retained for review: '.$mode);
$mode='';$bad=$intent;$bad['manifest_sha256']=str_repeat('0',64);batchCheck($rpc->verifyBatch($bad,$items)['state']==='review','Manifest must match every reserved item');
$bad=$intent;$bad['batch_code_sha256']=str_repeat('0',64);batchCheck($rpc->verifyBatch($bad,$items)['state']==='review','Historical code fingerprint must match');
foreach([[],[$items[0]],array_fill(0,51,$items[0]),[$items[0],$items[0]]] as $bad)batchThrows(fn()=>Batch::items($bad));
$bad=$items;$bad[0]['amount']='1.234567891';batchThrows(fn()=>Batch::items($bad));
$bad=$items;$bad[0]['amount_atoms']='1';batchThrows(fn()=>Batch::items($bad));
class BatchAdapterFake extends CentralKeystoreSigner {
    public array $command=[];public string $sender='';
    public function status():array{return ['mode'=>'keystore','ready'=>true,'error'=>null];}
    protected function execute(array $command):string{$this->command=$command;return json_encode(['address'=>$this->sender,'raw_transaction'=>'0x'.str_repeat('ab',3500),'tx_hash'=>'0x'.str_repeat('1',64)]);}
}
$signer=new BatchAdapterFake();$signer->sender=$fixture['sender'];$signed=$signer->signBatch($intent,$preview['transaction'],$items);
batchCheck(strlen($signed['raw_transaction'])===7002,'Bounded batch-only signer accepts a 50-wallet-sized envelope');
batchCheck($signer->command[array_search('--to',$signer->command,true)+1]===$fixture['contract'],'Signer only targets the reviewed batch contract');
$badTx=$preview['transaction'];$badTx['to']=Batch::USDT_CONTRACT;batchThrows(fn()=>$signer->signBatch($intent,$badTx,$items));
$badTx=$preview['transaction'];$badTx['data'].='00';batchThrows(fn()=>$signer->signBatch($intent,$badTx,$items));
$writes=[];$broadcaster=new BscTransactionBroadcaster(null,function($call)use(&$writes){$writes[]=$call['method'];return ['id'=>1,'result'=>$call['method']==='eth_chainId'?'0x38':'0x'.str_repeat('1',64)];});
batchCheck($broadcaster->sendBatch($signed['raw_transaction'],$signed['tx_hash'])===$signed['tx_hash'],'Explicit batch broadcaster accepts bounded larger payload');
batchThrows(fn()=>$broadcaster->send($signed['raw_transaction'],$signed['tx_hash']));
batchCheck($writes===['eth_chainId','eth_sendRawTransaction'],'Single-transfer envelope limit remains unchanged');
echo "OK: {$checks} offline batch RPC/signing checks\n";
