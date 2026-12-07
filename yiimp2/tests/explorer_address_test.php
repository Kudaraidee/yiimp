<?php
// Offline: php yiimp2/tests/explorer_address_test.php
require dirname(__DIR__) . '/services/ExplorerDataService.php';
require dirname(__DIR__) . '/services/ExplorerAddressService.php';
use app\services\ExplorerAddressService as Address;

class AddressCache {
    private array $data=[];
    public function get($key){return $this->data[$key]??false;}
    public function set($key,$value,$ttl){$this->data[$key]=$value;}
}
class AddressNode {
    public array $calls=[];
    public function __construct(public $read){}
    public function __call($method,$params){
        if (!in_array($method,['getblockcount','getmininginfo','validateaddress','help','getblockhash','getblock','getrawtransaction','eth_getTransactionReceipt'],true)) throw new LogicException('Unexpected RPC '.$method);
        $this->calls[]=[$method,$params];return ($this->read)($method,$params);
    }
}
$checks=0;
function ensure($value,$message){global $checks;++$checks;if(!$value)throw new RuntimeException($message);}
function ah($n){return str_pad(dechex($n+1000),64,'0',STR_PAD_LEFT);}
function atx($n){return str_pad(dechex($n+100000),64,'0',STR_PAD_LEFT);}
$a='1BoatSLRHtKNngkdXEeobR76b53LETtpyT';$b='1CounterpartyXXXXXXXXXXXXXXXUWLpVr';
$coin=(object)['id'=>1,'rpcencoding'=>'BTC','rpcport'=>1,'symbol'=>'EVR'];
$blocks=[
 0=>['hash'=>ah(0),'height'=>0,'time'=>1700000000,'tx'=>[['txid'=>atx(0),'vin'=>[['coinbase'=>'00']],'vout'=>[['n'=>0,'value'=>'10','scriptPubKey'=>['address'=>$b]]]]]],
 1=>['hash'=>ah(1),'height'=>1,'time'=>1700000060,'tx'=>[['txid'=>atx(1),'vin'=>[['coinbase'=>'00']],'vout'=>[['n'=>0,'value'=>'1.00000001','scriptPubKey'=>['addresses'=>[$a]]]]]]],
 2=>['hash'=>ah(2),'height'=>2,'time'=>1700000120,'tx'=>[['txid'=>atx(2),'vin'=>[['txid'=>atx(1),'vout'=>0]],'vout'=>[['n'=>0,'value'=>'0.4','scriptPubKey'=>['address'=>$a]],['n'=>1,'value'=>'0.6','scriptPubKey'=>['address'=>$b]]]]]],
];
$handler=function($m,$p)use($blocks,$a){return match($m){
 'getblockcount'=>2,'validateaddress'=>['isvalid'=>true,'address'=>$p[0]],'help'=>'getblock verbose transaction data',
 'getblockhash'=>ah($p[0]),'getblock'=>$blocks[hexdec($p[0])-1000]??false,default=>false,
};};
$node=new AddressNode($handler);$cache=new AddressCache();$service=new Address($coin,$node,$cache);$result=$service->history($a);
ensure($result['state']==='ready' && $result['from']===0 && $result['to']===2,'Exact checked block range');
ensure(count($result['rows'])===2 && $result['rows'][0]['hash']===atx(2),'Newest matching rows first');
ensure($result['received']==='140000001' && $result['spent']==='100000001' && $result['net']==='40000000','Exact receive, spend and change from in-range prevout');
ensure($result['rows'][0]['net']==='-60000001' && $result['incoming_complete'] && $result['outgoing_complete'],'Address change includes spending difference');
$before=count($node->calls);$again=(new Address($coin,$node,$cache))->history($a);
ensure($again===$result && count($node->calls)===$before,'Warm address view avoids all node calls');
$blocksBefore=count(array_filter($node->calls,fn($c)=>$c[0]==='getblock'));
(new Address($coin,$node,$cache))->history($b);
ensure(count(array_filter($node->calls,fn($c)=>$c[0]==='getblock'))===$blocksBefore,'Decoded block cache is shared across different address lookups');
$case=(new Address($coin,new AddressNode($handler)))->history(strtolower($a));
ensure($case['rows']===[],'Base58 address comparisons are case-sensitive');

$unknownBlocks=$blocks;$unknownBlocks[2]['tx'][0]['vin']=[['txid'=>atx(999),'vout'=>0]];
$unknownNode=new AddressNode(function($m,$p)use($handler,$unknownBlocks){return $m==='getblock'?($unknownBlocks[hexdec($p[0])-1000]??false):$handler($m,$p);});
$partial=(new Address($coin,$unknownNode))->history($a);
ensure($partial['received']==='140000001' && $partial['spent']===null && $partial['net']===null,'Unresolved earlier inputs never become zero outgoing totals');
ensure(!$partial['outgoing_complete'] && $partial['rows'][0]['spent']===null && $partial['rows'][0]['received']==='40000000','Per-row unknown input values retained');
$empty=(new Address($coin,new AddressNode($handler)))->history('1BitcoinEaterAddressDontSendf59kuE');
ensure($empty['rows']===[] && $empty['from']===0 && $empty['to']===2,'Empty match is tied to its inspected range');

