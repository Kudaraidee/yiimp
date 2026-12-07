<?php
namespace app\services;

/** Recent public address activity. No wallet imports, rescans or global index. */
class ExplorerAddressService extends ExplorerDataService
{
    public const WINDOW = 50;
    private const MAX_TRANSACTIONS = 300;
    private float $deadline = INF;

    protected function node(string $method, ...$params)
    {
        // Do not start further RPCs after the page's soft time budget. A single
        // in-flight request remains bounded by the existing RPC client timeout.
        return microtime(true) > $this->deadline ? false : parent::node($method, ...$params);
    }

    public static function looksLikeAddress(string $address): bool
    {
        return (bool) preg_match('/^(?:0x[0-9a-f]{40}|[1-9A-HJ-NP-Za-km-z]{26,40}|[1-9A-HJ-NP-Za-km-z]{95,106}|[a-z0-9]{1,20}1[02-9ac-hj-np-z]{6,90}|[a-z][a-z0-9]{1,20}:[a-z0-9]{20,100})$/iD', $address);
    }

    private function validate(string $address): string
    {
        if (!self::looksLikeAddress($address)) throw new \InvalidArgumentException('Invalid address format.');
        if ($this->family === 'evm') {
            if (!preg_match('/^0x[0-9a-f]{40}$/iD', $address)) throw new \InvalidArgumentException('Enter a 20-byte EVM address.');
            return strtolower($address);
        }
        $result = $this->remember('address-valid:' . hash('sha256', $address), fn() => $this->node('validateaddress', $address), 300);
        if (!is_array($result)) throw new \RuntimeException('The node could not validate this address. Please try again shortly.');
        if (empty($result['isvalid'])) throw new \InvalidArgumentException('This address is not valid for this blockchain.');
        return is_string($result['address'] ?? null) && self::looksLikeAddress($result['address']) ? $result['address'] : $address;
    }

    /** Unsigned integer operations keep native values exact without extensions. */
    public static function add(string $a, string $b): string
    {
        if (!preg_match('/^\d{1,80}$/D', $a) || !preg_match('/^\d{1,80}$/D', $b)) throw new \InvalidArgumentException('Invalid integer amount');
        $carry = 0; $out = ''; $i = strlen($a) - 1; $j = strlen($b) - 1;
        while ($i >= 0 || $j >= 0 || $carry) {
            $n = ($i >= 0 ? (int) $a[$i--] : 0) + ($j >= 0 ? (int) $b[$j--] : 0) + $carry;
            $out = ($n % 10) . $out; $carry = intdiv($n, 10);
        }
        return ltrim($out, '0') ?: '0';
    }

    public static function subtract(string $a, string $b): string
    {
        $a = self::add($a, '0'); $b = self::add($b, '0');
        $negative = strlen($a) < strlen($b) || (strlen($a) === strlen($b) && strcmp($a, $b) < 0);
        if ($negative) [$a, $b] = [$b, $a];
        $b = str_pad($b, strlen($a), '0', STR_PAD_LEFT); $borrow = 0; $out = '';
        for ($i = strlen($a) - 1; $i >= 0; --$i) {
            $n = (int) $a[$i] - (int) $b[$i] - $borrow; $borrow = $n < 0 ? 1 : 0;
            $out = ($n < 0 ? $n + 10 : $n) . $out;
        }
        $out = ltrim($out, '0') ?: '0';
        return $negative && $out !== '0' ? '-' . $out : $out;
    }

    public static function displayAmount(?string $atomic, int $decimals): ?string
    {
        if ($atomic === null) return null;
        $negative = str_starts_with($atomic, '-');
        $number = self::units($negative ? substr($atomic, 1) : $atomic, $decimals);
        return $number === null ? null : (($negative && $number !== '0' ? '-' : '') . $number);
    }

    private function output(array $output): ?array
    {
        $value = $output['value'] ?? null;
        // PHP's JSON float cannot retain every satoshi for very large values.
        // Keep these unknown rather than publishing an apparently exact total.
        if (is_float($value) && abs($value) > 10000000) return null;
        $value = is_float($value) ? sprintf('%.8F', $value) : (string) $value;
        if (!preg_match('/^(\d{1,30})(?:\.(\d{1,8}))?$/D', $value, $m)) return null;
        $script = $output['scriptPubKey'] ?? [];
        $addresses = isset($script['address']) ? [$script['address']] : ($script['addresses'] ?? []);
        if (!is_array($addresses) || count($addresses) > 20) return null;
        $atomic = ltrim($m[1] . str_pad($m[2] ?? '', 8, '0'), '0') ?: '0';
        // A missing decoded destination or a shared bare multisig output is
        // not proof of zero received by an individual address.
        if ($atomic !== '0' && (count($addresses) > 1 || (!$addresses && ($script['type'] ?? '') !== 'nulldata'))) return null;
        return ['addresses' => array_values(array_filter($addresses, 'is_string')),
            'atomic' => $atomic];
    }

