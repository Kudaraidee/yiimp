<?php
// Offline: php yiimp2/tests/explorer_data_test.php
require dirname(__DIR__) . '/services/ExplorerDataService.php';
use app\services\ExplorerDataService as Explorer;

class ExplorerCacheStub {
    public array $values = [];
    public function get($key) { return $this->values[$key] ?? false; }
    public function set($key, $value, $ttl) { $this->values[$key] = $value; }
}
class ExplorerNodeStub {
    public array $calls = [];
    public function __construct(public $handler) {}
    public function __call($method, $params) {
        if (!in_array($method, ['getblockcount','getmininginfo','getblockhash','getblock','getrawtransaction',
            'getzanoblocks','getzanoblockdetails','getzanoaltblockdetails','getzanotransaction'], true)) {
            throw new LogicException('Unexpected or wallet RPC: '.$method);
        }
        $this->calls[] = [$method, $params];
        return ($this->handler)($method, $params);
    }
}
$checks = 0;
function check($ok, $message) { global $checks; ++$checks; if (!$ok) throw new RuntimeException($message); }
function blockHash($height) { return str_pad(dechex($height + 100), 64, '0', STR_PAD_LEFT); }
$txid = str_repeat('a', 64);
$coin = (object) ['id'=>1,'symbol'=>'BTC','rpcencoding'=>'BTC','rpchost'=>'localhost','rpcport'=>123,'difficulty'=>100,'connections'=>8];
$node = new ExplorerNodeStub(function($method,$params) use ($txid) {
    return match ($method) {
        'getblockcount'=>100,
        'getblockhash'=>blockHash($params[0]),
        'getblock'=>['hash'=>$params[0], 'height'=>hexdec($params[0])-100, 'time'=>1700000000,
            'previousblockhash'=>blockHash(hexdec($params[0])-101), 'tx'=>[$txid], 'size'=>500, 'confirmations'=>1],
        'getrawtransaction'=>['txid'=>$txid,'blockhash'=>blockHash(100),'vin'=>[['coinbase'=>'00']],
            'vout'=>[['value'=>1.25,'n'=>0,'scriptPubKey'=>['address'=>'recipient','type'=>'pubkeyhash']]]],
        default=>false,
    };
});
$cache = new ExplorerCacheStub();$explorer = new Explorer($coin,$node,$cache);
check($explorer->summary()['height']===100,'Live tip height');
$blocks=$explorer->blocks(100);
check(count($blocks)===12 && $blocks[11]['height']===89,'Bounded descending block page');
$before=count($node->calls);
$warm = new Explorer($coin, new ExplorerNodeStub(function(){throw new RuntimeException('Cache should avoid node');}), $cache);
check($warm->summary()['height']===100 && count($warm->blocks(100))===12,'Shared cached summary and blocks');
check(count($node->calls)===$before,'Cache hits do not query node');
check($explorer->blocks(0)[0]['height']===0,'Genesis block is browsable');
$tx=$explorer->transaction($txid);
check($tx['included'] && $tx['confirmed'] && $tx['height']===100 && !$tx['orphan'],'Transaction membership and canonical chain verified');
check($tx['inputs'][0]['coinbase'] && $tx['outputs'][0]['address']==='recipient' && $tx['outputs'][0]['value']==='1.25000000','Generation input and modern address output');
check($tx['fee']===null,'Missing fee is unknown, not zero');
$noIndex=new ExplorerNodeStub(function($m,$p) use ($txid) {
    return match($m) {
        'getblockcount'=>100,
        'getblockhash'=>blockHash($p[0]),
        'getblock'=>['hash'=>$p[0],'height'=>hexdec($p[0])-100,'tx'=>[$txid]],
        'getrawtransaction'=>count($p)===3 ? ['txid'=>$txid,'vin'=>[],'vout'=>[]] : false,
        default=>false,
    };
});
$recentTx=(new Explorer($coin,$noIndex,new ExplorerCacheStub()))->transaction($txid);
check($recentTx['included'] && $recentTx['blockhash']===blockHash(100),'Recent transaction lookup works without full txindex');
$wrongHint=new ExplorerNodeStub(fn($m)=>$m==='getblock'?['hash'=>blockHash(100),'height'=>100,'tx'=>[]]:blockHash(100));
check((new Explorer($coin,$wrongHint))->transaction($txid,blockHash(100))===false,'Untrusted block hint must actually contain transaction');
$before=count($node->calls);
check($explorer->transaction('<script>')===false && $explorer->block('wrong')===false && count($node->calls)===$before,'Malformed hashes never reach node');
$changed=clone $coin;$changed->rpcport=999;
$otherNode=new ExplorerNodeStub(fn()=>200);
check((new Explorer($changed,$otherNode,$cache))->summary()['height']===200 && count($otherNode->calls)===1,'Cache isolation includes node endpoint');
$down=new ExplorerNodeStub(function(){throw new RuntimeException('offline');});
check(!(new Explorer($coin,$down))->summary()['online'],'Unavailable node yields offline summary');
$forkHash=str_repeat('b',64);
$fork=new ExplorerNodeStub(fn($m,$p)=>$m==='getblock' ? ['hash'=>$forkHash,'height'=>100,'tx'=>[$txid]] : blockHash(100));
check((new Explorer($coin,$fork))->block($forkHash)['orphan'],'Detect noncanonical block despite missing orphan flag');
$mismatch=new ExplorerNodeStub(fn()=>['hash'=>str_repeat('c',64),'height'=>100,'txid'=>str_repeat('c',64)]);
check((new Explorer($coin,$mismatch))->block($forkHash)===false && (new Explorer($coin,$mismatch))->transaction($txid)===false,'Reject mismatched block and transaction IDs');
$unrelated=new ExplorerNodeStub(function($m,$p) use ($txid) {
    return match($m) {
        'getrawtransaction'=>['txid'=>$txid,'blockhash'=>blockHash(100)],
        'getblock'=>['hash'=>blockHash(100),'height'=>100,'tx'=>[]],
        'getblockhash'=>blockHash(100),default=>false,
    };
});
check(!(new Explorer($coin,$unrelated))->transaction($txid)['included'],'A block hash alone does not prove inclusion');
$unverified=new ExplorerNodeStub(fn($m)=>match($m) {
    'getrawtransaction'=>['txid'=>$txid,'blockhash'=>blockHash(100)],
    'getblock'=>['hash'=>blockHash(100),'height'=>100,'tx'=>[$txid]],
    default=>false,
});
$unknown=(new Explorer($coin,$unverified))->transaction($txid);
check($unknown['included'] && !$unknown['confirmed'],'Unavailable canonical lookup must not claim confirmations');
$large=new ExplorerNodeStub(fn()=>['txid'=>$txid,'vin'=>array_fill(0,150,['txid'=>str_repeat('d',64),'vout'=>0]),'vout'=>array_fill(0,120,['value'=>0])]);
$largeTx=(new Explorer($coin,$large))->transaction($txid);
check(count($largeTx['inputs'])===100 && count($largeTx['outputs'])===100 && $largeTx['inputs_total']===150 && $largeTx['outputs_total']===120,'Bound detailed input/output rendering');

