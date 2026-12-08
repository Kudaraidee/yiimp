<?php
namespace app\components\rpc;

/** Framework-independent Zano adapter, also used by the legacy web backend. */
class ZanoRPC
{
    public ?string $error = null;
    private object $coin;
    private $transport;
    private ?array $info = null;
    private array $blocks = [];

    public function __construct(object $coin, ?callable $transport = null)
    {
        $this->coin = $coin;
        $this->transport = $transport;
    }

    private function setting(string $key, string $default = ''): string
    {
        foreach (['YIIMP_', 'YAAMP_'] as $prefix) {
            if (defined($prefix . $key)) return (string) constant($prefix . $key);
        }
        $value = getenv('YIIMP_' . $key);
        return $value === false ? $default : $value;
    }

    public static function atomicAmount($amount): int
    {
        $text = is_float($amount) ? sprintf('%.12F', $amount) : (string) $amount;
        if (!preg_match('/^(\d+)(?:\.(\d{1,12}))?$/D', $text, $m)) {
            throw new \InvalidArgumentException('Invalid Zano amount');
        }
        $whole = ltrim($m[1], '0') ?: '0';
        if (strlen($whole) > 7 || (int) $whole > intdiv(PHP_INT_MAX, 1000000000000)) {
            throw new \InvalidArgumentException('Zano amount exceeds integer range');
        }
        $base = (int) $whole * 1000000000000;
        $fraction = (int) str_pad($m[2] ?? '', 12, '0');
        if ($fraction > PHP_INT_MAX - $base) throw new \InvalidArgumentException('Zano amount overflow');
        return $base + $fraction;
    }

    public static function walletToken(string $body, string $secret): string
    {
        // Native Zano uses standard base64 JWT segments and binds each token
        // to the exact request body plus a one-use salt.
        $header = rtrim(base64_encode('{"alg":"HS256","typ":"JWT"}'), '=');
        $payload = rtrim(base64_encode(json_encode([
            'body_hash' => hash('sha256', $body), 'salt' => bin2hex(random_bytes(16)),
            'iat' => time(), 'exp' => time() + 60,
        ])), '=');
        $data = $header . '.' . $payload;
        return $data . '.' . rtrim(base64_encode(hash_hmac('sha256', $data, $secret, true)), '=');
    }