    private function blockActivity(int $height): array|false
    {
        $hash = $this->hashAt($height);
        if ($hash === false) return false;
        return $this->remember('address-block-v1:' . $hash, function () use ($hash, $height) {
            $verbosity = $this->family === 'utxo' ? $this->remember('address-verbose3', function () {
                $help = $this->node('help', 'getblock');
                return is_string($help) && str_contains($help, 'prevout') ? 3 : 2;
            }, 3600) : 2;
            $raw = $this->node('getblock', $hash, $verbosity);
            if (!is_array($raw) && $verbosity === 3) $raw = $this->node('getblock', $hash, 2);
            if (!is_array($raw) || strtolower((string) ($raw['hash'] ?? '')) !== strtolower($hash) || (int) ($raw['height'] ?? -1) !== $height) return false;
            $transactions = $this->family === 'evm' ? ($raw['transactions'] ?? []) : ($raw['tx'] ?? []);
            if (!is_array($transactions)) return false;
            $result = ['height' => $height, 'hash' => $hash, 'time' => (int) ($raw['time'] ?? 0), 'transactions' => [], 'complete' => count($transactions) <= 100];
            $resolved = 0; $outputs = 0; $inputs = 0;
            foreach (array_slice($transactions, 0, 100) as $tx) {
                if (is_object($tx)) $tx = (array) $tx;
                if (is_string($tx)) {
                    if (++$resolved > 5) { $result['complete'] = false; continue; }
                    $id = $tx; $tx = $this->node('getrawtransaction', $id, 1, $hash);
                    if (!is_array($tx)) $tx = $this->node('getrawtransaction', $id, 1);
                    if (!is_array($tx) || ($tx['txid'] ?? '') !== $id) { $result['complete'] = false; continue; }
                }
                $id = $tx['txid'] ?? $tx['hash'] ?? '';
                if (!is_string($id) || !self::validHash($id)) { $result['complete'] = false; continue; }
                if ($this->family === 'evm') {
                    $atomic = self::units($tx['value'] ?? '', 0);
                    if ($atomic === null) { $result['complete'] = false; continue; }
                    $result['transactions'][] = ['hash' => $id, 'from' => strtolower((string) ($tx['from'] ?? '')),
                        'to' => strtolower((string) ($tx['to'] ?? '')), 'atomic' => $atomic];
                    continue;
                }
                $normalized = ['hash' => $id, 'inputs' => [], 'outputs' => [],
                    'complete' => is_array($tx['vin'] ?? null) && is_array($tx['vout'] ?? null) && count($tx['vin']) <= 100,
                    'received_complete' => is_array($tx['vout'] ?? null) && count($tx['vout']) <= 100];
                if (!is_array($tx['vin'] ?? null) || !is_array($tx['vout'] ?? null)) { $result['complete'] = false; continue; }
                foreach (array_slice($tx['vout'] ?? [], 0, 100) as $index => $out) {
                    if (++$outputs > 1000) { $result['complete'] = false; $normalized['complete'] = false; $normalized['received_complete'] = false; break; }
                    $decoded = $this->output($out);
                    if ($decoded !== null) $normalized['outputs'][(int) ($out['n'] ?? $index)] = $decoded;
                    else { $normalized['complete'] = false; $normalized['received_complete'] = false; }
                }
                if (count($tx['vout'] ?? []) > 100) $normalized['complete'] = false;
                foreach (array_slice($tx['vin'] ?? [], 0, 100) as $in) {
                    if (++$inputs > 1000) { $result['complete'] = false; $normalized['complete'] = false; break; }
                    $normalized['inputs'][] = ['coinbase' => isset($in['coinbase']), 'txid' => $in['txid'] ?? '',
                        'vout' => (int) ($in['vout'] ?? -1), 'prevout' => isset($in['prevout']) && is_array($in['prevout']) ? $this->output($in['prevout']) : null];
                }
                $result['complete'] = $result['complete'] && $normalized['complete'];
                $result['transactions'][] = $normalized;
            }
            return $result;
        }, 120);
    }

    private function previousOutput(string $txid, int $index): ?array
    {
        if (!self::validHash($txid) || $index < 0) return null;
        $outputs = $this->remember('address-prevout:' . $txid, function () use ($txid) {
            $raw = $this->node('getrawtransaction', $txid, 1);
            if (!is_array($raw) || ($raw['txid'] ?? '') !== $txid) return false;
            $outputs = [];
            foreach (array_slice($raw['vout'] ?? [], 0, 100) as $n => $out) $outputs[(int) ($out['n'] ?? $n)] = $this->output($out);
            return $outputs;
        }, 120);
        return is_array($outputs) ? ($outputs[$index] ?? null) : null;
    }

