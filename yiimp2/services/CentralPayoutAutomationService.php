<?php
namespace app\services;

use Yii;
use yii\db\Connection;

/** Serial queue sharing the manual payout journal, nonce and receipt checks. */
class CentralPayoutAutomationService
{
    private Connection $db;
    private CentralPayoutService $payouts;
    private ?CentralBatchPayoutService $batchPayouts;

    public function __construct(?Connection $db = null, ?CentralPayoutService $payouts = null, ?CentralBatchPayoutService $batchPayouts = null)
    {
        $this->db = $db ?? Yii::$app->db;
        $this->payouts = $payouts ?? new CentralPayoutService($this->db);
        $this->batchPayouts = $batchPayouts;
    }

    private function batches(): CentralBatchPayoutService
    {
        return $this->batchPayouts ??= new CentralBatchPayoutService($this->db);
    }

    public function policy(): array
    {
        if ($this->db->schema->getTableSchema('central_wallet_automation') === null) {
            throw new \RuntimeException('Install the central-wallet automation migration first');
        }
        $row = $this->db->createCommand('SELECT * FROM central_wallet_automation WHERE id=1')->queryOne();
        $minimum = defined('YIIMP_PAYMENTS_MINI') ? (string) YIIMP_PAYMENTS_MINI : '0.001';
        return array_merge($row ?: [], [
            'mode'=>in_array($row['mode'] ?? '', ['off','prepare','automatic'], true) ? $row['mode'] : 'off',
            'minimum_amount'=>bcadd((string) ($row['minimum_amount'] ?? $minimum), '0', 8),
            'interval_seconds'=>(int) ($row['interval_seconds'] ?? (defined('YIIMP_PAYMENTS_FREQ') ? YIIMP_PAYMENTS_FREQ : 14400)),
            'revision'=>(int) ($row['revision'] ?? 0),
            'batch_enabled'=>(bool)($row['batch_enabled']??false),
            'batch_size'=>(int)($row['batch_size']??20),
            'batch_contract'=>$row['batch_contract']??null,
        ]);
    }

    public function save(string $mode, string $minimum, int $interval, int $revision, bool $confirmAutomatic, ?int $actor): array
    {
        if (!in_array($mode, ['off','prepare','automatic'], true) ||
            !preg_match('/^\d{1,16}(?:\.\d{1,8})?$/D', $minimum) || bccomp($minimum, '0', 8) <= 0 ||
            $interval < 60 || $interval > 604800) throw new \InvalidArgumentException('Use a positive USDT minimum and an interval from 1 minute to 7 days');
        $this->policy();
        if ($mode !== 'off') {
            $ready = $this->payouts->readiness();
            if ($ready['error']) throw new \RuntimeException($ready['error']);
            if ($mode === 'automatic' && (!$confirmAutomatic || $ready['signer']['mode'] !== 'keystore' || !$ready['signer']['ready'])) {
                throw new \RuntimeException('Automatic sending requires a ready server keystore and explicit confirmation');
            }
        }
        $tx = $this->db->beginTransaction();
        try {
            $row = $this->db->createCommand('SELECT revision FROM central_wallet_automation WHERE id=1 FOR UPDATE')->queryOne();
            if (!$row || (int) $row['revision'] !== $revision) throw new \RuntimeException('Settings changed in another session. Refresh before saving');
            $this->db->createCommand()->update('central_wallet_automation', [
                'mode'=>$mode,'minimum_amount'=>bcadd($minimum,'0',8),'interval_seconds'=>$interval,
                'revision'=>$revision+1,'updated_by'=>$actor,'updated_at'=>time(),
            ], ['id'=>1])->execute();
            $tx->commit();
        } catch (\Throwable $e) { $tx->rollBack(); throw $e; }
        return $this->policy();
    }

