<?php
namespace app\services;

use Yii;
use yii\db\Connection;
use app\components\rpc\BscBatchPayoutRpc;
use app\components\rpc\CentralKeystoreSigner;
use app\components\rpc\BscTransactionBroadcaster;

/** Opt-in batch rail. The existing single-recipient RPC and settlement stay separate. */
class CentralBatchPayoutService
{
    private Connection $db;
    private BscBatchPayoutRpc $rpc;
    private CentralKeystoreSigner $signer;
    private BscTransactionBroadcaster $broadcaster;
    private CentralPayoutService $single;

    public function __construct(?Connection $db=null, ?BscBatchPayoutRpc $rpc=null,
        ?CentralKeystoreSigner $signer=null, ?BscTransactionBroadcaster $broadcaster=null)
    {
        $this->db=$db??Yii::$app->db;
        $this->rpc=$rpc??new BscBatchPayoutRpc(defined('YIIMP_CENTRAL_WALLET_RPC_URL')?YIIMP_CENTRAL_WALLET_RPC_URL:BscBatchPayoutRpc::DEFAULT_RPC);
        $this->signer=$signer??new CentralKeystoreSigner();
        $this->broadcaster=$broadcaster??new BscTransactionBroadcaster();
        $this->single=new CentralPayoutService($this->db,$this->rpc,$this->signer,$this->broadcaster);
    }

    public function installed(): bool
    {
        return $this->db->schema->getTableSchema('central_wallet_payout_items')!==null;
    }

    public function isBatch(int $id): bool
    {
        return $id>0 && $this->installed() && $this->db->createCommand('SELECT payout_kind FROM central_wallet_payouts WHERE id=:id',[':id'=>$id])->queryScalar()==='batch';
    }

    private function requireTables(): void
    {
        $tables=$this->db->createCommand("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('accounts','payouts','central_wallet_payouts','central_wallet_payout_items','central_wallet_account_reservations')")->queryColumn();
        if (count($tables)!==5 || count(array_filter($tables,static fn($e)=>strtoupper($e)==='INNODB'))!==5) throw new \RuntimeException('Install the transactional batch payout migration first');
    }

    private function sender(): string
    {
        $ready=$this->single->readiness();
        if ($ready['error']) throw new \RuntimeException($ready['error']);
        return $ready['sender'];
    }