    public function history(string $address, ?int $end = null): array
    {
        $this->deadline = microtime(true) + 4;
        $summary = $this->summary();
        $empty = ['address' => $address, 'rows' => [], 'received' => null, 'spent' => null, 'net' => null,
            'from' => null, 'to' => null, 'incoming_complete' => false, 'outgoing_complete' => false,
            'decimals' => $this->family === 'evm' ? 18 : 8, 'source' => 'recent blocks', 'state' => 'unavailable'];
        if (in_array($this->family, ['zano', 'cryptonote'], true)) return array_merge($empty, ['state' => 'confidential']);
        $address = $this->validate($address);
        if (!$summary['online']) return $empty;
        $end = min($summary['height'], max(0, $end ?? $summary['height']));
        return $this->remember('address-history-v1:' . hash('sha256', $address) . ':' . $end, function () use ($address, $end, $empty) {
            $blocks = []; $transactions = 0; $complete = true;
            for ($height = $end; $height >= max(0, $end - self::WINDOW + 1); --$height) {
                $block = $this->blockActivity($height);
                if ($block === false) { $complete = false; break; }
                $blocks[] = $block;
                $complete = $complete && $block['complete'];
                $transactions += count($block['transactions']);
                if ($transactions >= self::MAX_TRANSACTIONS) { $complete = false; break; }
            }
            if (!$blocks) return array_merge($empty, ['address' => $address]);
            $outpoints = [];
            if ($this->family === 'utxo') {
                foreach ($blocks as $block) foreach ($block['transactions'] as $tx) foreach ($tx['outputs'] as $n => $out) $outpoints[$tx['hash'] . ':' . $n] = $out;
            }
            $rows = []; $received = '0'; $spent = '0'; $outgoingComplete = $complete; $previousReads = 0;
            foreach ($blocks as $block) {
                foreach ($block['transactions'] as $tx) {
                    $credit = '0'; $debit = '0'; $known = $tx['complete'] ?? true; $creditKnown = $tx['received_complete'] ?? true; $status = 'In block';
                    if ($this->family === 'evm') {
                        if ($tx['from'] !== $address && $tx['to'] !== $address) continue;
                        $receipt = $this->remember('address-receipt:' . $tx['hash'], fn() => $this->node('eth_getTransactionReceipt', $tx['hash']), 15);
                        if (is_object($receipt)) $receipt = (array) $receipt;
                        $validReceipt = is_array($receipt) && strtolower((string) ($receipt['transactionHash'] ?? '')) === strtolower($tx['hash'])
                            && strtolower((string) ($receipt['blockHash'] ?? '')) === strtolower($block['hash']);
                        $success = $validReceipt ? self::quantity($receipt['status'] ?? null) : null;
                        $known = in_array($success, [0, 1], true);
                        $creditKnown = $known;
                        $status = $success === 0 ? 'Reverted' : ($success === 1 ? 'Included' : 'Execution unknown');
                        if ($success === 1) {
                            if ($tx['to'] === $address) $credit = $tx['atomic'];
                            if ($tx['from'] === $address) $debit = $tx['atomic'];
                        }
                        if (!$known) { $complete = false; $outgoingComplete = false; }
                    } else {
                        foreach ($tx['outputs'] as $out) if (in_array($address, $out['addresses'], true)) $credit = self::add($credit, $out['atomic']);
                        foreach ($tx['inputs'] as $in) {
                            if ($in['coinbase']) continue;
                            $prevout = $in['prevout'] ?? $outpoints[$in['txid'] . ':' . $in['vout']] ?? null;
                            if ($prevout === null && $previousReads++ < 8) $prevout = $this->previousOutput($in['txid'], $in['vout']);
                            if ($prevout === null) { $known = false; $outgoingComplete = false; continue; }
                            if (in_array($address, $prevout['addresses'], true)) $debit = self::add($debit, $prevout['atomic']);
                        }
                        if ($credit === '0' && $debit === '0') continue;
                    }
                    $received = self::add($received, $credit); $spent = self::add($spent, $debit);
                    $rows[] = ['hash' => $tx['hash'], 'blockhash' => $block['hash'], 'height' => $block['height'], 'time' => $block['time'],
                        'received' => $creditKnown ? $credit : null,
                        'spent' => $known ? $debit : null, 'net' => $known ? self::subtract($credit, $debit) : null, 'status' => $status];
                }
            }
            return array_merge($empty, ['address' => $address, 'state' => 'ready', 'rows' => $rows,
                'received' => $complete ? $received : null, 'spent' => $outgoingComplete ? $spent : null,
                'net' => $complete && $outgoingComplete ? self::subtract($received, $spent) : null,
                'from' => $blocks[count($blocks) - 1]['height'], 'to' => $blocks[0]['height'],
                'incoming_complete' => $complete, 'outgoing_complete' => $outgoingComplete]);
        }, 15);
    }
}
