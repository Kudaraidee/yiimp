<?php
namespace app\services;

use app\components\rpc\WalletRPC;

/** Bounded, node-only explorer reads. Never invokes wallet/accounting methods. */
class ExplorerDataService
{
    public const PAGE_SIZE = 12;
    private ?object $rpc;
    private ?object $cache;
    private string $scope;
    public string $family;

    public function __construct(protected object $coin, ?object $rpc = null, ?object $cache = null)
    {
        $this->rpc = $rpc;
        $this->cache = $cache ?? (class_exists('Yii', false) && \Yii::$app ? \Yii::$app->cache : null);
        $encoding = strtoupper((string) ($coin->rpcencoding ?? ''));
        $this->family = ($coin->algo ?? '') === 'progpowz' || $encoding === 'ZANO' ? 'zano'
            : (in_array($encoding, ['GETH', 'NIRO'], true) ? 'evm' : ($encoding === 'XMR' ? 'cryptonote' : 'utxo'));
        $this->scope = hash('sha256', json_encode([$coin->id ?? 0, $coin->rpchost ?? '', $coin->rpcport ?? 0, $this->family]));
    }

    private function rpc(): object
    {
        return $this->rpc ??= new WalletRPC($this->coin);
    }

    protected function node(string $method, ...$params)
    {
        try { return $this->rpc()->$method(...$params); }
        catch (\Throwable $e) { return false; }
    }

    protected function remember(string $key, callable $read, int $ttl = 15)
    {
        $key = 'explorer-v2:' . $this->scope . ':' . $key;
        $hit = $this->cache ? $this->cache->get($key) : false;
        if (is_array($hit) && array_key_exists('value', $hit)) return $hit['value'];
        $value = $read();
        // Short negative caching also bounds repeated unavailable/unknown lookups.
        if ($this->cache) $this->cache->set($key, ['value' => $value], $value === false ? 5 : $ttl);
        return $value;
    }

    public static function validHash(string $hash): bool
    {
        return (bool) preg_match('/^(?:0x)?[a-f0-9]{64}$/iD', $hash);
    }

    public static function quantity($value): ?int
    {
        if (is_int($value)) return $value >= 0 ? $value : null;
        if (!is_string($value)) return null;
        if (preg_match('/^0x[0-9a-f]{1,12}$/iD', $value)) return (int) hexdec(substr($value, 2));
        return preg_match('/^\d{1,12}$/D', $value) ? (int) $value : null;
    }

    /** Exact conversion of native integer units, including 256-bit EVM values. */
    public static function units($value, int $decimals): ?string
    {
        $value = (string) $value;
        if (preg_match('/^0x[0-9a-f]{1,64}$/iD', $value)) {
            $decimal = '0';
            foreach (str_split(substr($value, 2)) as $digit) {
                $carry = hexdec($digit); $next = '';
                for ($i = strlen($decimal) - 1; $i >= 0; --$i) {
                    $n = (int) $decimal[$i] * 16 + $carry;
                    $next = ($n % 10) . $next; $carry = intdiv($n, 10);
                }
                $decimal = ($carry ? (string) $carry : '') . $next;
            }
            $value = $decimal;
        }
        if (!preg_match('/^\d{1,80}$/D', $value)) return null;
        $value = str_pad(ltrim($value, '0') ?: '0', $decimals + 1, '0', STR_PAD_LEFT);
        if ($decimals === 0) return $value;
        return rtrim(rtrim(substr($value, 0, -$decimals) . '.' . substr($value, -$decimals), '0'), '.');
    }

    public function summary(): array
    {
        return $this->remember('summary', function () {
            $info = [];
            if ($this->family !== 'utxo') {
                $info = $this->node('getmininginfo');
                $height = is_array($info) ? self::quantity($info['blocks'] ?? null) : null;
                if ($height === null && $this->family === 'cryptonote' && isset($info['height'])) $height = max(0, (int) $info['height'] - 1);
            } else {
                $height = self::quantity($this->node('getblockcount'));
            }
            $info = is_array($info) ? $info : [];
            return ['online' => $height !== null, 'height' => $height,
                'target' => isset($info['target_height']) ? (int) $info['target_height'] : null,
                'connections' => $info['connections'] ?? $this->coin->connections ?? null,
                'difficulty' => $info['difficulty'] ?? $this->coin->difficulty ?? null,
                'hashrate' => $info['networkhashps'] ?? $info['networkhps'] ?? $this->coin->network_hash ?? null,
                'updated_at' => time(), 'family' => $this->family];
        }, 10);
    }

    public function hashAt(int $height)
    {
        if ($height < 0) return false;
        return $this->remember('height:' . $height, function () use ($height) {
            if ($this->family === 'zano') {
                // Header RPCs can return BUSY during initial sync, while the
                // native explorer's main-chain batch API remains available.
                $result = $this->node('getzanoblocks', $height, 1);
                foreach (is_array($result) ? ($result['blocks'] ?? []) : [] as $raw) {
                    if ((int) ($raw['height'] ?? -1) === $height && self::validHash((string) ($raw['id'] ?? ''))) return $raw['id'];
                }
                return false;
            }
            $hash = $this->node('getblockhash', $height);
            return is_string($hash) && self::validHash($hash) ? $hash : false;
        });
    }

