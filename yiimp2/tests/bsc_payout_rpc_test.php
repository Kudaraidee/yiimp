<?php
// Offline verification only: no signing, broadcast, private keys or live balances.
require dirname(__DIR__) . '/components/rpc/BscWalletReader.php';
require dirname(__DIR__) . '/components/rpc/BscPayoutRpc.php';
use app\components\rpc\BscPayoutRpc;
$checks = 0;
function payoutCheck(bool $ok, string $message): void {
    global $checks; ++$checks; if (!$ok) throw new RuntimeException($message);
}
function payoutThrows(callable $callback): void {
    try { $callback(); } catch (Throwable $e) { payoutCheck(true, 'rejected'); return; }
    payoutCheck(false, 'Expected rejection');
}
$sender = '0xf44ebc5feaf6741d3bff256bfd44678db4500692';
$recipient = '0xee018ccd95c6ba79b4e50694eff1ea6ce576012f';
$hash = '0x' . str_repeat('1',64); $blockHash = '0x' . str_repeat('2',64);
$amount = '0.04607842'; $atoms = BscPayoutRpc::atoms($amount);
payoutCheck($atoms === '46078420000000000', 'Exact 18 decimal USDT atoms');
payoutCheck(BscPayoutRpc::atoms('0.00000001') === '10000000000', 'Small payout precision');
payoutCheck(BscPayoutRpc::quantity('0') === '0x0', 'Zero quantity');
payoutCheck(BscPayoutRpc::units(BscPayoutRpc::quantity(str_repeat('9',77)),0) === str_repeat('9',77), 'Large quantity round trip');
foreach (['0','-1','1e-8','0.000000001','1.000000000','nan'] as $bad) payoutThrows(fn()=>BscPayoutRpc::atoms($bad));
payoutThrows(fn()=>BscPayoutRpc::quantity(str_repeat('9',78)));
payoutThrows(fn()=>BscPayoutRpc::transferData('invalid',$atoms));
$intent = ['sender'=>$sender,'recipient'=>$recipient,'amount_atoms'=>$atoms,'nonce'=>'0','tx_hash'=>$hash];
$transaction = ['hash'=>$hash,'from'=>$sender,'to'=>BscPayoutRpc::USDT_CONTRACT,
    'input'=>BscPayoutRpc::transferData($recipient,$atoms),'nonce'=>'0x0','value'=>'0x0','chainId'=>'0x38',
    'blockHash'=>$blockHash,'blockNumber'=>'0x64','gasPrice'=>'0x2faf080'];
$event = ['address'=>BscPayoutRpc::USDT_CONTRACT,'topics'=>[
    '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
    '0x'.str_pad(substr($sender,2),64,'0',STR_PAD_LEFT), '0x'.str_pad(substr($recipient,2),64,'0',STR_PAD_LEFT)],
    'data'=>BscPayoutRpc::quantity($atoms)];
$receipt = ['transactionHash'=>$hash,'blockHash'=>$blockHash,'blockNumber'=>'0x64','status'=>'0x1',
    'gasUsed'=>'0xcb1c','effectiveGasPrice'=>'0x2faf080','logs'=>[$event]];