    protected function request(string $method, array $params = [], bool $wallet = false)
    {
        $this->error = null;
        try {
            if ($this->transport) {
                $response = ($this->transport)($method, $params, $wallet);
            } else {
                $host = (string) ($this->coin->rpchost ?? '127.0.0.1');
                if (!preg_match('#^https?://#', $host)) $host = 'http://' . $host;
                $url = rtrim($host, '/') . ':' . (int) $this->coin->rpcport . '/json_rpc';
                if ($wallet) {
                    $url = $this->setting('ZANO_WALLET_RPC_URL');
                    if ($url === '') throw new \RuntimeException('Zano wallet RPC is not configured');
                }
                $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method,
                    'params' => $params ?: (object) []], JSON_THROW_ON_ERROR);
                $headers = ['Content-Type: application/json'];
                if ($wallet) {
                    $secret = $this->setting('ZANO_WALLET_JWT_SECRET');
                    $file = $this->setting('ZANO_WALLET_JWT_SECRET_FILE');
                    if ($file !== '' && is_readable($file)) $secret = trim(file_get_contents($file));
                    if ($secret !== '') $headers[] = 'Zano-Access-Token: ' . self::walletToken($body, $secret);
                }
                $ch = curl_init($url);
                curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 15]);
                if (!$wallet && !empty($this->coin->rpcuser)) {
                    curl_setopt($ch, CURLOPT_USERPWD, $this->coin->rpcuser . ':' . ($this->coin->rpcpasswd ?? ''));
                }
                $raw = curl_exec($ch);
                $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $error = curl_error($ch);
                curl_close($ch);
                if ($raw === false || $status !== 200) throw new \RuntimeException($error ?: "Zano RPC HTTP {$status}");
                $response = json_decode($raw, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            }
            if (!is_array($response) || !array_key_exists('result', $response)) {
                throw new \RuntimeException($response['error']['message'] ?? 'Invalid Zano RPC response');
            }
            if (!empty($response['error'])) throw new \RuntimeException($response['error']['message'] ?? 'Zano RPC error');
            $result = $response['result'];
            if (is_array($result) && isset($result['status']) && $result['status'] !== 'OK') {
                throw new \RuntimeException('Zano RPC: ' . $result['status']);
            }
            return $result;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    private function nodeInfo()
    {
        if ($this->info !== null) return $this->info;
        $raw = $this->request('getinfo', ['flags' => 0x1b]);
        if (!is_array($raw)) return false;
        $peers = (int) ($raw['outgoing_connections_count'] ?? 0) + (int) ($raw['incoming_connections_count'] ?? 0);
        $height = (int) ($raw['height'] ?? 0);
        $target = max($height, (int) ($raw['max_net_seen_height'] ?? $height));
        $synced = (int) ($raw['daemon_network_state'] ?? -1) === 2 && $peers > 0 && $height >= $target;
        return $this->info = array_merge($raw, [
            'blocks' => max(0, $height - 1), 'target_height' => max(0, $target - 1),
            'difficulty' => (float) ($raw['pow_difficulty'] ?? 0), 'connections' => $peers,
            'networkhashps' => (float) ($raw['current_network_hashrate_50'] ?? 0),
            'synced' => $synced, 'initialblockdownload' => !$synced,
            'errors' => $synced ? '' : "Zano syncing: {$height}/{$target}",
            'paytxfee' => (float) ($raw['minimum_fee'] ?? 10000000000) / 1e12,
        ]);
    }

    private function peers()
    {
        // This daemon has no peer-address JSON RPC. A local, read-only helper
        // publishes only established sockets owned by its current process.
        $file = $this->setting('ZANO_PEERS_FILE');
        if ($file === '' || !is_readable($file)) {
            $this->error = 'Zano peer address snapshot is not available';
            return false;
        }
        try {
            $raw = file_get_contents($file, false, null, 0, 131073);
            if ($raw === false || strlen($raw) > 131072) throw new \RuntimeException('Invalid Zano peer snapshot');
            $snapshot = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
            if (!is_array($snapshot)) throw new \RuntimeException('Invalid Zano peer snapshot');
            $host = (string) ($this->coin->rpchost ?? '127.0.0.1');
            if (preg_match('#^https?://#', $host)) $host = (string) parse_url($host, PHP_URL_HOST);
            $host = trim($host, '[]');
            $snapshotHost = trim((string) ($snapshot['rpc_host'] ?? ''), '[]');
            if ($host === 'localhost') $host = '127.0.0.1';
            if ($snapshotHost === 'localhost') $snapshotHost = '127.0.0.1';
            $loopback = ['localhost', '127.0.0.1', '::1'];
            if (!in_array($host, $loopback, true) || $host !== $snapshotHost ||
                (int) ($snapshot['rpc_port'] ?? 0) !== (int) ($this->coin->rpcport ?? 0) ||
                !is_numeric($snapshot['generated_at'] ?? null) ||
                time() - (float) $snapshot['generated_at'] > 45 || (float) $snapshot['generated_at'] > time() + 5 ||
                !is_array($snapshot['peers'] ?? null) || count($snapshot['peers']) > 1024) {
                throw new \RuntimeException('Zano peer snapshot is stale or belongs to another node');
            }
            $peers = [];
            foreach ($snapshot['peers'] as $peer) {
                if (!is_array($peer) || !is_string($peer['addr'] ?? null) || !is_bool($peer['inbound'] ?? null)) continue;
                $address = parse_url('tcp://' . $peer['addr']);
                if ($address === false || !filter_var(trim($address['host'] ?? '', '[]'), FILTER_VALIDATE_IP) ||
                    count(array_diff(array_keys($address), ['scheme', 'host', 'port'])) > 0 ||
                    ($address['port'] ?? 0) < 1 || ($address['port'] ?? 0) > 65535) continue;
                $peers[] = ['addr' => $peer['addr'], 'inbound' => $peer['inbound'], 'source' => 'local-socket-snapshot'];
            }
            return $peers;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    private function walletInfo()
    {
        $wallet = $this->request('get_wallet_info', [], true);
        if (!is_array($wallet)) return false;
        if (empty($wallet['address']) || $wallet['address'] !== (string) $this->coin->master_wallet) {
            $this->error = 'Zano wallet address does not match the pool master wallet';
            return false;
        }
        return $wallet;
    }

    private function getInfo()
    {
        $this->info = null;
        $info = $this->nodeInfo();
        if ($info === false) return false;
        $info['balance'] = null;
        $info['wallet_ready'] = false;
        $wallet = $this->walletInfo();
        if ($wallet !== false) {
            $balance = $this->request('getbalance', [], true);
            if (is_array($balance) && isset($balance['unlocked_balance'])) {
                $info['unlocked_atomic'] = (string) $balance['unlocked_balance'];
                $info['unlocked_balance'] = (float) $balance['unlocked_balance'] / 1e12;
                // Use total wallet balance for pool accounting/display; unlocked is
                // tracked separately because recent Zano outputs may be temporarily locked.
                $info['balance'] = (float) ($balance['balance'] ?? $balance['unlocked_balance']) / 1e12;
                $info['wallet_balance'] = (float) ($balance['balance'] ?? 0) / 1e12;
                // Wallet current_height is the tip index; daemon height is chain size.
                $info['wallet_height'] = (int) ($wallet['current_height'] ?? -1);
                $info['wallet_ready'] = $info['synced'] && empty($wallet['is_whatch_only']) &&
                    $info['wallet_height'] >= (int) $info['blocks'];
            }
        }
        if ($this->error) $info['wallet_error'] = $this->error;
        // Wallet availability must not make the node/explorer look offline.
        $this->error = null;
        return $info;
    }

    private function atomicInteger($value): int
    {
        $text = (string) $value;
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^\d{1,19}$/D', $text)) {
            throw new \RuntimeException('Invalid Zano reward data');
        }
        $text = ltrim($text, '0') ?: '0';
        if (strlen($text) > strlen((string) PHP_INT_MAX) ||
            (strlen($text) === strlen((string) PHP_INT_MAX) && strcmp($text, (string) PHP_INT_MAX) > 0)) {
            throw new \RuntimeException('Zano reward data exceeds integer range');
        }
        return (int) $text;
    }

    // Exact product / median / median, matching Zano's integer penalty formula.
    // Decimal digits avoid overflowing PHP integers while multiplying atomic units.
    private function penalizedReward(int $base, int $size, int $median): int
    {
        $number = (string) $base;
        foreach ([2 * $median - $size, $size] as $factor) {
            $carry = 0; $out = '';
            for ($i = strlen($number) - 1; $i >= 0; --$i) {
                $value = (int) $number[$i] * $factor + $carry;
                $out = ($value % 10) . $out;
                $carry = intdiv($value, 10);
            }
            $number = (string) $carry . $out;
            $number = ltrim($number, '0') ?: '0';
        }
        for ($pass = 0; $pass < 2; ++$pass) {
            $remainder = 0; $out = '';
            for ($i = 0; $i < strlen($number); ++$i) {
                $value = $remainder * 10 + (int) $number[$i];
                $out .= (string) intdiv($value, $median);
                $remainder = $value % $median;
            }
            $number = ltrim($out, '0') ?: '0';
        }
        return $this->atomicInteger($number);
    }

    private function blockReward(array $header): int|false
    {
        // Header reward is the change in already_generated_coins after HF4:
        // it includes burned fees/coins and can even be zero for negative issuance.
        // summary_reward/penalty also cannot decode confidential coinbase outputs.
        // Reproduce the consensus subsidy from this block's base reward and size.
        $res = $this->request('get_main_block_details', ['id' => $header['hash']]);
        if ($res === false) return false;
        try {
            $block = $res['block_details'] ?? [];
            if (strtolower((string) ($block['id'] ?? '')) !== strtolower($header['hash']) ||
                $this->atomicInteger($block['height'] ?? null) !== (int) $header['height']) {
                throw new \RuntimeException('Zano reward block mismatch');
            }
            $raw = json_decode($block['object_in_json'] ?? '', true, 512, JSON_THROW_ON_ERROR);
            $version = $this->atomicInteger($raw['miner_tx']['version'] ?? null);
            if ($version < 2) return $this->atomicInteger($header['reward'] ?? null);
            $base = $this->atomicInteger($block['base_reward'] ?? null);
            $size = $this->atomicInteger($block['block_cumulative_size'] ?? null);
            if ($base <= 0 || $size > 2147483647) throw new \RuntimeException('Invalid Zano subsidy or block size');
            // CURRENCY_BLOCK_GRANTED_FULL_REWARD_ZONE / CURRENCY_REWARD_BLOCKS_WINDOW.
            if ($size <= 125000 || (int) $header['height'] === 0) return $base;
            $count = min(400, (int) $header['height']);
            $start = (int) $header['height'] - $count;
            $history = $this->request('get_blocks_details', ['height_start' => $start,
                'count' => $count, 'ignore_transactions' => true]);
            if ($history === false) return false;
            $blocks = $history['blocks'] ?? [];
            if (!is_array($blocks) || count($blocks) !== $count) throw new \RuntimeException('Incomplete Zano reward window');
            usort($blocks, static fn($a, $b) => ($a['height'] ?? -1) <=> ($b['height'] ?? -1));
            $sizes = []; $previous = null;
            foreach ($blocks as $index => $item) {
                $id = strtolower((string) ($item['id'] ?? ''));
                if ($this->atomicInteger($item['height'] ?? null) !== $start + $index ||
                    !preg_match('/^[0-9a-f]{64}$/D', $id) || !empty($item['is_orphan']) ||
                    ($previous !== null && strtolower((string) ($item['prev_id'] ?? '')) !== $previous)) {
                    throw new \RuntimeException('Invalid Zano reward window');
                }
                $itemSize = $this->atomicInteger($item['block_cumulative_size'] ?? null);
                if ($itemSize > 2147483647) throw new \RuntimeException('Invalid Zano reward window size');
                $sizes[] = $itemSize; $previous = $id;
            }
            if ($previous !== strtolower((string) ($header['prev_hash'] ?? ''))) throw new \RuntimeException('Zano reward window does not match parent');
            sort($sizes, SORT_NUMERIC); $middle = intdiv(count($sizes), 2);
            $median = count($sizes) % 2 ? $sizes[$middle] : intdiv($sizes[$middle - 1] + $sizes[$middle], 2);
            $median = max(125000, $median);
            if ($size <= $median) return $base;
            if ($size > 2 * $median) throw new \RuntimeException('Zano block exceeds reward size limit');
            return $this->penalizedReward($base, $size, $median);
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    private function block(string $hash)
    {
        $hash = strtolower(preg_replace('/^0x/i', '', $hash));
        if (!preg_match('/^[0-9a-f]{64}$/D', $hash)) { $this->error = 'Invalid Zano block hash'; return false; }
        if (isset($this->blocks[$hash])) return $this->blocks[$hash];
        $res = $this->request('getblockheaderbyhash', ['hash' => $hash]);
        if (!is_array($res) || !isset($res['block_header'])) return false;
        $h = $res['block_header'];
        if (strtolower($h['hash'] ?? '') !== $hash) { $this->error = 'Zano block hash mismatch'; return false; }
        $orphan = !empty($h['orphan_status']);
        if (!$orphan) {
            // Zano's header-by-hash handler can report orphan_status=false for
            // alternate blocks too. Compare with the canonical hash at height.
            $main = $this->request('getblockheaderbyheight', ['height' => (int) $h['height']]);
            if (!is_array($main) || empty($main['block_header']['hash'])) return false;
            $orphan = strtolower($main['block_header']['hash']) !== $hash;
        }
        $conf = $orphan ? -1 : (int) ($h['depth'] ?? 0) + 1;
        $reward = $orphan ? 0 : $this->blockReward($h);
        if ($reward === false) return false;
        $block = array_merge($h, ['hash' => $hash, 'confirmations' => $conf,
            'previousblockhash' => $h['prev_hash'] ?? '', 'time' => $h['timestamp'] ?? 0,
            'difficulty' => (float) ($h['difficulty'] ?? 0), 'version' => (int) ($h['major_version'] ?? 0), 'tx' => [$hash],
            'reward' => $reward / 1e12]);
        // Use the block hash as the pool reward identifier, like the GETH
        // adapter. Confirmation accounting never invents a Bitcoin wallet tx.
        return $this->blocks[$hash] = $block;
    }

    private function generation(string $hash)
    {
        $block = $this->block($hash);
        if ($block === false) return false;
        $category = $block['confirmations'] < 0 ? 'orphan' :
            ($block['confirmations'] >= max(1, (int) ($this->coin->mature_blocks ?? 60)) ? 'generate' : 'immature');
        return ['txid' => $block['hash'], 'blockhash' => $block['hash'], 'blocktime' => $block['time'],
            'time' => $block['time'], 'generated' => true, 'confirmations' => $block['confirmations'],
            'amount' => $category === 'orphan' ? 0 : $block['reward'],
            'details' => [['category' => $category, 'address' => $this->coin->master_wallet,
                'amount' => $category === 'orphan' ? 0 : $block['reward']]]];
    }

    private function transfer(array $addresses)
    {
        $info = $this->getInfo();
        if (!$info || !$info['wallet_ready'] || $info['balance'] === null) {
            $this->error = $info['wallet_error'] ?? 'Zano node/wallet is not synchronized';
            return false;
        }
        try {
            $destinations = []; $total = 0;
            foreach ($addresses as $address => $amount) {
                $valid = $this->request('split_integrated_address', ['integrated_address' => $address], true);
                if (!is_array($valid) || empty($valid['standard_address'])) return false;
                $atomic = self::atomicAmount($amount);
                if ($atomic <= 0 || $atomic > PHP_INT_MAX - $total) throw new \RuntimeException('Invalid Zano payout amount');
                $total += $atomic;
                $destinations[] = ['address' => $address, 'amount' => $atomic];
            }
            if (!$destinations) throw new \RuntimeException('No Zano payout destinations');
            $fee = (int) ($info['minimum_fee'] ?? 10000000000);
            $unlocked = $info['unlocked_atomic'];
            if (strlen($unlocked) > strlen((string) PHP_INT_MAX) ||
                (strlen($unlocked) === strlen((string) PHP_INT_MAX) && strcmp($unlocked, (string) PHP_INT_MAX) > 0)) {
                $unlocked = PHP_INT_MAX;
            }
            if ($total > (int) $unlocked - $fee) throw new \RuntimeException('Insufficient unlocked Zano balance');
            $res = $this->request('transfer', ['destinations' => $destinations, 'fee' => $fee,
                'mixin' => 15, 'payment_id' => '', 'comment' => 'Yiimp pool payout'], true);
            if (is_array($res) && preg_match('/^[a-f0-9]{64}$/iD', (string) ($res['tx_hash'] ?? ''))) return $res['tx_hash'];
            $this->error = $this->error ?: 'Zano transfer returned no transaction hash';
        } catch (\Throwable $e) { $this->error = $e->getMessage(); }
        return false;
    }

    public function getError(): ?string { return $this->error; }
    public function __call(string $method, array $params) { return $this->call($method, $params); }

    public function call(string $method, array $params = [])
    {
        $this->error = null;
        switch (strtolower($method)) {
            case 'getinfo': return $this->getInfo();
            case 'getmininginfo': return $this->nodeInfo();
            case 'getdifficulty': $i = $this->nodeInfo(); return $i === false ? false : $i['difficulty'];
            case 'getblockcount': $i = $this->nodeInfo(); return $i === false ? false : $i['blocks'];
            case 'getconnectioncount': $i = $this->nodeInfo(); return $i === false ? false : $i['connections'];
            case 'getnetworkhashps': $i = $this->nodeInfo(); return $i === false ? false : $i['networkhashps'];
            case 'getpeerinfo': return $this->peers();
            case 'getblockhash':
                $r = $this->request('getblockheaderbyheight', ['height' => (int) ($params[0] ?? 0)]);
                return is_array($r) ? ($r['block_header']['hash'] ?? false) : false;
            case 'getblock': return $this->block((string) ($params[0] ?? ''));
            case 'gettransaction': return $this->generation((string) ($params[0] ?? ''));
            case 'getrawtransaction':
                $hash = (string) ($params[0] ?? '');
                if (isset($this->blocks[$hash])) return $this->generation($hash);
                $r = $this->request('get_tx_details', ['tx_hash' => $hash]);
                if (!is_array($r) || empty($r['tx_info'])) return false;
                $tx = $r['tx_info'];
                return array_merge($tx, ['txid' => $hash, 'hex' => $tx['blob'] ?? '',
                    'time' => $tx['timestamp'] ?? 0, 'vin' => [], 'vout' => []]);
            case 'getzanoblockdetails':
                return $this->request('get_main_block_details', ['id' => (string) ($params[0] ?? '')]);
            case 'getzanoaltblockdetails':
                return $this->request('get_alt_block_details', ['id' => (string) ($params[0] ?? '')]);
            case 'getzanoblocks':
                return $this->request('get_blocks_details', ['height_start' => max(0, (int) ($params[0] ?? 0)),
                    'count' => min(12, max(1, (int) ($params[1] ?? 12))), 'ignore_transactions' => true]);
            case 'getzanotransaction':
                $r = $this->request('get_tx_details', ['tx_hash' => (string) ($params[0] ?? '')]);
                return is_array($r) ? ($r['tx_info'] ?? false) : false;
            case 'getblocktemplate':
                return $this->request('getblocktemplate', ['wallet_address' => (string) $this->coin->master_wallet, 'pos_block' => false]);
            case 'validateaddress':
                $address = (string) ($params[0] ?? '');
                $r = $this->request('split_integrated_address', ['integrated_address' => $address], true);
                return ['isvalid' => is_array($r) && !empty($r['standard_address']),
                    'ismine' => $address === (string) $this->coin->master_wallet, 'address' => $address];
            case 'getaccountaddress': return (string) $this->coin->master_wallet;
            case 'getbalance': $i = $this->getInfo(); return $i !== false && $i['balance'] !== null ? $i['balance'] : false;
            case 'sendtoaddress': return $this->transfer([(string) ($params[0] ?? '') => $params[1] ?? 0]);
            case 'sendmany': return $this->transfer((array) ($params[1] ?? []));
            case 'listtransactions': return []; // Reward processing uses block hashes, not Bitcoin wallet history.
            default: $this->error = 'Unsupported Zano wallet method: ' . $method; return false;
        }
    }
}