$zano=clone $coin;$zano->rpcencoding='ZANO';$zano->algo='progpowz';
$native=['id'=>blockHash(100),'height'=>100,'timestamp'=>1700000000,'difficulty'=>'123456789012345678901234567890',
    'object_in_json'=>'{"flags":1,"nonce":18446744073709551615}',
    'transactions_details'=>[['id'=>$txid],['id'=>str_repeat('e',64)]]];
$znode=new ExplorerNodeStub(function($m,$p) use ($native,$txid) {
    return match($m) {
        'getmininginfo'=>['blocks'=>100,'target_height'=>200,'connections'=>8],
        'getzanoblocks'=>['blocks'=>[$native]],
        'getzanoblockdetails'=>['block_details'=>$native],
        'getzanotransaction'=>['id'=>$txid,'keeper_block'=>100,'fee'=>10000000000,'amount'=>0,'outs'=>[['amount'=>0]]],
        'getblockhash'=>blockHash(100),default=>false,
    };
});
$z=new Explorer($zano,$znode);
check($z->summary()['target']===200,'Zano synchronization target retained');
$zblocks=$z->blocks(100);
check(count(array_filter($znode->calls,fn($c)=>$c[0]==='getzanoblocks'))===1 && !array_filter($znode->calls,fn($c)=>in_array($c[0],['getblock','getblockhash'])),'Zano uses one batch request');
check($zblocks[0]['tx_count']===2 && $zblocks[0]['txids'][0]===$txid && $zblocks[0]['txids'][0]!==$zblocks[0]['hash'],'Real native generation transaction ID, not synthetic block hash');
check($zblocks[0]['type']==='PoS' && $zblocks[0]['nonce']==='18446744073709551615','Native PoS and full uint64 nonce preserved');
$ztx=$z->transaction($txid);
check($ztx['included'] && $ztx['private'] && $ztx['fee']==='0.01' && $ztx['outputs']===[],'Confidential amounts stay hidden while public fee and inclusion are shown');
$alternate=new ExplorerNodeStub(function($m) use ($native) { return $m==='getzanoaltblockdetails'?['block_details'=>array_merge($native,['is_orphan'=>true])]:false; });
check((new Explorer($zano,$alternate))->block($native['id'])['orphan'],'Native alternate block remains orphaned');