$mode = ''; $methods = [];
$rpc = new BscPayoutRpc(BscPayoutRpc::DEFAULT_RPC, function($payload) use (&$mode,&$methods,$transaction,$receipt,$blockHash) {
    $tx=$transaction; $rc=$receipt;
    switch($mode) {
        case 'wrong-sender': $tx['from']='0x'.str_repeat('3',40); break;
        case 'wrong-token': $tx['to']='0x'.str_repeat('3',40); break;
        case 'wrong-input': $tx['input']='0xa9059cbb'; break;
        case 'wrong-nonce': $tx['nonce']='0x1'; break;
        case 'wrong-value': $tx['value']='0x1'; break;
        case 'wrong-tx-chain': $tx['chainId']='0x1'; break;
        case 'wrong-tx-hash': $tx['hash']='0x'.str_repeat('3',64); break;
        case 'missing-status': unset($rc['status']); break;
        case 'failed': $rc['status']='0x0'; break;
        case 'no-event': $rc['logs']=[]; break;
        case 'duplicate-event': $rc['logs'][]=$rc['logs'][0]; break;
        case 'wrong-event-token': $rc['logs'][0]['address']='0x'.str_repeat('3',40); break;
        case 'wrong-event-recipient': $rc['logs'][0]['topics'][2]='0x'.str_repeat('0',64); break;
        case 'wrong-event-amount': $rc['logs'][0]['data']='0x1'; break;
        case 'removed-event': $rc['logs'][0]['removed']=true; break;
        case 'inconsistent-block': $tx['blockHash']='0x'.str_repeat('3',64); break;
    }
    $responses=[];
    foreach ($payload as $call) {
        $methods[]=$call['method'];
        $value=match($call['method']) {
            'eth_chainId'=>$mode==='wrong-chain'?'0x1':'0x38',
            'eth_blockNumber'=>$mode==='few-confirmations'?'0x65':'0x6f',
            'eth_getTransactionByHash'=>$mode==='missing-tx'?null:$tx,
            'eth_getTransactionReceipt'=>$mode==='pending'?null:$rc,
            'eth_getBlockByNumber'=>$mode==='reorg'?['hash'=>'0x'.str_repeat('3',64)]:['hash'=>$blockHash],
            'eth_getBalance'=>$mode==='no-bnb'?'0x0':'0x8ac7230489e80000',
            'eth_getCode'=>'0x6001',
            'eth_call'=>$call['params'][0]['data']==='0x313ce567'?'0x12':($mode==='no-usdt'?'0x0':'0x8ac7230489e80000'),
            'eth_getTransactionCount'=>$mode==='busy-nonce' && $call['params'][1]==='pending'?'0x1':'0x0',
            'eth_gasPrice'=>'0x2faf080','eth_estimateGas'=>'0xcb1c',
            default=>throw new RuntimeException('Unexpected RPC'),
        };
        $responses[]=['id'=>$call['id'],'result'=>$value];
    }
    return array_reverse($responses);
});
$confirmed=$rpc->verify($intent);
payoutCheck($confirmed['state']==='confirmed' && $confirmed['confirmations']===12, 'Requires 12 confirmations');
payoutCheck($confirmed['fee_bnb']==='0.000002599800000000', 'Exact BNB fee');
foreach (['wrong-sender','wrong-token','wrong-input','wrong-nonce','wrong-value','wrong-tx-chain','wrong-tx-hash',
    'no-event','duplicate-event','wrong-event-token','wrong-event-recipient','wrong-event-amount','removed-event'] as $mode) {
    payoutCheck($rpc->verify($intent)['state']==='review', $mode.' cannot settle');
}
foreach (['pending','missing-tx','few-confirmations','reorg','inconsistent-block'] as $mode) {
    payoutCheck($rpc->verify($intent)['state']==='pending', $mode.' cannot settle');
}
foreach (['missing-status','wrong-chain'] as $mode) payoutThrows(fn()=>$rpc->verify($intent));
$mode='failed'; payoutCheck($rpc->verify($intent)['state']==='failed', 'Reverted transaction fails');
$mode=''; $preview=$rpc->preview($sender,$recipient,$amount);
payoutCheck($preview['transaction']['chainId']==='0x38' && $preview['transaction']['to']===BscPayoutRpc::USDT_CONTRACT, 'Pinned unsigned transaction');
payoutCheck($preview['transaction']['data']===$transaction['input'], 'Exact transfer calldata');
payoutCheck($preview['estimated_fee_bnb']==='0.000003249750000000', '25 percent gas margin');
payoutCheck($rpc->nonceUnused($sender,'0'), 'Unused nonce');
foreach (['no-bnb','no-usdt','busy-nonce','wrong-chain'] as $mode) payoutThrows(fn()=>$rpc->preview($sender,$recipient,$amount));
$mode='busy-nonce'; payoutCheck(!$rpc->nonceUnused($sender,'0'), 'Pending nonce blocks cancellation');
$mode=''; payoutThrows(fn()=>$rpc->preview($sender,$sender,$amount));
foreach ($methods as $method) payoutCheck(!in_array($method,['eth_sendTransaction','eth_sendRawTransaction','personal_unlockAccount'],true), 'Only reads are sent');
echo "OK: {$checks} payout RPC checks (offline)\n";
