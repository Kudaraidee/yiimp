<?php
namespace app\components\rpc;

/** Builds unsigned requests and verifies receipts. Signing stays in the user's wallet. */
class BscPayoutRpc extends BscWalletReader
{
    private const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public static function quantity(string $decimal): string
    {
        if (!preg_match('/^\d{1,78}$/D', $decimal)) throw new \InvalidArgumentException('Invalid integer amount');
        $hex = '';
        do {
            $hex = dechex((int) bcmod($decimal, '16')) . $hex;
            $decimal = bcdiv($decimal, '16', 0);
        } while (bccomp($decimal, '0', 0) > 0);
        if (strlen($hex) > 64) throw new \InvalidArgumentException('Amount exceeds uint256');
        return '0x' . $hex;
    }

    public static function atoms(string $amount): string
    {
        if (!preg_match('/^\d{1,20}(?:\.\d{1,8})?$/D', $amount) || bccomp($amount, '0', 8) <= 0) {
            throw new \InvalidArgumentException('Invalid USDT payout amount');
        }
        return bcmul($amount, '1000000000000000000', 0);
    }

    public static function transferData(string $recipient, string $atoms): string
    {
        if (!preg_match('/^0x[0-9a-f]{40}$/iD', $recipient)) throw new \InvalidArgumentException('Invalid recipient');
        return '0xa9059cbb' . str_pad(strtolower(substr($recipient, 2)), 64, '0', STR_PAD_LEFT)
            . str_pad(substr(self::quantity($atoms), 2), 64, '0', STR_PAD_LEFT);
    }

    public function preview(string $sender, string $recipient, string $amount): array
    {
        if (strtolower($sender) === strtolower($recipient)) throw new \RuntimeException('The recipient must differ from the central wallet');
        $snapshot = $this->snapshot($sender);
        $atoms = self::atoms($amount);
        if (bccomp($snapshot['usdt_balance'], $amount, 18) < 0) throw new \RuntimeException('Insufficient central USDT balance');
        $data = self::transferData($recipient, $atoms);
        [$nonce, $pendingNonce, $gasPrice, $gas] = $this->batch([
            ['eth_getTransactionCount', [$sender, 'latest']],
            ['eth_getTransactionCount', [$sender, 'pending']],
            ['eth_gasPrice', []],
            ['eth_estimateGas', [['from'=>$sender,'to'=>self::USDT_CONTRACT,'value'=>'0x0','data'=>$data]]],
        ]);
        if (self::units($nonce, 0) !== self::units($pendingNonce, 0)) throw new \RuntimeException('The central wallet has another pending transaction');
        $gasLimit = bcdiv(bcadd(bcmul(self::units($gas, 0), '125', 0), '99', 0), '100', 0);
        $price = self::units($gasPrice, 0);
        if (bccomp($price, '0', 0) <= 0 || bccomp($gasLimit, '0', 0) <= 0) throw new \RuntimeException('Invalid network gas estimate');
        $fee = bcdiv(bcmul($gasLimit, $price, 0), '1000000000000000000', 18);
        if (bccomp($snapshot['bnb_balance'], $fee, 18) < 0) throw new \RuntimeException('Insufficient BNB for network fees');
        return ['amount'=>$amount, 'amount_atoms'=>$atoms, 'nonce'=>self::units($nonce, 0),
            'estimated_fee_bnb'=>$fee, 'transaction'=>['from'=>$sender,'to'=>self::USDT_CONTRACT,
                'chainId'=>'0x38','value'=>'0x0','data'=>$data,'nonce'=>$nonce,
                'gas'=>self::quantity($gasLimit),'gasPrice'=>$gasPrice]];
    }

    public function nonceUnused(string $sender, string $nonce): bool
    {
        [$chain, $latest, $pending] = $this->batch([['eth_chainId', []],
            ['eth_getTransactionCount', [$sender,'latest']], ['eth_getTransactionCount', [$sender,'pending']]]);
        return self::units($chain, 0) === '56' && self::units($latest, 0) === $nonce && self::units($pending, 0) === $nonce;
    }

