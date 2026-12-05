<?php
namespace app\services;

use Yii;
use app\components\rpc\BscWalletReader;

/** Cached balance monitoring, separate from exchange withdrawals and payout ledgers. */
class CentralWalletService
{
    private ?BscWalletReader $reader;

    public function __construct(?BscWalletReader $reader = null) { $this->reader = $reader; }

    public function status(): array
    {
        $address = trim((string) Yii::$app->settings->exchangeGet('safetrade', 'withdraw_usdt_address', ''));
        $network = (string) Yii::$app->settings->exchangeGet('safetrade', 'withdraw_usdt_blockchain_key', 'bsc-tokens');
        $base = ['address'=>$address, 'chain_id'=>BscWalletReader::CHAIN_ID,
            'token_contract'=>BscWalletReader::USDT_CONTRACT, 'online'=>false, 'stale'=>false,
            'usdt_balance'=>null, 'bnb_balance'=>null, 'checked_at'=>null, 'block'=>null,
            'error'=>null];
        if (!preg_match('/^0x[0-9a-f]{40}$/iD', $address)) {
            return array_merge($base, ['error'=>'The central wallet address is not configured']);
        }
        if ($network !== 'bsc-tokens') {
            return array_merge($base, ['error'=>'The central wallet withdrawal network is not BEP-20']);
        }
        $url = defined('YIIMP_CENTRAL_WALLET_RPC_URL')
            ? (string) YIIMP_CENTRAL_WALLET_RPC_URL : BscWalletReader::DEFAULT_RPC;
        $key = 'centralBscWallet' . hash('sha256', strtolower($address) . '|' . $url);
        $cached = Yii::$app->cache->get($key);
        if (is_array($cached)) return $cached;
        $last = Yii::$app->cache->get($key . 'Last');
        try {
            $snapshot = ($this->reader ?? new BscWalletReader($url))->snapshot($address);
            $status = array_merge($base, $snapshot, ['online'=>true]);
            Yii::$app->cache->set($key . 'Last', $snapshot, 86400);
        } catch (\Throwable $e) {
            $status = array_merge($base, is_array($last) ? $last : [],
                ['online'=>false, 'stale'=>is_array($last), 'error'=>$e->getMessage()]);
        }
        Yii::$app->cache->set($key, $status, 60);
        return $status;
    }
}
