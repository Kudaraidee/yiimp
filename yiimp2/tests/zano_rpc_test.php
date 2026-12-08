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
        'get_blocks_details'=>['blocks'=>[]],
        'get_main_block_details','get_alt_block_details'=>['block_details'=>['id'=>$header['hash'],
            'height'=>$header['height'],'base_reward'=>1000000000000,'block_cumulative_size'=>41678,
            'object_in_json'=>json_encode(['miner_tx'=>['version'=>4]])]],
        'get_tx_details'=>['tx_info'=>['id'=>str_repeat('c',64),'fee'=>10000000000]],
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
$rpc->getzanoblocks(-1,100);$last=end($calls);
check($last[0]==='get_blocks_details' && $last[1]===['height_start'=>0,'count'=>12,'ignore_transactions'=>true] && !$last[2], 'Native explorer batch is bounded and node-only');
check($rpc->getzanotransaction(str_repeat('c',64))['fee']===10000000000, 'Native explorer preserves public atomic fee');
$rpc->getzanoaltblockdetails($hash);$last=end($calls);
check($last[0]==='get_alt_block_details' && !$last[2], 'Alternate block details use node RPC');
$peerFile = tempnam(sys_get_temp_dir(), 'zano-peers-test-');
$oldPeerFile = getenv('YIIMP_ZANO_PEERS_FILE');
try {
    putenv('YIIMP_ZANO_PEERS_FILE=' . $peerFile);
    $peerCoin = (object) ['rpchost'=>'127.0.0.1','rpcport'=>21211];
    $peerRpc = new ZanoRPC($peerCoin, function() { throw new RuntimeException('Peer lookup must not call a wallet or daemon RPC'); });
    $snapshot = ['generated_at'=>time(), 'rpc_host'=>'127.0.0.1', 'rpc_port'=>21211, 'peers'=>[
        ['addr'=>'1.2.3.4:11211','inbound'=>false],
        ['addr'=>'[2001:db8::1]:11211','inbound'=>true],
        ['addr'=>'<script>:123','inbound'=>false],
        ['addr'=>'1.2.3.4:123/path','inbound'=>false],
        ['addr'=>'1.2.3.4:123','inbound'=>'false'],
    ]];
    file_put_contents($peerFile, json_encode($snapshot));
    $peers = $peerRpc->getpeerinfo();
    check(count($peers)===2 && $peers[0]['addr']==='1.2.3.4:11211' && !$peers[0]['inbound'] && $peers[1]['inbound'], 'Only valid socket addresses and boolean directions are exposed');
    check(!isset($peers[0]['currentheight'], $peers[0]['conntime'], $peers[0]['pingtime']), 'Unavailable native metrics are not fabricated');
    foreach ([['generated_at'=>time()-46], ['generated_at'=>time()+60], ['rpc_port'=>11211],
        ['rpc_host'=>'::1'], ['peers'=>'invalid']] as $invalid) {
        file_put_contents($peerFile, json_encode(array_merge($snapshot,$invalid)));
        check($peerRpc->getpeerinfo()===false && $peerRpc->error!==null, 'Reject stale or mismatched peer snapshots');
    }
    file_put_contents($peerFile, json_encode($snapshot));
    $peerCoin->rpchost='https://remote.example';
    check($peerRpc->getpeerinfo()===false, 'Never use local socket data for a remote daemon');
    $peerCoin->rpchost='http://localhost';
    check(count($peerRpc->getpeerinfo())===2 && $peerRpc->error===null, 'Local endpoint alias accepted and prior errors clear');
    file_put_contents($peerFile, '{broken');
    check($peerRpc->getpeerinfo()===false, 'Reject partially written or corrupt snapshots');
    file_put_contents($peerFile, str_repeat(' ',131073));
    check($peerRpc->getpeerinfo()===false, 'Bound snapshot input size');
    file_put_contents($peerFile, json_encode(array_merge($snapshot,['peers'=>[]])));
    check($peerRpc->getpeerinfo()===[], 'Valid zero-peer snapshot remains empty');
    putenv('YIIMP_ZANO_PEERS_FILE=');
    check($peerRpc->getpeerinfo()===false, 'Unconfigured peer helper is unavailable, not invented data');
} finally {
    unlink($peerFile);
    putenv($oldPeerFile === false ? 'YIIMP_ZANO_PEERS_FILE' : 'YIIMP_ZANO_PEERS_FILE=' . $oldPeerFile);
}
echo "OK: $count Zano RPC checks\n";
