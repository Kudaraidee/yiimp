<?php
namespace app\components\rpc;

/** Reads a USDT wallet on BNB Smart Chain. No signing or broadcast methods. */
class BscWalletReader
{
    public const CHAIN_ID = 56;
    public const USDT_CONTRACT = '0x55d398326f99059ff775485246999027b3197955';
    public const DEFAULT_RPC = 'https://bsc-dataseed.bnbchain.org';

    private string $url;
    private $transport;

    public function __construct(string $url = self::DEFAULT_RPC, ?callable $transport = null)
    {
        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || !parse_url($url, PHP_URL_HOST)) {
            throw new \InvalidArgumentException('The BSC RPC endpoint must use HTTPS');
        }
        $this->url = $url;
        $this->transport = $transport;
    }

    protected function batch(array $calls): array
    {
        $payload = [];
        foreach ($calls as $index => [$method, $params]) {
            if (!in_array($method, ['eth_chainId','eth_blockNumber','eth_getBalance','eth_call','eth_getCode',
                'eth_gasPrice','eth_estimateGas','eth_getTransactionCount','eth_getTransactionByHash',
                'eth_getTransactionReceipt','eth_getBlockByNumber'], true)) {
                throw new \InvalidArgumentException('RPC method is not permitted');
            }
            $payload[] = ['jsonrpc'=>'2.0', 'id'=>$index + 1, 'method'=>$method, 'params'=>$params];
        }
        if ($this->transport) {
            $response = ($this->transport)($payload);
        } else {
            $curl = curl_init($this->url);
            curl_setopt_array($curl, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_POSTFIELDS=>json_encode($payload, JSON_THROW_ON_ERROR),
                CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
                CURLOPT_CONNECTTIMEOUT=>3, CURLOPT_TIMEOUT=>10]);
            $raw = curl_exec($curl);
            $http = curl_getinfo($curl, CURLINFO_HTTP_CODE);
            curl_close($curl);
            if ($raw === false || $http !== 200) {
                throw new \RuntimeException('BSC RPC is unavailable');
            }
            $response = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }
        if (!is_array($response)) throw new \RuntimeException('Invalid BSC RPC response');
        $results = [];
        foreach ($response as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_int($item['id']) ||
                $item['id'] < 1 || $item['id'] > count($calls) || array_key_exists($item['id'], $results) ||
                !empty($item['error']) || !array_key_exists('result', $item)) {
                throw new \RuntimeException('BSC RPC returned an invalid or failed result');
            }
            $results[$item['id']] = $item['result'];
        }
        if (count($results) !== count($calls)) throw new \RuntimeException('Incomplete BSC RPC response');
        ksort($results);
        return array_values($results);
    }

    /** Convert uint256 hex amounts to exact decimal units without float arithmetic. */
    public static function units(string $hex, int $decimals = 18): string
    {
        if (!preg_match('/^0x[0-9a-f]{1,64}$/iD', $hex) || $decimals < 0 || $decimals > 36) {
            throw new \InvalidArgumentException('Invalid blockchain amount');
        }
        $value = '0';
        foreach (str_split(substr($hex, 2)) as $digit) {
            $carry = hexdec($digit);
            $next = '';
            for ($i = strlen($value) - 1; $i >= 0; --$i) {
                $n = ((int) $value[$i]) * 16 + $carry;
                $next = ($n % 10) . $next;
                $carry = intdiv($n, 10);
            }
            while ($carry) { $next = ($carry % 10) . $next; $carry = intdiv($carry, 10); }
            $value = ltrim($next, '0') ?: '0';
        }
        if (!$decimals) return $value;
        $value = str_pad($value, $decimals + 1, '0', STR_PAD_LEFT);
        $whole = substr($value, 0, -$decimals);
        $fraction = rtrim(substr($value, -$decimals), '0');
        return $fraction === '' ? $whole : $whole . '.' . $fraction;
    }

    public function snapshot(string $address): array
    {
        if (!preg_match('/^0x[0-9a-f]{40}$/iD', $address)) {
            throw new \InvalidArgumentException('Configure a valid BSC wallet address');
        }
        [$chain, $block] = $this->batch([['eth_chainId', []], ['eth_blockNumber', []]]);
        if (!is_string($chain) || !is_string($block)) throw new \RuntimeException('Invalid BSC chain response');
        if (self::units($chain, 0) !== (string) self::CHAIN_ID) {
            throw new \RuntimeException('The RPC endpoint is not BNB Smart Chain (chain 56)');
        }
        $blockNumber = self::units($block, 0);
        if (strlen($blockNumber) > 12) throw new \RuntimeException('Invalid BSC block number');
        $balanceCall = '0x70a08231' . str_pad(strtolower(substr($address, 2)), 64, '0', STR_PAD_LEFT);
        // Pin all balance reads to one block, including token metadata checks.
        [$bnb, $usdt, $decimals, $code] = $this->batch([
            ['eth_getBalance', [$address, $block]],
            ['eth_call', [['to'=>self::USDT_CONTRACT, 'data'=>$balanceCall], $block]],
            ['eth_call', [['to'=>self::USDT_CONTRACT, 'data'=>'0x313ce567'], $block]],
            ['eth_getCode', [self::USDT_CONTRACT, $block]],
        ]);
        foreach ([$bnb, $usdt, $decimals, $code] as $value) {
            if (!is_string($value)) throw new \RuntimeException('Invalid BSC balance response');
        }
        if (self::units($decimals, 0) !== '18' || !preg_match('/^0x[0-9a-f]+$/iD', $code) ||
            trim(substr($code, 2), '0') === '') {
            throw new \RuntimeException('The BSC USDT contract could not be verified');
        }
        return ['address'=>$address, 'chain_id'=>self::CHAIN_ID, 'block'=>(int) $blockNumber,
            'token_contract'=>self::USDT_CONTRACT, 'usdt_balance'=>self::units($usdt),
            'bnb_balance'=>self::units($bnb), 'checked_at'=>time()];
    }
}
