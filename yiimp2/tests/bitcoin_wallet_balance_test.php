<?php
// Standalone: php yiimp2/tests/bitcoin_wallet_balance_test.php
// Exercise both facades without contacting a daemon or loading a wallet.
require dirname(__DIR__) . '/components/rpc/WalletRPC.php';
require dirname(__DIR__, 2) . '/web/yaamp/core/common/util.php';
require dirname(__DIR__, 2) . '/web/yaamp/core/rpc/wallet-rpc.php';

class BalanceRpcStub
{
    public ?string $error = null;
    public array $calls = [];
    public function __construct(private array $responses) {}
    public function call(string $method, array $params = [])
    {
        $this->calls[] = $method;
        $result = $this->responses[$method] ?? false;
        $this->error = $result === false ? 'RPC unavailable' : null;
        return $result;
    }
    public function __call(string $method, array $params) { return $this->call($method, $params); }
    public function getError(): ?string { return $this->error; }
}

$cases = [
    'legacy wallet balance' => [['getwalletinfo'=>['balance'=>12.5]], 12.5, false, false],
    'reported zero balance' => [['getwalletinfo'=>['balance'=>0]], 0.0, false, false],
    'Telestai descriptor wallet' => [['getwalletinfo'=>['walletname'=>'pool'], 'getbalance'=>2106], 2106.0, true, false],
    'getbalance zero' => [['getwalletinfo'=>[], 'getbalance'=>0], 0.0, true, false],
    'trusted balance fallback' => [['getbalances'=>['mine'=>['trusted'=>7.25, 'immature'=>10], 'watchonly'=>['trusted'=>99]]], 7.25, true, true],
    'trusted zero fallback' => [['getbalances'=>['mine'=>['trusted'=>0, 'immature'=>10]]], 0.0, true, true],
    'unavailable wallet' => [[], null, true, true],
];
$checks = 0;
foreach ([\app\components\rpc\WalletRPC::class, \WalletRPC::class] as $class) {
    foreach ($cases as $name => [$responses, $expected, $getbalance, $getbalances]) {
        $stub = new BalanceRpcStub($responses + [
            'getmininginfo'=>['blocks'=>1234,'difficulty'=>2,'chain'=>'main'],
            'getnetworkinfo'=>['connections'=>8,'version'=>3000300],
        ]);
        $reflection = new ReflectionClass($class);
        $wallet = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('rpc')->setValue($wallet, $stub);
        $info = $wallet->getinfo();
        foreach ([
            $info['balance'] === $expected,
            $info['blocks'] === 1234 && $info['connections'] === 8,
            in_array('getbalance', $stub->calls, true) === $getbalance,
            in_array('getbalances', $stub->calls, true) === $getbalances,
        ] as $passed) {
            ++$checks;
            if (!$passed) throw new RuntimeException("{$class}: {$name} failed");
        }
    }
}
echo "OK: {$checks} Bitcoin wallet balance checks\n";