$evm=clone $coin;$evm->rpcencoding='GETH';
$ehash='0x'.str_repeat('f',64);$etxid='0x'.str_repeat('a',64);
$enode=new ExplorerNodeStub(function($m,$p) use ($ehash,$etxid) {
    return match($m) {
        'getmininginfo'=>['blocks'=>10],
        'getblockhash'=>$ehash,
        'getblock'=>['hash'=>$ehash,'height'=>10,'tx'=>[$etxid],'gasUsed'=>'0x5208','gasLimit'=>'0x989680'],
        'getrawtransaction'=>['txid'=>$etxid,'hash'=>$etxid,'blockHash'=>$ehash,'blockNumber'=>'0xa',
            'from'=>'0xsender','to'=>'0xrecipient','value'=>'0xde0b6b3a7640001','gas'=>'0x5208','gasPrice'=>'0x3b9aca00','nonce'=>'0x0'],
        default=>false,
    };
});
$eth=new Explorer($evm,$enode);$etx=$eth->transaction($etxid);
check($etx['included'] && $etx['outputs'][0]['value']==='1.000000000000000001','EVM inclusion and exact 18-decimal amount');
check($etx['gas']===21000 && $etx['gas_price']==='0.000000001' && $etx['nonce']===0,'Native EVM gas quantities');
$pending=new ExplorerNodeStub(fn()=>['hash'=>$etxid,'txid'=>$etxid,'from'=>'sender','to'=>null,'value'=>'0x0']);
$ptx=(new Explorer($evm,$pending))->transaction($etxid);
check(!$ptx['included'] && $ptx['height']===null && $ptx['outputs'][0]['value']==='0','Pending contract creation is not confirmed');
$synthetic=new ExplorerNodeStub(fn()=>['txid'=>$etxid,'blockhash'=>$ehash,'details'=>[['category'=>'generate']]]);
check((new Explorer($evm,$synthetic))->transaction($etxid)===false,'Reject synthetic accounting records in public transaction view');
check(Explorer::units('0x1',18)==='0.000000000000000001' && Explorer::units('0',12)==='0','Smallest unit and zero');
check(Explorer::units('18446744073709551615',12)==='18446744.073709551615','Large integer conversion without floats');
check(Explorer::units('-1',12)===null && Explorer::units('1e20',18)===null,'Reject malformed atomic amounts');
check(Explorer::quantity('0x0')===0 && Explorer::quantity('0x5208')===21000 && Explorer::quantity('-1')===null,'Bounded height/quantity parsing');
echo "OK: $checks explorer data checks\n";
