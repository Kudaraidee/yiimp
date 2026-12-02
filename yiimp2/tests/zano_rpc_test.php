<?php
// Standalone: php yiimp2/tests/zano_rpc_test.php. No daemon or funds required.
require dirname(__DIR__) . '/components/rpc/ZanoRPC.php';
use app\components\rpc\ZanoRPC;
$count = 0;
function check($value, string $message): void {
    global $count; ++$count;
    if (!$value) throw new RuntimeException($message);
}
$hash = str_repeat('a', 64);
$coin = (object) ['master_wallet'=>'pool-address','mature_blocks'=>60];
$state = ['height'=>101,'max_net_seen_height'=>101,'daemon_network_state'=>2,
    'outgoing_connections_count'=>8,'incoming_connections_count'=>1,
    'pow_difficulty'=>'1200000000000','current_network_hashrate_50'=>10000000000,
    'minimum_fee'=>10000000000];
$wallet = ['address'=>'pool-address','current_height'=>100,'is_whatch_only'=>false];
$header = ['hash'=>$hash,'height'=>100,'depth'=>59,'timestamp'=>1234,
    'prev_hash'=>str_repeat('b',64),'orphan_status'=>false,'reward'=>1000000000000];
$fail = ''; $txHash = str_repeat('c',64); $calls=[];
$rpc = new ZanoRPC($coin, function($method,$params,$isWallet) use (&$state,&$wallet,&$header,&$fail,&$txHash,&$calls) {
    $calls[]=[$method,$params,$isWallet];
    if ($method===$fail) return ['error'=>['message'=>'BUSY']];
    $result = match($method) {
        'getinfo'=>$state, 'get_wallet_info'=>$wallet,
        'getbalance'=>['balance'=>20000000000000,'unlocked_balance'=>10000000000000],
        'split_integrated_address'=>['standard_address'=>'valid-address','payment_id'=>''],
        'getblockheaderbyhash','getblockheaderbyheight'=>['block_header'=>$header],
        'transfer'=>['tx_hash'=>$txHash],
        default=>throw new RuntimeException('Unexpected RPC: '.$method),
    };
    return ['result'=>array_merge(['status'=>'OK'],$result)];
});
$i=$rpc->getinfo();
check($i['blocks']===100 && $i['target_height']===100,'Native height is chain size');
check($i['connections']===9 && $i['difficulty']===1200000000000.0,'Native peers and raw difficulty');
check($i['wallet_ready'] && $i['balance']===10.0,'Synced wallet balance conversion');
check($calls[0][1]===['flags'=>0x1b] && !$calls[0][2],'Node getinfo named params and flags');
check(ZanoRPC::atomicAmount('1.000000000001')===1000000000001,'12 decimal units');
check(ZanoRPC::atomicAmount(0.01)===10000000000,'Fee float conversion');
foreach (['-1','1e3','1.0000000000001','9223372.036854775808'] as $bad) {
    try { ZanoRPC::atomicAmount($bad); check(false,'Rejected amount '.$bad); }
    catch (InvalidArgumentException $e) { check(true,'Invalid amount'); }
}
$state['daemon_network_state']=1;
check(!$rpc->getinfo()['wallet_ready'],'Syncing node blocks payouts');
$before=count(array_filter($calls,fn($c)=>$c[0]==='transfer'));
check($rpc->sendtoaddress('valid-address',1)===false,'No transfer while syncing');
check(count(array_filter($calls,fn($c)=>$c[0]==='transfer'))===$before,'No payout RPC while syncing');
$state['daemon_network_state']=2;
$wallet['address']='another-wallet';
check(!$rpc->getinfo()['wallet_ready'],'Wallet address mismatch blocks payouts');
$wallet['address']='pool-address'; $wallet['is_whatch_only']=true;
check(!$rpc->getinfo()['wallet_ready'],'Watch-only wallet blocks payouts');
$wallet['is_whatch_only']=false; $wallet['current_height']=99;
check(!$rpc->getinfo()['wallet_ready'],'Behind wallet blocks payouts');
$wallet['current_height']=100;
check($rpc->sendtoaddress('valid-address','1.00000001')===$txHash,'Native transfer hash');
$last=end($calls);
check($last[0]==='transfer' && $last[2] && $last[1]['destinations'][0]['amount']===1000000010000 && $last[1]['fee']===10000000000,'Atomic transfer payload');
check($rpc->sendtoaddress('valid-address',10)===false,'Fee requires sufficient unlocked funds');
$txHash=''; check($rpc->sendtoaddress('valid-address',1)===false,'No debit signal without valid transaction hash');
$fail='getbalance'; $i=$rpc->getinfo();
check($i['balance']===null && !$i['wallet_ready'] && $rpc->error===null,'Unavailable wallet does not hide node');
$fail=''; $b=$rpc->getblock($hash);
check($b['confirmations']===60 && $b['reward']===1.0,'Native block reward and depth');
check($rpc->gettransaction($hash)['details'][0]['category']==='generate','Mature pool reward');
$other=clone $coin;
$orphan=new ZanoRPC($other,fn()=>['result'=>['status'=>'OK','block_header'=>array_merge($header,['orphan_status'=>true])]]);
check($orphan->gettransaction($hash)['details'][0]['category']==='orphan','Explicit native orphan');
$reorg=new ZanoRPC($coin, function($method) use ($header) {
    return ['result'=>['status'=>'OK','block_header'=>$method==='getblockheaderbyheight'
        ? array_merge($header,['hash'=>str_repeat('d',64)]) : $header]];
});
check($reorg->gettransaction($hash)['details'][0]['category']==='orphan','Canonical height detects reorg despite false native orphan flag');
$busy=new ZanoRPC($coin,fn()=>['error'=>['message'=>'BUSY']]);
check($busy->getblock($hash)===false && $busy->error==='BUSY','Transient node error remains a failed lookup');
$body='{"method":"getbalance"}'; $token=ZanoRPC::walletToken($body,'test-secret');
[$h,$p,$s]=explode('.',$token); $claims=json_decode(base64_decode($p),true);
check($claims['body_hash']===hash('sha256',$body),'JWT binds exact request body');
check(hash_equals(base64_decode($s),hash_hmac('sha256',"$h.$p",'test-secret',true)),'JWT signature');
check($token!==ZanoRPC::walletToken($body,'test-secret'),'JWT one-use salt');
echo "OK: $count Zano RPC checks\n";
