<?php
namespace app\services;

use Yii;
use yii\db\Connection;
use app\components\rpc\BscPayoutRpc;
use app\components\rpc\CentralKeystoreSigner;
use app\components\rpc\BscTransactionBroadcaster;

/** Reserves ledger amounts; only verified on-chain transfers become paid entries. */
class CentralPayoutService
{
    private Connection $db;
    private BscPayoutRpc $rpc;
    private CentralKeystoreSigner $signer;
    private BscTransactionBroadcaster $broadcaster;

    public function __construct(?Connection $db = null, ?BscPayoutRpc $rpc = null,
        ?CentralKeystoreSigner $signer = null, ?BscTransactionBroadcaster $broadcaster = null)
    {
        $this->db = $db ?? Yii::$app->db;
        $this->rpc = $rpc ?? new BscPayoutRpc(defined('YIIMP_CENTRAL_WALLET_RPC_URL')
            ? YIIMP_CENTRAL_WALLET_RPC_URL : BscPayoutRpc::DEFAULT_RPC);
        $this->signer = $signer ?? new CentralKeystoreSigner();
        $this->broadcaster = $broadcaster ?? new BscTransactionBroadcaster();
    }

    public function overview(): array
    {
        return ['accounts'=>$this->db->createCommand("SELECT a.id, a.username, CAST(TRUNCATE(a.balance,8) AS CHAR) AS amount,
            a.payout_threshold FROM accounts a JOIN coins c ON c.id=a.coinid
            WHERE c.symbol='USDT' AND a.is_locked=0 AND a.balance>=0.00000001 ORDER BY a.balance DESC LIMIT 200")->queryAll(),
            // Signed bytes remain server-side; only their hash is needed by the UI.
            'intents'=>$this->db->createCommand('SELECT id,account_id,sender,recipient,amount,nonce,estimated_fee_bnb,
                tx_hash,status,active_sender,confirmations,error_message,signing_mode,origin,created_at
                FROM central_wallet_payouts ORDER BY (active_sender IS NOT NULL) DESC,id DESC LIMIT 50')->queryAll(),
            'signer'=>$this->signer->status()];
    }

    /** Configuration/permission metadata only; never unlocks a wallet. */
    public function readiness(): array
    {
        $result = ['signer'=>$this->signer->status(), 'sender'=>null, 'error'=>null];
        try { $result['sender'] = $this->config(); }
        catch (\RuntimeException $e) { $result['error'] = $e->getMessage(); }
        return $result;
    }

    private function config(): string
    {
        // Read directly: a cached setting must not enable two payout rails together.
        $settings = $this->db->createCommand("SELECT param,value FROM settings WHERE param IN
            ('safetrade-withdraw_usdt_address','safetrade-withdraw_usdt_blockchain_key','safetrade-usdt_payout_enabled')")->queryAll();
        $values = array_column($settings, 'value', 'param');
        if (!empty($values['safetrade-usdt_payout_enabled'])) throw new \RuntimeException('Disable SafeTrade automatic USDT payouts before using the central wallet');
        $address = strtolower(trim($values['safetrade-withdraw_usdt_address'] ?? ''));
        if (!preg_match('/^0x[0-9a-f]{40}$/D', $address) ||
            ($values['safetrade-withdraw_usdt_blockchain_key'] ?? '') !== 'bsc-tokens') {
            throw new \RuntimeException('Configure the central wallet address and BEP-20 network first');
        }
        return $address;
    }

    private function requireTransactionalTables(): void
    {
        $engines = $this->db->createCommand("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('accounts','payouts','central_wallet_payouts')")->queryColumn();
        if (count($engines) !== 3 || count(array_filter($engines, static fn($engine)=>strtoupper($engine) === 'INNODB')) !== 3) {
            throw new \RuntimeException('The accounts, payouts and central wallet journal tables must all use InnoDB');
        }
    }

    private function account(int $id, bool $lock = false): array
    {
        $row = $this->db->createCommand("SELECT a.*, c.symbol, CAST(TRUNCATE(a.balance,8) AS CHAR) AS payable
            FROM accounts a JOIN coins c ON c.id=a.coinid WHERE a.id=:id" . ($lock ? ' FOR UPDATE' : ''), [':id'=>$id])->queryOne();
        if (!$row || $row['symbol'] !== 'USDT' || $row['is_locked'] ||
            !preg_match('/^0x[0-9a-f]{40}$/iD', $row['username']) ||
            !preg_match('/^\d+(?:\.\d+)?$/D', $row['payable'] ?? '') || bccomp($row['payable'], '0', 8) <= 0) {
            throw new \RuntimeException('The account is not eligible for a USDT payout');
        }
        return $row;
    }

    public function prepare(int $accountId, string $origin = 'manual'): array
    {
        if (!in_array($origin, ['manual','automatic'], true)) throw new \InvalidArgumentException('Invalid payout origin');
        $this->requireTransactionalTables();
        $signer = $this->signer->status();
        if ($signer['mode'] === 'keystore' && !$signer['ready']) throw new \RuntimeException($signer['error']);
        $sender = $this->config();
        $account = $this->account($accountId);
        $amount = bcadd($account['payable'], '0', 8);
        $preview = $this->rpc->preview($sender, $account['username'], $amount);
        $tx = $this->db->beginTransaction();
        try {
            $locked = $this->account($accountId, true);
            // Optional batch reservation guard. Older installations without the
            // batch table keep their existing single-payout workflow unchanged.
            if ($this->db->schema->getTableSchema('central_wallet_account_reservations') !== null &&
                $this->db->createCommand('SELECT intent_id FROM central_wallet_account_reservations WHERE account_id=:id FOR UPDATE',
                    [':id'=>$accountId])->queryScalar()) throw new \RuntimeException('This account is reserved by an unfinished batch payout');
            if ($sender !== $this->config() || strtolower($locked['username']) !== strtolower($account['username']) ||
                bccomp($locked['payable'], $amount, 8) < 0) throw new \RuntimeException('Account or wallet changed; prepare again');
            $this->db->createCommand()->insert('central_wallet_payouts', [
                'account_id'=>$accountId,'coin_id'=>$account['coinid'],'sender'=>$sender,
                'recipient'=>strtolower($account['username']),'amount'=>$amount,'amount_atoms'=>$preview['amount_atoms'],
                'nonce'=>$preview['nonce'],'transaction_json'=>json_encode($preview['transaction'], JSON_THROW_ON_ERROR),
                'estimated_fee_bnb'=>$preview['estimated_fee_bnb'],'signing_mode'=>$signer['mode'],'status'=>'prepared','active_sender'=>$sender,
                'active_account_id'=>$accountId,'origin'=>$origin,'created_at'=>time(),'updated_at'=>time(),
            ])->execute();
            $id = (int) $this->db->getLastInsertID();
            $tx->commit();
            if ($signer['mode'] === 'keystore') unset($preview['transaction']);
            return ['id'=>$id,'account_id'=>$accountId,'sender'=>$sender,'status'=>'prepared','origin'=>$origin,
                'recipient'=>strtolower($account['username']),'signing_mode'=>$signer['mode']] + $preview;
        } catch (\Throwable $e) {
            $tx->rollBack();
            if ($e instanceof \yii\db\IntegrityException) throw new \RuntimeException('An active payout already reserves this wallet or account');
            throw $e;
        }
    }

    private function intent(int $id, bool $lock = false): array
    {
        $row = $this->db->createCommand('SELECT * FROM central_wallet_payouts WHERE id=:id' . ($lock ? ' FOR UPDATE' : ''), [':id'=>$id])->queryOne();
        if (!$row) throw new \RuntimeException('Payout was not found');
        return $row;
    }

    private function update(int $id, array $values): void
    {
        $values['updated_at'] = time();
        $this->db->createCommand()->update('central_wallet_payouts', $values, ['id'=>$id])->execute();
    }

    public function submit(int $id, string $hash): array
    {
        $hash = strtolower(trim($hash));
        if (!preg_match('/^0x[0-9a-f]{64}$/D', $hash)) throw new \RuntimeException('Enter a valid BSC transaction hash');
        $tx = $this->db->beginTransaction();
        try {
            $row = $this->intent($id, true);
            if ($row['signing_mode'] !== 'browser') throw new \RuntimeException('Server keystore entries use their own saved transaction hash');
            if ($row['tx_hash'] !== null && $row['tx_hash'] !== $hash) throw new \RuntimeException('This payout already has a different transaction hash');
            if (!in_array($row['status'], ['prepared','submitted','review','confirmed','failed'], true)) throw new \RuntimeException('This payout cannot accept a transaction');
            if ($row['tx_hash'] === null) $this->update($id, ['tx_hash'=>$hash,'status'=>'submitted']);
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            if ($e instanceof \yii\db\IntegrityException) throw new \RuntimeException('This transaction belongs to another payout');
            throw $e;
        }
        return $this->reconcile($id);
    }

    /** Exact-intent confirmation; automation must additionally enforce its saved policy. */
    public function payWithKeystore(int $id, string $confirmedRecipient, string $confirmedAmount): array
    {
        return $this->payKeystore($id, $confirmedRecipient, $confirmedAmount, false);
    }

    public function payAutomatically(int $id): array
    {
        $row = $this->intent($id);
        if ($row['origin'] !== 'automatic') throw new \RuntimeException('Automatic sending cannot take over a manual payout');
        return $this->payKeystore($id, $row['recipient'], $row['amount'], true);
    }

    private function automaticMode(bool $lock = false): bool
    {
        return $this->db->createCommand('SELECT mode FROM central_wallet_automation WHERE id=1' . ($lock ? ' FOR UPDATE' : ''))->queryScalar() === 'automatic';
    }

    private function payKeystore(int $id, string $confirmedRecipient, string $confirmedAmount, bool $automatic): array
    {
        $this->requireTransactionalTables();
        $status = $this->signer->status();
        if ($status['mode'] !== 'keystore' || !$status['ready']) throw new \RuntimeException($status['error'] ?? 'Server keystore signing is disabled');
        $tx = $this->db->beginTransaction();
        try {
            // Keep the row locked through offline signing. A crash rolls back to prepared;
            // the signer has no network access and cannot have broadcast anything.
            $row = $this->intent($id, true);
            if ($row['signing_mode'] !== 'keystore' || strtolower(trim($confirmedRecipient)) !== $row['recipient'] ||
                $confirmedAmount !== $row['amount']) throw new \RuntimeException('Confirm the exact recipient and amount from the prepared payout');
            if (in_array($row['status'], ['submitted','confirmed'], true)) {
                $tx->commit(); return $this->publicRow($row);
            }
            if (!in_array($row['status'], ['prepared','signed'], true)) throw new \RuntimeException('This payout is not ready for server signing or submission');
            if ($automatic && (!$this->automaticMode() || $row['origin'] !== 'automatic')) throw new \RuntimeException('Automatic sending is off');
            if ($this->config() !== $row['sender']) throw new \RuntimeException('The configured central wallet changed');
            if ($row['status'] === 'prepared') {
                if ($row['tx_hash'] || $row['raw_transaction']) throw new \RuntimeException('This entry already has signed transaction data; review its status');
                $account = $this->account((int)$row['account_id'],true);
                if ((int)$account['coinid'] !== (int)$row['coin_id'] || strtolower($account['username']) !== $row['recipient'] ||
                    bccomp($account['payable'],$row['amount'],8) < 0) throw new \RuntimeException('The miner account changed or its available balance decreased');
                $fresh = $this->rpc->preview($row['sender'],$row['recipient'],$row['amount']);
                if ($fresh['nonce'] !== $row['nonce']) throw new \RuntimeException('Wallet nonce changed; cancel the unsigned entry and prepare again');
                if (bccomp($fresh['estimated_fee_bnb'],$row['estimated_fee_bnb'],18) > 0) throw new \RuntimeException('Network fee increased. Cancel the unsigned entry and prepare again to review the new fee');
                if ($automatic) {
                    // Locking reads see policy changes even when RPC preflight was slow.
                    if (!$this->automaticMode(true)) throw new \RuntimeException('Automatic sending is off');
                    $eligible = $this->db->createCommand('SELECT P.id FROM central_wallet_automation P JOIN coins C ON C.id=:coin
                        WHERE P.id=1 AND CAST(:amount AS DECIMAL(28,8))>=GREATEST(COALESCE(P.minimum_amount,:default),
                        :personal,COALESCE(C.payout_min,0)) FOR UPDATE', [':coin'=>$row['coin_id'],':amount'=>$row['amount'],
                        ':default'=>defined('YIIMP_PAYMENTS_MINI') ? (string)YIIMP_PAYMENTS_MINI : '0.001',
                        ':personal'=>(string)($account['payout_threshold'] ?? '0')])->queryScalar();
                    if (!$eligible) throw new \RuntimeException('The prepared payout no longer meets the current minimum');
                }
                $signed = $this->signer->sign($row,$fresh['transaction']);
                $this->update($id,['status'=>'signed','raw_transaction'=>$signed['raw_transaction'],'tx_hash'=>$signed['tx_hash'],
                    'transaction_json'=>json_encode($fresh['transaction'],JSON_THROW_ON_ERROR),'error_message'=>null]);
                $row = $this->intent($id);
            }
            $tx->commit(); // Both bytes and hash MUST be durable before the first RPC write.
        } catch (\Throwable $e) { $tx->rollBack(); throw $e; }

        if ($automatic && !$this->automaticMode()) {
            $this->update($id, ['error_message'=>'Automatic sending was switched off. Saved transaction retained for review; no new submission was started.']);
            return $this->publicRow($this->intent($id));
        }
        try {
            // Repeated confirmations can only resend these same signed bytes/hash.
            $this->db->createCommand()->update('central_wallet_payouts',['broadcast_at'=>time(),'updated_at'=>time()],['id'=>$id,'status'=>'signed'])->execute();
            $this->broadcaster->send($row['raw_transaction'],$row['tx_hash']);
            $this->db->createCommand()->update('central_wallet_payouts',['status'=>'submitted','error_message'=>null,'updated_at'=>time()],['id'=>$id,'status'=>'signed'])->execute();
        } catch (\Throwable $e) {
            // Do not expose RPC/process output, and do not release the reservation on an ambiguous send.
            $this->db->createCommand()->update('central_wallet_payouts',[
                'error_message'=>'Submission result unknown. Check the saved hash; retrying submission reuses the same transaction.',
                'updated_at'=>time()],['id'=>$id,'status'=>'signed'])->execute();
        }
        return $this->publicRow($this->intent($id));
    }

    public function reconcile(int $id): array
    {
        $this->requireTransactionalTables();
        $row = $this->intent($id);
        if (in_array($row['status'], ['confirmed','failed','cancelled'], true) || !$row['tx_hash']) return $this->publicRow($row);
        $verified = $this->rpc->verify($row, 12);
        $tx = $this->db->beginTransaction();
        try {
            $row = $this->intent($id, true);
            if (in_array($row['status'], ['confirmed','failed','cancelled'], true)) {
                $tx->commit(); return $this->publicRow($row);
            }
            $values = ['confirmations'=>$verified['confirmations'], 'error_message'=>$verified['error'] ?? null];
            if ($verified['state'] === 'confirmed') {
                $account = $this->db->createCommand('SELECT *, CAST(balance AS DECIMAL(36,18)) AS balance_decimal FROM accounts WHERE id=:id FOR UPDATE', [':id'=>$row['account_id']])->queryOne();
                $amount = $row['amount'];
                if (!$account || (int)$account['coinid'] !== (int)$row['coin_id'] ||
                    strtolower($account['username']) !== $row['recipient'] || bccomp((string)$account['balance_decimal'], $amount, 18) < 0) {
                    $values['status'] = 'review';
                    $values['error_message'] = 'Transfer confirmed, but the account changed or its balance is insufficient; contact the administrator';
                } else {
                    $this->db->createCommand()->insert('payouts', ['account_id'=>$row['account_id'],'idcoin'=>$row['coin_id'],
                        'time'=>time(),'amount'=>$amount,'fee'=>'0','tx'=>$row['tx_hash'],'memoid'=>'bsc-central','completed'=>1])->execute();
                    $payoutId = (int)$this->db->getLastInsertID();
                    $changed = $this->db->createCommand('UPDATE accounts SET balance=balance-:amount WHERE id=:id AND balance>=:minimum',
                        [':amount'=>$amount,':id'=>$row['account_id'],':minimum'=>$amount])->execute();
                    if ($changed !== 1) throw new \RuntimeException('Account balance changed; settlement was rolled back');
                    $values += ['status'=>'confirmed','payout_id'=>$payoutId,'block_height'=>$verified['block'],
                        'fee_bnb'=>$verified['fee_bnb'],'active_sender'=>null,'active_account_id'=>null];
                }
            } elseif ($verified['state'] === 'failed') {
                $values += ['status'=>'failed','active_sender'=>null,'active_account_id'=>null];
            } else {
                $values['status'] = $verified['state'] === 'review' ? 'review' : ($row['status'] === 'signed' ? 'signed' : 'submitted');
                if ($row['status'] === 'signed' && $verified['state'] === 'pending') $values['error_message'] = $row['error_message'];
            }
            $this->update($id, $values);
            $tx->commit();
        } catch (\Throwable $e) { $tx->rollBack(); throw $e; }
        return $this->publicRow($this->intent($id));
    }

    public function cancel(int $id, bool $neverSent): array
    {
        if (!$neverSent) throw new \RuntimeException('Confirm that this transaction was never signed or sent');
        $row = $this->intent($id);
        if ($row['status'] !== 'prepared' || $row['tx_hash'] || $row['raw_transaction']) throw new \RuntimeException('Only an unsigned prepared payout can be cancelled');
        if (!$this->rpc->nonceUnused($row['sender'], $row['nonce'])) throw new \RuntimeException('The wallet nonce is in use; submit the transaction hash instead');
        $this->db->createCommand()->update('central_wallet_payouts', ['status'=>'cancelled','active_sender'=>null,
            'active_account_id'=>null,'updated_at'=>time()], ['id'=>$id,'status'=>'prepared','tx_hash'=>null,'raw_transaction'=>null])->execute();
        return $this->publicRow($this->intent($id));
    }

    private function publicRow(array $row): array
    {
        return array_intersect_key($row, array_flip(['id','status','tx_hash','amount','sender','recipient','confirmations','error_message','payout_id','signing_mode','origin']));
    }
}