    private function candidates(array $policy, ?int $accountId = null): array
    {
        $ready = $this->payouts->readiness();
        if ($ready['error']) return [];
        $params = [':minimum'=>$policy['minimum_amount'], ':minimum_filter'=>$policy['minimum_amount'],
            ':cutoff'=>time()-$policy['interval_seconds'], ':sender'=>$ready['sender']];
        $extra = 'AND NOT EXISTS (SELECT 1 FROM central_wallet_payouts R WHERE R.active_account_id=A.id)';
        $failedAccount='F.account_id=A.id'; $newerAccount='N.account_id=A.id';
        if ($this->batches()->installed()) {
            $extra.=' AND NOT EXISTS (SELECT 1 FROM central_wallet_account_reservations R WHERE R.account_id=A.id)';
            $failedAccount='(F.account_id=A.id OR EXISTS (SELECT 1 FROM central_wallet_payout_items FI WHERE FI.intent_id=F.id AND FI.account_id=A.id))';
            $newerAccount='(N.account_id=A.id OR EXISTS (SELECT 1 FROM central_wallet_payout_items NI WHERE NI.intent_id=N.id AND NI.account_id=A.id))';
        }
        if ($accountId !== null) { $extra = 'AND A.id=:account'; $params[':account']=$accountId; }
        return $this->db->createCommand("SELECT A.id,A.username,CAST(TRUNCATE(A.balance,8) AS CHAR) AS amount,
            CAST(GREATEST(:minimum,COALESCE(A.payout_threshold,0),COALESCE(C.payout_min,0)) AS DECIMAL(28,8)) AS minimum,
            COALESCE(P.last_paid_at,0) AS last_paid_at
            FROM accounts A JOIN coins C ON C.id=A.coinid
            LEFT JOIN (SELECT account_id,idcoin,MAX(time) AS last_paid_at FROM payouts WHERE completed=1 GROUP BY account_id,idcoin) P
                ON P.account_id=A.id AND P.idcoin=A.coinid
            WHERE C.symbol='USDT' AND A.is_locked=0 AND A.username REGEXP '^0x[0-9a-fA-F]{40}$'
            AND LOWER(A.username)<>:sender AND COALESCE(P.last_paid_at,0)<=:cutoff
            AND CAST(TRUNCATE(A.balance,8) AS DECIMAL(28,8))>=GREATEST(:minimum_filter,COALESCE(A.payout_threshold,0),COALESCE(C.payout_min,0))
            AND NOT EXISTS (SELECT 1 FROM central_wallet_payouts F
                WHERE $failedAccount AND F.origin='automatic' AND F.status='failed'
                AND NOT EXISTS (SELECT 1 FROM central_wallet_payouts N WHERE $newerAccount AND N.id>F.id))
            $extra ORDER BY COALESCE(P.last_paid_at,0),A.id LIMIT 200", $params)->queryAll();
    }

    private function active(): ?array
    {
        $row=$this->db->createCommand('SELECT id,account_id,recipient,amount,status,origin,signing_mode,tx_hash,broadcast_at
            FROM central_wallet_payouts WHERE active_sender IS NOT NULL ORDER BY id LIMIT 1')->queryOne() ?: null;
        return $row&&$this->batches()->isBatch((int)$row['id'])?$this->batches()->details((int)$row['id']):$row;
    }

    /** Read-only plan: no reservation, signing, RPC broadcast or ledger changes. */
    public function plan(): array
    {
        $policy = $this->policy();
        $batch=['installed'=>$this->batches()->installed(),'ready'=>false,'error'=>'Batch contract is not configured'];
        if ($batch['installed']&&!empty($policy['batch_contract'])) {
            try {$batch=array_merge($batch,$this->batches()->setup());}
            catch (\Throwable $e) {$batch['error']=$e instanceof \RuntimeException?$e->getMessage():'Batch contract verification unavailable';}
        }
        return ['policy'=>$policy,'eligible'=>$this->candidates($policy),'active'=>$this->active(),'readiness'=>$this->payouts->readiness(),'batch'=>$batch];
    }

    private function record(string $state, string $message, ?array $intent = null): array
    {
        $this->db->createCommand()->update('central_wallet_automation', [
            'last_checked_at'=>time(),'last_state'=>$state,'last_message'=>$message,
        ], ['id'=>1])->execute();
        return ['state'=>$state,'message'=>$message,'intent'=>$intent];
    }

    public function run(): array
    {
        $lock = 'central-usdt-'.substr(hash('sha256', $this->db->dsn),0,40);
        if ((int) $this->db->createCommand('SELECT GET_LOCK(:lock,0)', [':lock'=>$lock])->queryScalar() !== 1) {
            return ['state'=>'busy','message'=>'Another automatic cycle is running','intent'=>null];
        }
        try {
            $policy = $this->policy();
            if ($policy['mode'] === 'off') return $this->record('disabled', 'Automatic payouts are off');
            $ready = $this->payouts->readiness();
            if ($ready['error']) return $this->record('blocked', $ready['error']);
            if ($policy['mode'] === 'automatic' && ($ready['signer']['mode'] !== 'keystore' || !$ready['signer']['ready'])) {
                return $this->record('blocked', 'Server keystore is unavailable; no payment was sent');
            }
            $row = $this->active();
            if ($row && $row['origin'] !== 'automatic') return $this->record('waiting_manual', 'A manual payout reserves the wallet');
            if ($row && $row['tx_hash']) {
                $verified = ($row['payout_kind']??'single')==='batch'
                    ?$this->batches()->reconcile((int)$row['id']):$this->payouts->reconcile((int)$row['id']);
                if ($verified['status'] === 'failed') return $this->record('review', 'On-chain transfer failed. Review this miner before another automatic attempt', $verified);
                if ($verified['status'] === 'confirmed') $row = null;
                elseif ($verified['status'] === 'review') return $this->record('review', 'The active payout needs administrator review', $verified);
                else $row = array_merge($row, $verified);
            }
            if ($row && $row['status'] === 'submitted') return $this->record('awaiting_confirmation', 'Waiting for on-chain confirmation', $row);
            if ($row && $row['status'] === 'review') return $this->record('review', 'The active payout needs administrator review', $row);
            if (!$row) {
                $candidates = $this->candidates($policy);
                if (!$candidates) return $this->record('idle', 'No balances meet the minimum and payment interval');
                $group=[];$addresses=[];
                if ($policy['batch_enabled']) foreach ($candidates as $candidate) {
                    $address=strtolower($candidate['username']);if (isset($addresses[$address])) continue;
                    $addresses[$address]=true;$group[]=(int)$candidate['id'];
                    if (count($group)>=min(50,max(2,$policy['batch_size']))) break;
                }
                $row=count($group)>=2?$this->batches()->prepare($group,'automatic')
                    :$this->payouts->prepare((int)$candidates[0]['id'], 'automatic') + ['account_id'=>$candidates[0]['id']];
            }
            // Re-read the mode so a changed policy cannot start another payment.
            $policy = $this->policy();
            if ($policy['mode'] === 'off') return $this->record('disabled', 'Automatic payouts are off; the prepared entry remains available for review', $row);
            if ($policy['mode'] !== 'automatic') return $this->record('waiting_approval', 'Prepared payout is waiting for administrator confirmation', $row);
            if ($row['signing_mode'] !== 'keystore') return $this->record('waiting_approval', 'This entry requires confirmation in the browser wallet', $row);
            if ($row['status'] === 'prepared') {
                $items=($row['payout_kind']??'single')==='batch'?$row['items']:[['account_id'=>$row['account_id'],'amount'=>$row['amount']]];
                foreach ($items as $item) {
                    $candidate=$this->candidates($policy,(int)$item['account_id']);
                    if (!$candidate||bccomp($item['amount'],$candidate[0]['minimum'],8)<0) return $this->record('review','A prepared amount no longer meets the current policy; review the unsigned entry',$row);
                }
            }
            // A retry reuses the durable signed bytes/hash; never create a second intent.
            $paid=($row['payout_kind']??'single')==='batch'?$this->batches()->payAutomatically((int)$row['id']):$this->payouts->payAutomatically((int)$row['id']);
            return $this->record($paid['status'], $paid['status'] === 'signed'
                ? 'Submission result unknown. The saved transaction is retained for verification or retry'
                : 'Waiting for verified on-chain confirmation', $paid);
        } catch (\Throwable $e) {
            Yii::warning($e->getMessage(), __METHOD__);
            return $this->record('blocked', 'Automatic payout paused. Review the active entry and server log before retrying');
        } finally {
            $this->db->createCommand('SELECT RELEASE_LOCK(:lock)', [':lock'=>$lock])->queryScalar();
        }
    }
}