    private function blockData(array $raw): array|false
    {
        $native = $this->family === 'zano';
        $hash = $raw[$native ? 'id' : 'hash'] ?? '';
        if (!is_string($hash) || !self::validHash($hash)) return false;
        $object = $native ? json_decode($raw['object_in_json'] ?? '', true, 512, JSON_BIGINT_AS_STRING) : [];
        $txs = $native ? ($raw['transactions_details'] ?? []) : ($raw['tx'] ?? []);
        $txids = [];
        foreach ($txs as $tx) {
            $id = is_string($tx) ? $tx : ($tx['id'] ?? $tx['txid'] ?? $tx['hash'] ?? '');
            if (is_string($id) && self::validHash($id)) $txids[] = $id;
        }
        $height = self::quantity($raw['height'] ?? null);
        if ($height === null) return false;
        // Zano's block_cumulative_size excludes its generation transaction and
        // block_tself_size is not populated by this daemon. Report the actual
        // transaction bytes under a distinct UI label instead of a fake block size.
        $txSizes = $native ? array_column($txs, 'blob_size') : [];
        $nativeSize = $txs && count($txSizes) === count($txs) ? array_sum($txSizes) : null;
        return ['hash' => $hash, 'height' => $height,
            'time' => (int) ($raw[$native ? 'timestamp' : 'time'] ?? 0),
            'size' => $native ? $nativeSize : ($raw['size'] ?? null),
            'difficulty' => $raw['difficulty'] ?? null,
            'previous' => $raw[$native ? 'prev_id' : 'previousblockhash'] ?? '',
            'next' => $raw['nextblockhash'] ?? '',
            'orphan' => !empty($raw['is_orphan']) || (int) ($raw['confirmations'] ?? 0) < 0,
            'canonical' => $native ? empty($raw['is_orphan']) : null,
            'type' => $native && is_array($object) && isset($object['flags']) ? (((int) $object['flags'] & 1) ? 'PoS' : 'PoW')
                : (str_contains((string) ($raw['flags'] ?? ''), 'proof-of-stake') ? 'PoS' : null),
            'txids' => $txids, 'tx_count' => count($txids),
            'version' => $native ? ($object['major_version'] ?? null) : ($this->family === 'evm' ? null : ($raw['version'] ?? null)),
            'merkle_root' => $native ? null : ($raw['merkleroot'] ?? null),
            'nonce' => $native ? ($object['nonce'] ?? null) : ($raw['nonce'] ?? null),
            'gas_used' => $this->family === 'evm' ? self::quantity($raw['gasUsed'] ?? null) : null,
            'gas_limit' => $this->family === 'evm' ? self::quantity($raw['gasLimit'] ?? null) : null];
    }

    public function blocks(int $start): array
    {
        $start = max(0, $start);
        return $this->remember('blocks:' . $start, function () use ($start) {
            $blocks = []; $count = min(self::PAGE_SIZE, $start + 1);
            if ($this->family === 'zano') {
                $result = $this->node('getzanoblocks', $start - $count + 1, $count);
                foreach (is_array($result) ? ($result['blocks'] ?? []) : [] as $raw) {
                    $block = $this->blockData($raw);
                    if ($block !== false) $blocks[] = $block;
                }
                usort($blocks, static fn($a, $b) => $b['height'] <=> $a['height']);
            } else {
                for ($height = $start; $height > $start - $count; --$height) {
                    $hash = $this->hashAt($height);
                    if ($hash === false) break;
                    $block = $this->block($hash);
                    if ($block === false) break;
                    $blocks[] = $block;
                }
            }
            return $blocks;
        });
    }

    public function block(string $hash): array|false
    {
        if (!self::validHash($hash)) return false;
        return $this->remember('block:' . strtolower($hash), function () use ($hash) {
            if ($this->family === 'zano') {
                $native = $this->node('getzanoblockdetails', $hash);
                if (!is_array($native)) $native = $this->node('getzanoaltblockdetails', $hash);
                $raw = is_array($native) ? ($native['block_details'] ?? null) : null;
            } else {
                $raw = $this->node('getblock', $hash);
            }
            $block = is_array($raw) ? $this->blockData($raw) : false;
            if ($block === false || strtolower($block['hash']) !== strtolower($hash)) return false;
            if ($this->family !== 'zano') {
                $canonical = $this->hashAt($block['height']);
                if ($canonical !== false) {
                    $block['canonical'] = strtolower($canonical) === strtolower($hash) && !$block['orphan'];
                    if (!$block['canonical']) $block['orphan'] = true;
                }
            }
            return $block;
        });
    }