$tipNode=new AddressNode(function($m,$p)use($a){return match($m){
 'getblockcount'=>100,'validateaddress'=>['isvalid'=>true,'address'=>$a],'help'=>'getblock',
 'getblockhash'=>ah($p[0]),'getblock'=>['hash'=>$p[0],'height'=>hexdec($p[0])-1000,'time'=>1,'tx'=>[]],default=>false,
};});
$bounded=(new Address($coin,$tipNode))->history($a);
ensure($bounded['from']===51 && $bounded['to']===100,'Address window is limited to 50 blocks');
ensure(count(array_filter($tipNode->calls,fn($c)=>$c[0]==='getblock'))===50,'Bounded block RPC count');
$older=(new Address($coin,new AddressNode($tipNode->read)))->history($a,10);
ensure($older['from']===0 && $older['to']===10,'Explicit older window remains bounded by genesis');
$badNode=new AddressNode(fn($m)=>$m==='getblockcount'?2:['isvalid'=>false]);
try{(new Address($coin,$badNode))->history($a);ensure(false,'Reject wrong-chain address');}catch(InvalidArgumentException $e){ensure(true,'Wrong-chain address rejected');}
ensure(!array_filter($badNode->calls,fn($c)=>$c[0]==='getblock'),'Invalid address does not scan blocks');
try{(new Address($coin,new AddressNode($handler)))->history('<script>');ensure(false,'Reject markup');}catch(InvalidArgumentException $e){ensure(true,'Invalid address format rejected');}
$unavailable=new AddressNode(fn($m)=>$m==='getblockcount'?2:false);
try{(new Address($coin,$unavailable))->history($a);ensure(false,'Validation outage');}catch(RuntimeException $e){ensure(true,'Validation outage stays unavailable');}
$missing=new AddressNode(fn($m,$p)=>$m==='getblock'?false:$handler($m,$p));
$notRead=(new Address($coin,$missing))->history($a);
ensure($notRead['state']==='unavailable' && $notRead['received']===null && $notRead['rows']===[],'Missing/pruned blocks are unavailable, not a zero balance');
$wrongHash=new AddressNode(fn($m,$p)=>$m==='getblock'?array_merge($blocks[2],['hash'=>ah(999)]):$handler($m,$p));
ensure((new Address($coin,$wrongHash))->history($a)['state']==='unavailable','Reject mismatched block data');

$prevoutBlocks=$blocks;$prevoutBlocks[2]['tx'][0]['vin']=[['txid'=>atx(999),'vout'=>0,'prevout'=>['value'=>'2','scriptPubKey'=>['address'=>$a]]]];
$prevNode=new AddressNode(fn($m,$p)=>$m==='getblock'?($prevoutBlocks[hexdec($p[0])-1000]??false):($m==='help'?'getblock prevout':$handler($m,$p)));
$prev=(new Address($coin,$prevNode))->history($a);
ensure($prev['spent']==='200000000' && $prev['outgoing_complete'],'Native undo prevout supports spending from before the window');
ensure(!array_filter($prevNode->calls,fn($c)=>$c[0]==='getrawtransaction'),'Provided prevouts avoid extra transaction lookups');
$busyBlock=['hash'=>ah(2),'height'=>2,'time'=>1,'tx'=>[]];
for($i=0;$i<100;$i++)$busyBlock['tx'][]=['txid'=>atx($i+200),'vin'=>[['txid'=>atx($i+500),'vout'=>0]],'vout'=>[['value'=>'1','scriptPubKey'=>['address'=>$a]]]];
$budgetNode=new AddressNode(fn($m,$p)=>$m==='getblock'?$busyBlock:$handler($m,$p));
$budget=(new Address($coin,$budgetNode))->history($a,2);
ensure(count(array_filter($budgetNode->calls,fn($c)=>$c[0]==='getrawtransaction'))<=8,'Previous transaction RPCs have a hard count cap');
ensure(!$budget['outgoing_complete'],'Lookup cap is reported as incomplete');
$impreciseBlocks=$blocks;$impreciseBlocks[2]['tx'][0]['vout'][0]['value']=100000000.00000001;
$impreciseNode=new AddressNode(fn($m,$p)=>$m==='getblock'?($impreciseBlocks[hexdec($p[0])-1000]??false):$handler($m,$p));
$imprecise=(new Address($coin,$impreciseNode))->history($a);
ensure($imprecise['received']===null && !$imprecise['incoming_complete'],'Large JSON floats are not published as exact satoshi totals');
$undecoded=$blocks;$undecoded[2]['tx'][0]['vout'][0]['scriptPubKey']=['hex'=>'abcd'];
$undecodedNode=new AddressNode(fn($m,$p)=>$m==='getblock'?($undecoded[hexdec($p[0])-1000]??false):$handler($m,$p));
ensure((new Address($coin,$undecodedNode))->history($a)['received']===null,'Undecoded positive-value destinations are not interpreted as zero address activity');
$shared=$blocks;$shared[2]['tx'][0]['vout'][0]['scriptPubKey']=['addresses'=>[$a,$b],'type'=>'multisig'];
$sharedNode=new AddressNode(fn($m,$p)=>$m==='getblock'?($shared[hexdec($p[0])-1000]??false):$handler($m,$p));
ensure((new Address($coin,$sharedNode))->history($a)['received']===null,'Shared multisig value is not attributed entirely to an individual address');

