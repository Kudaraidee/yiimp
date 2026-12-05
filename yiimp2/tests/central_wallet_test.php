<?php
// Standalone, no keys or network: php yiimp2/tests/central_wallet_test.php
require dirname(__DIR__) . '/components/rpc/BscWalletReader.php';
require dirname(__DIR__) . '/services/CentralWalletService.php';

use app\components\rpc\BscWalletReader;
use app\services\CentralWalletService;

$checks = 0;
function checkCentral($passed, string $message): void {
    global $checks; ++$checks;
    if (!$passed) throw new RuntimeException($message);
}
function expectCentralFailure(callable $callback, string $message): void {
    try { $callback(); }
    catch (Throwable $e) { checkCentral(true, $message); return; }
    checkCentral(false, $message);
}

checkCentral(BscWalletReader::units('0x0') === '0', 'Zero balance');
checkCentral(BscWalletReader::units('0x1') === '0.000000000000000001', 'Smallest atomic unit');
checkCentral(BscWalletReader::units('0x8ac7230489e80000') === '10', 'Amount above PHP integer range');
checkCentral(BscWalletReader::units('0x' . str_repeat('f', 64)) ===
    '115792089237316195423570985008687907853269984665640564039457.584007913129639935', 'Full uint256 precision');
foreach (['0x', '-1', '0xgg', '0x' . str_repeat('f', 65)] as $bad) {
    expectCentralFailure(fn()=>BscWalletReader::units($bad), 'Reject malformed amounts');
}
expectCentralFailure(fn()=>new BscWalletReader('http://example.org'), 'HTTPS required');

$address = '0xF44Ebc5Feaf6741D3BFF256bFd44678db4500692';
$mode = 'ok'; $calls = [];
$reader = new BscWalletReader(BscWalletReader::DEFAULT_RPC,
    function(array $payload) use (&$mode, &$calls) {
        if ($mode === 'offline') throw new RuntimeException('BSC RPC is unavailable');
        $reply = [];
        foreach ($payload as $request) {
            $calls[] = $request;
            $result = match ($request['method']) {
                'eth_chainId' => $mode === 'wrong-chain' ? '0x1' : '0x38',
                'eth_blockNumber' => '0x12345',
                'eth_getBalance' => '0x' . dechex(2596400000000000),
                'eth_getCode' => $mode === 'no-contract' ? '0x' : '0x60016000',
                'eth_call' => $request['params'][0]['data'] === '0x313ce567'
                    ? ($mode === 'wrong-decimals' ? '0x6' : '0x12')
                    : ($mode === 'bad-balance' ? 'invalid' : '0x' . dechex(2990000000000000000)),
                default => throw new RuntimeException('Unexpected RPC method'),
            };
            $reply[] = ['jsonrpc'=>'2.0', 'id'=>$request['id'], 'result'=>$result];
        }
        if ($mode === 'duplicate-id') $reply[1]['id'] = $reply[0]['id'];
        if ($mode === 'missing-result') array_pop($reply);
        if ($mode === 'rpc-error') $reply[0] = ['id'=>1,'error'=>['message'=>'unavailable']];
        return array_reverse($reply); // Responses need not preserve request order.
    });

$snapshot = $reader->snapshot($address);
checkCentral($snapshot['usdt_balance'] === '2.99', 'USDT balance');
checkCentral($snapshot['bnb_balance'] === '0.0025964', 'Native gas balance');
checkCentral($snapshot['chain_id'] === 56 && $snapshot['block'] === 74565, 'Network and block');
checkCentral($snapshot['token_contract'] === BscWalletReader::USDT_CONTRACT, 'Pinned token contract');
foreach ($calls as $call) {
    checkCentral(in_array($call['method'], ['eth_chainId','eth_blockNumber','eth_getBalance','eth_getCode','eth_call'], true), 'Only read methods');
    if (!in_array($call['method'], ['eth_chainId','eth_blockNumber'], true)) {
        checkCentral(end($call['params']) === '0x12345', 'Consistent block snapshot');
    }
}
expectCentralFailure(fn()=>$reader->snapshot('bad-address'), 'Invalid address');
foreach (['wrong-chain','no-contract','wrong-decimals','bad-balance','duplicate-id','missing-result','rpc-error'] as $mode) {
    expectCentralFailure(fn()=>$reader->snapshot($address), $mode);
}

// The service only needs public address settings and a cache.
class Yii { public static $app; }
class CentralTestCache {
    public array $values = [];
    public function get($key) { return $this->values[$key] ?? false; }
    public function set($key, $value, $duration) { $this->values[$key] = $value; }
    public function expireCurrent(): void {
        foreach (array_keys($this->values) as $key) {
            if (!str_ends_with($key, 'Last')) unset($this->values[$key]);
        }
    }
}
class CentralTestSettings {
    public string $address;
    public string $network = 'bsc-tokens';
    public function exchangeGet($exchange, $key, $default) {
        return match ($key) {
            'withdraw_usdt_address'=>$this->address,
            'withdraw_usdt_blockchain_key'=>$this->network,
            default=>throw new RuntimeException('Unexpected setting access'),
        };
    }
}
$cache = new CentralTestCache(); $settings = new CentralTestSettings(); $settings->address = $address;
Yii::$app = (object) ['cache'=>$cache, 'settings'=>$settings];
$service = new CentralWalletService($reader); $mode = 'ok';
$good = $service->status();
checkCentral($good['online'] && !$good['stale'] && $good['usdt_balance'] === '2.99', 'Connected service');
$before = count($calls); $mode = 'offline';
checkCentral($service->status() === $good && count($calls) === $before, 'Cache avoids repeated RPC calls');
$cache->expireCurrent(); $stale = $service->status();
checkCentral(!$stale['online'] && $stale['stale'] && $stale['usdt_balance'] === '2.99', 'Outage retains last known balance');
checkCentral($stale['checked_at'] === $good['checked_at'], 'Stale data keeps original timestamp');
$settings->address = '0xEe018CCD95C6bA79b4E50694EFf1EA6CE576012f'; $unknown = $service->status();
checkCentral(!$unknown['stale'] && $unknown['usdt_balance'] === null, 'Another address cannot inherit a cached balance');
$settings->network = 'other-network';
checkCentral(str_contains($service->status()['error'], 'BEP-20'), 'Wrong withdrawal network is explicit');
$settings->address = '';
checkCentral($service->status()['usdt_balance'] === null, 'Unconfigured wallet does not show a fake zero');
echo "OK: {$checks} central wallet checks\n";