    public function verify(array $intent, int $required = 12): array
    {
        $hash = $intent['tx_hash'];
        [$chain, $tx, $receipt, $latest] = $this->batch([
            ['eth_chainId', []], ['eth_getTransactionByHash', [$hash]],
            ['eth_getTransactionReceipt', [$hash]], ['eth_blockNumber', []],
        ]);
        if (self::units($chain, 0) !== '56') throw new \RuntimeException('RPC chain is not BNB Smart Chain');
        $pending = ['state'=>'pending','confirmations'=>0];
        if ($tx === null) return $pending;
        if (!is_array($tx)) throw new \RuntimeException('Invalid transaction response');
        $expected = self::transferData($intent['recipient'], $intent['amount_atoms']);
        if (strtolower($tx['hash'] ?? '') !== strtolower($hash) ||
            strtolower($tx['from'] ?? '') !== strtolower($intent['sender']) ||
            strtolower($tx['to'] ?? '') !== self::USDT_CONTRACT ||
            strtolower($tx['input'] ?? '') !== $expected || self::units($tx['value'] ?? '', 0) !== '0' ||
            self::units($tx['nonce'] ?? '', 0) !== (string) $intent['nonce'] ||
            (isset($tx['chainId']) && self::units($tx['chainId'], 0) !== '56')) {
            return ['state'=>'review','confirmations'=>0,'error'=>'Transaction does not match the prepared payout'];
        }
        if ($receipt === null) return $pending;
        if (!is_array($receipt) || strtolower($receipt['transactionHash'] ?? '') !== strtolower($hash)) {
            throw new \RuntimeException('Invalid transaction receipt');
        }
        $block = $receipt['blockNumber'] ?? '';
        $height = self::units($block, 0);
        if (strlen($height) > 12) throw new \RuntimeException('Invalid receipt block');
        [$canonical] = $this->batch([['eth_getBlockByNumber', [$block, false]]]);
        if (!is_array($canonical) || strtolower($canonical['hash'] ?? '') !== strtolower($receipt['blockHash'] ?? '') ||
            empty($receipt['blockHash'])) return $pending;
        if (strtolower($tx['blockHash'] ?? '') !== strtolower($receipt['blockHash']) ||
            self::units($tx['blockNumber'] ?? '', 0) !== $height) return $pending;
        $confirmations = max(0, (int) self::units($latest, 0) - (int) $height + 1);
        if ($confirmations < $required) return ['state'=>'pending','confirmations'=>$confirmations];
        $status = self::units($receipt['status'] ?? '', 0);
        if ($status === '0') return ['state'=>'failed','confirmations'=>$confirmations,'error'=>'The transaction failed on chain'];
        if ($status !== '1') throw new \RuntimeException('Unknown receipt status');
        $fromTopic = '0x' . str_pad(strtolower(substr($intent['sender'], 2)), 64, '0', STR_PAD_LEFT);
        $toTopic = '0x' . str_pad(strtolower(substr($intent['recipient'], 2)), 64, '0', STR_PAD_LEFT);
        $matches = 0;
        foreach ($receipt['logs'] ?? [] as $log) {
            if (strtolower($log['address'] ?? '') === self::USDT_CONTRACT && empty($log['removed']) &&
                strtolower($log['topics'][0] ?? '') === self::TRANSFER_TOPIC &&
                strtolower($log['topics'][1] ?? '') === $fromTopic && strtolower($log['topics'][2] ?? '') === $toTopic &&
                self::units($log['data'] ?? '', 0) === (string) $intent['amount_atoms']) ++$matches;
        }
        if ($matches !== 1) return ['state'=>'review','confirmations'=>$confirmations,'error'=>'Expected USDT Transfer event was not found'];
        $fee = bcdiv(bcmul(self::units($receipt['gasUsed'] ?? '', 0),
            self::units($receipt['effectiveGasPrice'] ?? $tx['gasPrice'] ?? '', 0), 0), '1000000000000000000', 18);
        return ['state'=>'confirmed','confirmations'=>$confirmations,'block'=>(int) $height,'fee_bnb'=>$fee];
    }
}