    public function transaction(string $txid, string $blockHint = ''): array|false
    {
        if (!self::validHash($txid) || ($blockHint !== '' && !self::validHash($blockHint))) return false;
        return $this->remember('tx:' . strtolower($txid) . ':' . strtolower($blockHint), function () use ($txid, $blockHint) {
            // No gettransaction fallback: it can query a wallet or fabricate an
            // EVM coinbase record from a block hash. Explorer uses public tx data.
            $context = false;
            if ($blockHint !== '' && $this->family === 'utxo') {
                $context = $this->block($blockHint);
                if ($context === false || !in_array(strtolower($txid), array_map('strtolower', $context['txids']), true)) return false;
                // NEB's existing adapter decodes verbose block transactions via
                // its per-instance block cache instead of Bitcoin's txindex.
                if (($this->coin->algo ?? '') === 'nebhash' || ($this->coin->symbol ?? '') === 'NEB') $this->node('getblock', $blockHint);
                $raw = $this->node('getrawtransaction', $txid, 1, $blockHint);
                if (!is_array($raw)) $raw = $this->node('getrawtransaction', $txid, 1);
            } else {
                $raw = $this->family === 'zano' ? $this->node('getzanotransaction', $txid) : $this->node('getrawtransaction', $txid, 1);
            }
            if (!is_array($raw) && $this->family === 'utxo' && $blockHint === '') {
                // Some pool nodes deliberately have no full transaction index.
                // Resolve a recent ID within the same bounded block page, then
                // ask for its known containing block instead of reindexing.
                $summary = $this->summary();
                if ($summary['online']) {
                    foreach ($this->blocks($summary['height']) as $recent) {
                        if (in_array(strtolower($txid), array_map('strtolower', $recent['txids']), true)) {
                            return $this->transaction($txid, $recent['hash']);
                        }
                    }
                }
            }
            if (!is_array($raw)) return false;
            $id = $raw['txid'] ?? $raw['id'] ?? $raw['hash'] ?? '';
            if (!is_string($id) || strtolower($id) !== strtolower($txid)) return false;
            if ($this->family === 'evm' && !isset($raw['hash'])) return false;
            $blockHash = $context !== false ? $context['hash'] : ($raw['blockhash'] ?? $raw['blockHash'] ?? '');
            $height = self::quantity($raw['blockNumber'] ?? null);
            if ($this->family === 'zano' && isset($raw['keeper_block']) && (int) $raw['keeper_block'] >= 0) {
                $height = (int) $raw['keeper_block'];
                $blockHash = $this->hashAt($height) ?: '';
            }
            $block = $context !== false ? $context : ($blockHash && self::validHash($blockHash) ? $this->block($blockHash) : false);
            if ($block !== false) $height = $block['height'];
            // Check membership rather than treating any supplied block number
            // as proof of confirmation. Pending and unavailable stay distinct.
            $included = $block !== false && in_array(strtolower($txid), array_map('strtolower', $block['txids']), true);
            $inputs = []; $outputs = [];
            if ($this->family === 'evm') {
                $inputs[] = ['address' => (string) ($raw['from'] ?? ''), 'value' => null];
                $outputs[] = ['address' => (string) ($raw['to'] ?? ''), 'value' => self::units($raw['value'] ?? '', 18)];
            } elseif ($this->family === 'utxo') {
                foreach (array_slice($raw['vin'] ?? [], 0, 100) as $input) {
                    $inputs[] = ['coinbase' => isset($input['coinbase']), 'txid' => $input['txid'] ?? '',
                        'vout' => $input['vout'] ?? null, 'address' => $input['addr'] ?? '', 'value' => null];
                }
                foreach (array_slice($raw['vout'] ?? [], 0, 100) as $output) {
                    $script = $output['scriptPubKey'] ?? [];
                    $outputs[] = ['address' => $script['address'] ?? implode(', ', $script['addresses'] ?? []),
                        'value' => isset($output['value']) && is_numeric($output['value']) ? number_format((float) $output['value'], 8, '.', '') : null,
                        'type' => $script['type'] ?? '', 'index' => $output['n'] ?? null];
                }
            }
            return ['hash' => $id, 'blockhash' => $blockHash, 'height' => $height,
                'included' => $included, 'orphan' => $block !== false && $block['orphan'],
                'confirmed' => $included && $block['canonical'] === true,
                'time' => $block !== false ? $block['time'] : (int) ($raw['blocktime'] ?? $raw['time'] ?? $raw['timestamp'] ?? 0),
                'size' => $raw['size'] ?? $raw['vsize'] ?? $raw['blob_size'] ?? null,
                'version' => $raw['version'] ?? null,
                'fee' => $this->family === 'zano' ? self::units($raw['fee'] ?? '', 12) : null,
                'gas' => $this->family === 'evm' ? self::quantity($raw['gas'] ?? null) : null,
                'gas_price' => $this->family === 'evm' ? self::units($raw['gasPrice'] ?? '', 18) : null,
                'nonce' => $this->family === 'evm' ? self::quantity($raw['nonce'] ?? null) : null,
                'inputs' => $inputs, 'outputs' => $outputs,
                'inputs_total' => count($raw['vin'] ?? []), 'outputs_total' => count($raw['vout'] ?? []),
                'private' => $this->family === 'zano'];
        });
    }
}