$evm=clone $coin;$evm->rpcencoding='GETH';$evm->id=2;
$ea='0x'.str_repeat('a',40);$eb='0x'.str_repeat('b',40);$eh='0x'.ah(0);$et='0x'.atx(0);
$ethNode=new AddressNode(function($m,$p)use($ea,$eb,$eh,$et){return match($m){
 'getmininginfo'=>['blocks'=>0],'getblockhash'=>$eh,
 'getblock'=>['hash'=>$eh,'height'=>0,'time'=>1,'transactions'=>[(object)['hash'=>$et,'from'=>$eb,'to'=>$ea,'value'=>'0xde0b6b3a7640001']]],
 'eth_getTransactionReceipt'=>(object)['transactionHash'=>$et,'blockHash'=>$eh,'status'=>'0x1'],default=>false,
};});
$eth=(new Address($evm,$ethNode))->history(strtoupper(substr($ea,0,2)).substr($ea,2));
ensure($eth['received']==='1000000000000000001' && $eth['spent']==='0','Successful EVM transfer retains every wei');
ensure(Address::displayAmount($eth['received'],18)==='1.000000000000000001','Exact EVM amount display');
ensure(!array_filter($ethNode->calls,fn($c)=>$c[0]==='validateaddress'),'EVM lookup avoids Bitcoin/wallet validation');
$failedEth=new AddressNode(fn($m,$p)=>$m==='eth_getTransactionReceipt'?['transactionHash'=>$et,'blockHash'=>$eh,'status'=>'0x0']:($ethNode->read)($m,$p));
$failed=(new Address($evm,$failedEth))->history($ea);
ensure($failed['received']==='0' && $failed['rows'][0]['status']==='Reverted','Reverted transfers do not credit the recipient');
$unknownEth=new AddressNode(fn($m,$p)=>$m==='eth_getTransactionReceipt'?false:($ethNode->read)($m,$p));
$unknown=(new Address($evm,$unknownEth))->history($ea);
ensure($unknown['received']===null && $unknown['spent']===null && $unknown['rows'][0]['received']===null,'Missing receipt is unknown, not a successful or zero-valued transfer');
$reorgEth=new AddressNode(fn($m,$p)=>$m==='eth_getTransactionReceipt'?['transactionHash'=>$et,'blockHash'=>'0x'.ah(999),'status'=>'0x1']:($ethNode->read)($m,$p));
ensure((new Address($evm,$reorgEth))->history($ea)['received']===null,'Mismatched receipt block cannot prove execution');
$selfNode=new AddressNode(function($m,$p)use($ethNode,$ea){$r=($ethNode->read)($m,$p);if($m==='getblock')$r['transactions'][0]->from=$ea;return $r;});
$self=(new Address($evm,$selfNode))->history($ea);
ensure($self['received']===$self['spent'] && $self['net']==='0','Self-transfer value difference excludes gas fees consistently');
$zano=clone $coin;$zano->rpcencoding='ZANO';$zano->algo='progpowz';
$privateNode=new AddressNode(fn($m)=>$m==='getmininginfo'?['blocks'=>1]:false);
$private=(new Address($zano,$privateNode))->history(str_repeat('Z',97));
ensure($private['state']==='confidential' && $private['received']===null,'Privacy coin does not invent public address history');
ensure(count($privateNode->calls)===1 && $privateNode->calls[0][0]==='getmininginfo','Privacy lookup makes no wallet/import/scan calls');

ensure(Address::add('18446744073709551615','1')==='18446744073709551616','Addition beyond native integer range');
ensure(Address::subtract('1','18446744073709551615')==='-18446744073709551614','Signed difference beyond native integer range');
ensure(Address::displayAmount('-1',8)==='-0.00000001' && Address::displayAmount(null,8)===null,'Smallest negative unit and unknown amount');
ensure(!Address::looksLikeAddress('<img src=x>') && Address::looksLikeAddress($a),'Address search excludes markup');
echo "OK: $checks address activity checks\n";