    private function account(int $id, bool $lock=false): array
    {
        $a=$this->db->createCommand("SELECT A.*,C.symbol,CAST(TRUNCATE(A.balance,8) AS CHAR) AS payable
            FROM accounts A JOIN coins C ON C.id=A.coinid WHERE A.id=:id".($lock?' FOR UPDATE':''),[':id'=>$id])->queryOne();
        if (!$a || $a['symbol']!=='USDT' || $a['is_locked'] || !preg_match('/^0x[0-9a-f]{40}$/iD',$a['username']) ||
            !preg_match('/^\d+(?:\.\d+)?$/D',$a['payable']??'') || bccomp($a['payable'],'0',8)<=0) throw new \RuntimeException('A selected account is not eligible for a USDT payout');
        return $a;
    }

    private function intent(int $id, bool $lock=false): array
    {
        $row=$this->db->createCommand("SELECT * FROM central_wallet_payouts WHERE id=:id AND payout_kind='batch'".($lock?' FOR UPDATE':''),[':id'=>$id])->queryOne();
        if (!$row) throw new \RuntimeException('Batch payout was not found');
        return $row;
    }

    public function items(int $id): array
    {
        return $this->db->createCommand('SELECT account_id,coin_id,recipient,amount,amount_atoms,payout_id
            FROM central_wallet_payout_items WHERE intent_id=:id ORDER BY account_id',[':id'=>$id])->queryAll();
    }

    private function checkedItems(array $row): array
    {
        $items=BscBatchPayoutRpc::items($this->items((int)$row['id'])); $total='0.00000000';
        foreach ($items as $item) {
            if ($item['coin_id']!==(int)$row['coin_id']) throw new \RuntimeException('Batch coin changed');
            $total=bcadd($total,$item['amount'],8);
        }
        if (BscBatchPayoutRpc::manifest($items)!==$row['manifest_sha256'] || bccomp($total,$row['amount'],8)!==0 ||
            BscBatchPayoutRpc::atoms($total)!==$row['amount_atoms']) throw new \RuntimeException('The reserved batch manifest changed');
        return $items;
    }

    private function update(int $id,array $values): void
    {
        $values['updated_at']=time(); $this->db->createCommand()->update('central_wallet_payouts',$values,['id'=>$id])->execute();
    }

    private function release(int $id): void
    {
        $this->db->createCommand()->delete('central_wallet_account_reservations',['intent_id'=>$id])->execute();
    }

    public function details(int $id): array
    {
        $row=$this->intent($id);
        $public=array_intersect_key($row,array_flip(['id','account_id','coin_id','sender','recipient','amount','status','tx_hash','nonce',
            'confirmations','error_message','signing_mode','origin','active_sender','created_at','estimated_fee_bnb',
            'payout_kind','manifest_sha256','batch_reference','batch_code_sha256']));
        $public['items']=$this->items($id); $public['recipient_count']=count($public['items']);
        return $public;
    }

    public function enrichOverview(array $overview): array
    {
        if (!$this->installed()) return $overview;
        foreach ($overview['intents'] as &$row) if ($this->isBatch((int)$row['id'])) $row=$this->details((int)$row['id']);
        return $overview;
    }

    public function setup(?string $contract=null): array
    {
        if (!$this->installed()) return ['ready'=>false,'error'=>'Install the batch payout migration first'];
        $sender=$this->sender();
        $contract=trim($contract??(string)$this->db->createCommand('SELECT batch_contract FROM central_wallet_automation WHERE id=1')->queryScalar());
        if ($contract==='') return ['ready'=>false,'error'=>'Deploy and configure the pool batch contract first','contract'=>null];
        return ['ready'=>true,'error'=>null]+$this->rpc->inspectContract($sender,$contract);
    }

    public function configure(bool $enabled,int $size,string $contract,int $revision,bool $confirmed,?int $actor): array
    {
        if (!$this->installed()) throw new \RuntimeException('Install the batch migration first');
        $contract=strtolower(trim($contract));
        if ($size<2||$size>50||($enabled&&(!$confirmed||$contract===''))) throw new \InvalidArgumentException('Choose 2 to 50 recipients and explicitly confirm batch configuration');
        if ($contract!=='') $this->setup($contract);
        $tx=$this->db->beginTransaction();
        try {
            $row=$this->db->createCommand('SELECT revision FROM central_wallet_automation WHERE id=1 FOR UPDATE')->queryOne();
            if (!$row||(int)$row['revision']!==$revision) throw new \RuntimeException('Settings changed; refresh before saving');
            $this->db->createCommand()->update('central_wallet_automation', ['batch_enabled'=>$enabled?1:0,'batch_size'=>$size,
                'batch_contract'=>$contract===''?null:$contract,'revision'=>$revision+1,'updated_by'=>$actor,'updated_at'=>time()],['id'=>1])->execute();
            $tx->commit();
        } catch (\Throwable $e) {$tx->rollBack();throw $e;}
        return ['enabled'=>$enabled,'size'=>$size,'contract'=>$contract];
    }

    public function prepare(array $accountIds, string $origin='manual'): array
    {
        if (!in_array($origin,['manual','automatic'],true)) throw new \InvalidArgumentException('Invalid payout origin');
        foreach ($accountIds as $id) if (!is_int($id)&&!(is_string($id)&&ctype_digit($id))) throw new \InvalidArgumentException('Invalid payout account ID');
        $ids=array_map('intval',$accountIds);sort($ids,SORT_NUMERIC);
        if (count($ids)<2 || count($ids)>50 || count(array_unique($ids))!==count($ids) || min($ids)<=0) throw new \InvalidArgumentException('Choose 2 to 50 distinct payout accounts');
        $this->requireTables();$sender=$this->sender();$signer=$this->signer->status();
        if ($signer['mode']==='keystore' && !$signer['ready']) throw new \RuntimeException($signer['error']);
        $contract=strtolower((string)$this->db->createCommand('SELECT batch_contract FROM central_wallet_automation WHERE id=1')->queryScalar());
        if ($contract==='') throw new \RuntimeException('Configure the verified pool batch contract first');
        $items=[];foreach ($ids as $id) {$a=$this->account($id);$items[]=['account_id'=>$id,'coin_id'=>(int)$a['coinid'],'recipient'=>$a['username'],'amount'=>$a['payable']];}
        $items=BscBatchPayoutRpc::items($items);$reference='0x'.bin2hex(random_bytes(32));
        $preview=$this->rpc->previewBatch($sender,$contract,$reference,$items);$tx=$this->db->beginTransaction();
        try {
            foreach ($items as $item) {
                $a=$this->account($item['account_id'],true);
                if ((int)$a['coinid']!==$item['coin_id'] || strtolower($a['username'])!==$item['recipient'] || bccomp($a['payable'],$item['amount'],8)<0) throw new \RuntimeException('A selected account changed; prepare again');
                if ($this->db->createCommand('SELECT id FROM central_wallet_payouts WHERE active_account_id=:id FOR UPDATE',[':id'=>$item['account_id']])->queryScalar()) throw new \RuntimeException('A selected account already has a single payout');
            }
            $current=$this->db->createCommand('SELECT batch_contract,batch_enabled FROM central_wallet_automation WHERE id=1 FOR UPDATE')->queryOne();
            if ($this->sender()!==$sender || strtolower((string)$current['batch_contract'])!==$contract || ($origin==='automatic'&&!$current['batch_enabled'])) throw new \RuntimeException('Wallet or batch policy changed');
            $this->db->createCommand()->insert('central_wallet_payouts',[
                'account_id'=>$items[0]['account_id'],'coin_id'=>$items[0]['coin_id'],'sender'=>$sender,'recipient'=>$contract,
                'amount'=>$preview['amount'],'amount_atoms'=>$preview['amount_atoms'],'nonce'=>$preview['nonce'],
                'transaction_json'=>json_encode($preview['transaction'],JSON_THROW_ON_ERROR),'estimated_fee_bnb'=>$preview['estimated_fee_bnb'],
                'signing_mode'=>$signer['mode'],'status'=>'prepared','origin'=>$origin,'payout_kind'=>'batch',
                'batch_reference'=>$reference,'manifest_sha256'=>BscBatchPayoutRpc::manifest($items),'batch_code_sha256'=>$preview['batch_code_sha256'],
                'active_sender'=>$sender,'active_account_id'=>null,'created_at'=>time(),'updated_at'=>time(),
            ])->execute();
            $id=(int)$this->db->getLastInsertID();
            foreach ($items as $item) {
                $this->db->createCommand()->insert('central_wallet_account_reservations',['account_id'=>$item['account_id'],'intent_id'=>$id])->execute();
                $this->db->createCommand()->insert('central_wallet_payout_items',['intent_id'=>$id]+$item)->execute();
            }
            $tx->commit();$result=$this->details($id);
            if ($signer['mode']==='browser') $result['transaction']=$preview['transaction'];
            return $result;
        } catch (\Throwable $e) {
            $tx->rollBack();if ($e instanceof \yii\db\IntegrityException) throw new \RuntimeException('The wallet or a selected account already has a payout reservation');throw $e;
        }
    }

    private function automaticAllowed(array $row,bool $lock=false): bool
    {
        $p=$this->db->createCommand('SELECT mode,batch_enabled,batch_size,batch_contract FROM central_wallet_automation WHERE id=1'.($lock?' FOR UPDATE':''))->queryOne();
        return $row['origin']==='automatic' && $p && $p['mode']==='automatic' && $p['batch_enabled'] &&
            strtolower((string)$p['batch_contract'])===$row['recipient'] && (int)$p['batch_size']>=count($this->items((int)$row['id']));
    }

    public function payAutomatically(int $id): array
    {
        $r=$this->intent($id);return $this->pay($id,$r['recipient'],$r['amount'],$r['manifest_sha256'],true);
    }

    public function pay(int $id,string $recipient,string $amount,string $digest,bool $automatic=false): array
    {
        $this->requireTables();$status=$this->signer->status();
        if ($status['mode']!=='keystore'||!$status['ready']) throw new \RuntimeException($status['error']??'Server signing is unavailable');
        $tx=$this->db->beginTransaction();
        try {
            $row=$this->intent($id,true);$items=$this->checkedItems($row);
            if ($row['signing_mode']!=='keystore'||strtolower(trim($recipient))!==$row['recipient']||$amount!==$row['amount']||$digest!==$row['manifest_sha256']) throw new \RuntimeException('Confirm the complete batch recipient list and total');
            if (in_array($row['status'],['submitted','confirmed'],true)) {$tx->commit();return $this->details($id);}
            if (!in_array($row['status'],['prepared','signed'],true)||$this->sender()!==$row['sender']||($automatic&&!$this->automaticAllowed($row))) throw new \RuntimeException('The batch is not ready for this signing operation');
            if ($row['status']==='prepared') {
                if ($row['tx_hash']||$row['raw_transaction']) throw new \RuntimeException('Existing signed data requires review');
                $accounts=[];
                foreach ($items as $item) {
                    $a=$this->account($item['account_id'],true);$accounts[$item['account_id']]=$a;
                    if ((int)$a['coinid']!==$item['coin_id']||strtolower($a['username'])!==$item['recipient']||bccomp($a['payable'],$item['amount'],8)<0) throw new \RuntimeException('A batch account changed or its balance decreased');
                }
                $fresh=$this->rpc->previewBatch($row['sender'],$row['recipient'],$row['batch_reference'],$items);
                if ($fresh['nonce']!==$row['nonce']||$fresh['batch_code_sha256']!==$row['batch_code_sha256']||bccomp($fresh['estimated_fee_bnb'],$row['estimated_fee_bnb'],18)>0) throw new \RuntimeException('Batch nonce, contract or network fee changed; review the unsigned entry');
                if ($automatic) {
                    if (!$this->automaticAllowed($row,true)) throw new \RuntimeException('Automatic batch sending is off');
                    foreach ($items as $item) {
                        $eligible=$this->db->createCommand("SELECT P.id FROM central_wallet_automation P JOIN coins C ON C.id=:coin
                            WHERE P.id=1 AND CAST(:amount AS DECIMAL(28,8))>=GREATEST(COALESCE(P.minimum_amount,:default),:personal,COALESCE(C.payout_min,0))
                            AND COALESCE((SELECT MAX(time) FROM payouts WHERE account_id=:account AND idcoin=:paidcoin AND completed=1),0)
                                <=UNIX_TIMESTAMP()-COALESCE(P.interval_seconds,:interval) FOR UPDATE",[
                            ':coin'=>$item['coin_id'],':amount'=>$item['amount'],':default'=>defined('YIIMP_PAYMENTS_MINI')?(string)YIIMP_PAYMENTS_MINI:'0.001',
                            ':personal'=>(string)($accounts[$item['account_id']]['payout_threshold']??'0'),':account'=>$item['account_id'],
                            ':paidcoin'=>$item['coin_id'],':interval'=>defined('YIIMP_PAYMENTS_FREQ')?YIIMP_PAYMENTS_FREQ:14400])->queryScalar();
                        if (!$eligible) throw new \RuntimeException('A batch amount no longer meets the automatic payout policy');
                    }
                }
                $signed=$this->signer->signBatch($row,$fresh['transaction'],$items);
                $this->update($id,['status'=>'signed','raw_transaction'=>$signed['raw_transaction'],'tx_hash'=>$signed['tx_hash'],
                    'transaction_json'=>json_encode($fresh['transaction'],JSON_THROW_ON_ERROR),'error_message'=>null]);
                $row=$this->intent($id);
            }
            $tx->commit();
        } catch (\Throwable $e) {$tx->rollBack();throw $e;}
        if ($automatic&&!$this->automaticAllowed($row)) {
            $this->update($id,['error_message'=>'Automatic batch sending was switched off. Saved transaction retained for review']);return $this->details($id);
        }
        try {
            $this->update($id,['broadcast_at'=>time()]);$this->broadcaster->sendBatch($row['raw_transaction'],$row['tx_hash']);
            $this->db->createCommand()->update('central_wallet_payouts',['status'=>'submitted','error_message'=>null,'updated_at'=>time()],['id'=>$id,'status'=>'signed'])->execute();
        } catch (\Throwable $e) {$this->update($id,['error_message'=>'Batch submission result unknown. Verify the saved hash; retries reuse the same signed transaction']);}
        return $this->details($id);
    }

    public function submit(int $id,string $hash): array
    {
        $hash=strtolower(trim($hash));if (!preg_match('/^0x[0-9a-f]{64}$/D',$hash)) throw new \InvalidArgumentException('Invalid BSC transaction hash');
        $tx=$this->db->beginTransaction();
        try {
            $r=$this->intent($id,true);
            if ($r['signing_mode']!=='browser'||!in_array($r['status'],['prepared','submitted','review','confirmed','failed'],true)||($r['tx_hash']!==null&&$r['tx_hash']!==$hash)) throw new \RuntimeException('This batch cannot accept the supplied transaction');
            if ($r['tx_hash']===null) $this->update($id,['tx_hash'=>$hash,'status'=>'submitted']);
            $tx->commit();
        } catch (\Throwable $e) {$tx->rollBack();throw $e;}
        return $this->reconcile($id);
    }

    public function reconcile(int $id): array
    {
        $this->requireTables();$r=$this->intent($id);
        if (in_array($r['status'],['confirmed','failed','cancelled'],true)||!$r['tx_hash']) return $this->details($id);
        $items=$this->checkedItems($r);$verified=$this->rpc->verifyBatch($r,$items,12);$tx=$this->db->beginTransaction();
        try {
            $r=$this->intent($id,true);
            if (in_array($r['status'],['confirmed','failed','cancelled'],true)) {$tx->commit();return $this->details($id);}
            $items=$this->checkedItems($r);$values=['confirmations'=>$verified['confirmations'],'error_message'=>$verified['error']??null];
            if ($verified['state']==='confirmed') {
                $valid=true;
                foreach ($items as $item) {
                    $a=$this->db->createCommand('SELECT *,CAST(balance AS DECIMAL(36,18)) AS balance_decimal FROM accounts WHERE id=:id FOR UPDATE',[':id'=>$item['account_id']])->queryOne();
                    if (!$a||(int)$a['coinid']!==$item['coin_id']||strtolower($a['username'])!==$item['recipient']||bccomp((string)$a['balance_decimal'],$item['amount'],18)<0) $valid=false;
                }
                if (!$valid) {
                    $values['status']='review';
                    $values['error_message']='Batch confirmed, but one or more ledger accounts changed. No batch balances were deducted';
                }
                else {
                    foreach ($items as $item) {
                        $this->db->createCommand()->insert('payouts',['account_id'=>$item['account_id'],'idcoin'=>$item['coin_id'],'time'=>time(),
                            'amount'=>$item['amount'],'fee'=>'0','tx'=>$r['tx_hash'],'memoid'=>'bsc-batch','completed'=>1])->execute();
                        $payoutId=(int)$this->db->getLastInsertID();
                        if ($this->db->createCommand('UPDATE accounts SET balance=balance-:amount WHERE id=:id AND balance>=:minimum',[
                            ':amount'=>$item['amount'],':id'=>$item['account_id'],':minimum'=>$item['amount']])->execute()!==1) throw new \RuntimeException('Batch ledger update failed; all deductions rolled back');
                        $this->db->createCommand()->update('central_wallet_payout_items',['payout_id'=>$payoutId],['intent_id'=>$id,'account_id'=>$item['account_id']])->execute();
                    }
                    $values+=['status'=>'confirmed','block_height'=>$verified['block'],'fee_bnb'=>$verified['fee_bnb'],'active_sender'=>null,'active_account_id'=>null];
                    $this->release($id);
                }
            } elseif ($verified['state']==='failed') {
                $values+=['status'=>'failed','active_sender'=>null,'active_account_id'=>null];$this->release($id);
            } else $values['status']=$verified['state']==='review'?'review':($r['status']==='signed'?'signed':'submitted');
            $this->update($id,$values);$tx->commit();
        } catch (\Throwable $e) {$tx->rollBack();throw $e;}
        return $this->details($id);
    }

    public function cancel(int $id,bool $neverSent): array
    {
        if (!$neverSent) throw new \RuntimeException('Confirm that this batch was never signed or sent');
        $tx=$this->db->beginTransaction();
        try {
            $r=$this->intent($id,true);
            if ($r['status']!=='prepared'||$r['tx_hash']||$r['raw_transaction']||!$this->rpc->nonceUnused($r['sender'],$r['nonce'])) throw new \RuntimeException('Only a verified unsigned, unsent batch can be cancelled');
            $this->update($id,['status'=>'cancelled','active_sender'=>null,'active_account_id'=>null]);$this->release($id);$tx->commit();
        } catch (\Throwable $e) {$tx->rollBack();throw $e;}
        return $this->details($id);
    }
}
