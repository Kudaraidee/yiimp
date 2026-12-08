<?php
// Standalone, node-only fixtures: php yiimp2/tests/zano_reward_test.php
require dirname(__DIR__) . '/components/rpc/ZanoRPC.php';
use app\components\rpc\ZanoRPC;
$checks = 0;
function rewardCheck($ok, string $message): void {
    global $checks; ++$checks;
    if (!$ok) throw new RuntimeException($message);
}
function rewardFixture(array $headerChanges = [], array $detailChanges = [], ?callable $historyChange = null, string $fail = ''): array {
    $hash = str_repeat('a', 64); $parent = str_repeat('b', 64); $calls = [];
    $header = array_merge(['hash'=>$hash,'height'=>400,'depth'=>40,'orphan_status'=>false,
        'prev_hash'=>$parent,'reward'=>870000000000], $headerChanges);
    $detail = array_merge(['id'=>$header['hash'],'height'=>$header['height'],'base_reward'=>1000000000000,
        'block_cumulative_size'=>41678,'summary_reward'=>0,'penalty'=>1130000000000,
        'total_fee'=>130000000000,'object_in_json'=>json_encode(['miner_tx'=>['version'=>4]])], $detailChanges);
    $rpc = new ZanoRPC((object)['master_wallet'=>'public-test-address','mature_blocks'=>60],
        function($method, $params, $wallet) use ($header,$detail,$historyChange,$fail,&$calls) {
            $calls[] = [$method,$params,$wallet];
            if ($wallet) throw new RuntimeException('Reward lookup must not access the wallet');
            if ($method === $fail) return ['error'=>['message'=>'BUSY']];
            if ($method === 'getblockheaderbyhash' || $method === 'getblockheaderbyheight') return ['result'=>['status'=>'OK','block_header'=>$header]];
            if ($method === 'get_main_block_details') return ['result'=>['status'=>'OK','block_details'=>$detail]];
            if ($method === 'get_blocks_details') {
                $blocks=[];
                for ($i=0;$i<$params['count'];++$i) {
                    $height=$params['height_start']+$i;
                    $blocks[]=['height'=>$height,'id'=>$i===$params['count']-1?$header['prev_hash']:sprintf('%064x',$height+1),
                        'prev_id'=>sprintf('%064x',$height),'block_cumulative_size'=>125000,'is_orphan'=>false];
                }
                return ['result'=>['status'=>'OK','blocks'=>$historyChange ? $historyChange($blocks) : $blocks]];
            }
            throw new RuntimeException('Unexpected reward RPC '.$method);
        });
    $block = $rpc->getblock($hash);
    $tx = $block === false ? false : $rpc->gettransaction($hash);
    return [$block,$tx,$calls,$rpc->error];
}
[$b,$tx,$calls]=rewardFixture();
rewardCheck($b['reward']===1.0 && $tx['amount']===1.0 && $tx['details'][0]['amount']===1.0,'0.87 net issuance becomes the actual 1 ZANO miner reward');
rewardCheck($tx['confirmations']===41 && $tx['details'][0]['category']==='immature','Corrected reward preserves maturity state');
rewardCheck(count(array_filter($calls,fn($c)=>$c[0]==='get_main_block_details'))===1,'Cached block reward is reused for generation accounting');
rewardCheck(!array_filter($calls,fn($c)=>$c[2] || $c[0]==='get_blocks_details'),'Normal block only uses node metadata without a history scan');
[$b]=rewardFixture(['reward'=>0],['total_fee'=>2000000000000]);
rewardCheck($b['reward']===1.0,'Fees exceeding subsidy do not turn a valid miner reward into zero');
[$b]=rewardFixture(['reward'=>500000000000]);
rewardCheck($b['reward']===1.0,'Additional burned coins do not reduce miner reward');
[$b]=rewardFixture(['reward'=>1250000000000],['object_in_json'=>json_encode(['miner_tx'=>['version'=>1]])]);
rewardCheck($b['reward']===1.25,'Pre-HF4 header reward retains transaction fees');
[$b]=rewardFixture([],['base_reward'=>2000000000000]);
rewardCheck($b['reward']===2.0,'Reward follows historical base_reward instead of hardcoding 1');
[$b]=rewardFixture([],['block_cumulative_size'=>125000]);
rewardCheck($b['reward']===1.0,'Full reward zone includes the exact boundary');
[$b,$tx,$calls]=rewardFixture([],['block_cumulative_size'=>150000]);
rewardCheck($b['reward']===0.96 && $tx['amount']===0.96,'Consensus block-size penalty is applied to confidential rewards');
$historyCalls=array_values(array_filter($calls,fn($c)=>$c[0]==='get_blocks_details'));
rewardCheck(count($historyCalls)===1 && $historyCalls[0][1]===['height_start'=>0,'count'=>400,'ignore_transactions'=>true],'Penalty scan uses exactly the preceding 400 blocks');
[$b]=rewardFixture([],['block_cumulative_size'=>150000],function($blocks){foreach($blocks as &$block)$block['block_cumulative_size']=200000;return $blocks;});
rewardCheck($b['reward']===1.0,'Larger historical median permits full reward');
[$b]=rewardFixture([],['base_reward'=>1000000000001,'block_cumulative_size'=>150001]);
rewardCheck($b['reward']===0.959996799936,'Penalty preserves the final atomic unit without integer overflow');
[$b]=rewardFixture([],['block_cumulative_size'=>125001]);
rewardCheck($b['reward']===0.999999999936,'Penalty begins immediately above the full-reward boundary');
[$b]=rewardFixture([],['block_cumulative_size'=>150000],function($blocks){foreach($blocks as $i=>&$block)$block['block_cumulative_size']=$i<200?125000:126000;return array_reverse($blocks);});
rewardCheck($b['reward']===0.961889493817,'Even historical median averages the middle sizes regardless of RPC order');
[$b]=rewardFixture([],['block_cumulative_size'=>250000]);
rewardCheck($b['reward']===0.0,'Penalty formula reaches zero at twice the median');
foreach ([['id'=>str_repeat('c',64)],['height'=>399],['base_reward'=>null],['base_reward'=>-1],
    ['base_reward'=>'9223372036854775808'],['block_cumulative_size'=>null],['block_cumulative_size'=>2147483648],
    ['object_in_json'=>'{broken'],['object_in_json'=>'{}']] as $bad) {
    [$b,$tx,$calls,$error]=rewardFixture([],$bad);
    rewardCheck($b===false && $tx===false && $error!==null,'Invalid metadata cannot create a credited reward');
}
foreach (['get_main_block_details','get_blocks_details'] as $fail) {
    [$b,$tx,$calls,$error]=rewardFixture([],['block_cumulative_size'=>150000],null,$fail);
    rewardCheck($b===false && $tx===false && $error==='BUSY','RPC failure defers reward accounting');
}
foreach ([fn($rows)=>array_slice($rows,1),
    function($rows){$rows[3]['height']=4;return $rows;},
    function($rows){$rows[3]['prev_id']=str_repeat('f',64);return $rows;},
    function($rows){$rows[399]['id']=str_repeat('f',64);return $rows;}] as $change) {
    [$b]=rewardFixture([],['block_cumulative_size'=>150000],$change);
    rewardCheck($b===false,'Missing or reorged penalty window defers accounting');
}
[$b,$tx,$calls]=rewardFixture(['orphan_status'=>true]);
rewardCheck($tx['amount']===0 && $tx['details'][0]['category']==='orphan','Orphans remain zero and do not acquire a subsidy');
rewardCheck(!array_filter($calls,fn($c)=>$c[0]==='get_main_block_details'),'Orphans never query canonical reward details');
echo "OK: $checks Zano reward checks\n";
