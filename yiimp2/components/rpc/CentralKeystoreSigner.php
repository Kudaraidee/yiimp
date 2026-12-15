<?php
namespace app\components\rpc;

/** Offline signing subprocess. Passwords and decrypted keys never enter PHP or HTTP responses. */
class CentralKeystoreSigner
{
    public function mode(): string
    {
        return defined('YIIMP_CENTRAL_PAYOUT_MODE') && YIIMP_CENTRAL_PAYOUT_MODE === 'keystore' ? 'keystore' : 'browser';
    }

    protected function paths(): array
    {
        return [defined('YIIMP_CENTRAL_KEYSTORE_FILE') ? YIIMP_CENTRAL_KEYSTORE_FILE : '',
            defined('YIIMP_CENTRAL_PASSWORD_FILE') ? YIIMP_CENTRAL_PASSWORD_FILE : '',
            defined('YIIMP_CENTRAL_SIGNER_BIN') ? YIIMP_CENTRAL_SIGNER_BIN : ''];
    }

    public function status(): array
    {
        if ($this->mode() !== 'keystore') return ['mode'=>'browser','ready'=>false,'error'=>null];
        [$store,$password,$binary] = $this->paths();
        $error = null;
        foreach ([$store,$password] as $file) {
            if (is_string($file) && $file !== '') { clearstatcache(true,$file); clearstatcache(true,dirname($file)); }
            if (!is_string($file) || !str_starts_with($file, '/') || !is_file($file) || is_link($file) || !is_readable($file)) {
                $error = 'The server keystore or password file is unavailable'; break;
            }
            if ((fileperms($file) & 0077) !== 0 || (fileperms(dirname($file)) & 0077) !== 0) {
                $error = 'Restrict keystore/password files to 0600 and their directory to 0700'; break;
            }
        }
        if (!is_string($binary) || !str_starts_with($binary, '/') || !is_executable($binary)) $error = 'The offline signing helper is unavailable';
        return ['mode'=>'keystore','ready'=>$error === null,'error'=>$error];
    }

    public function sign(array $intent, array $transaction): array
    {
        $status = $this->status();
        if ($status['mode'] !== 'keystore' || !$status['ready']) throw new \RuntimeException($status['error'] ?? 'Server keystore signing is disabled');
        if (strtolower($transaction['from'] ?? '') !== strtolower($intent['sender']) ||
            strtolower($transaction['to'] ?? '') !== BscPayoutRpc::USDT_CONTRACT ||
            BscPayoutRpc::units($transaction['chainId'] ?? '', 0) !== '56' ||
            BscPayoutRpc::units($transaction['value'] ?? '', 0) !== '0' ||
            BscPayoutRpc::units($transaction['nonce'] ?? '', 0) !== (string)$intent['nonce'] ||
            strtolower($transaction['data'] ?? '') !== BscPayoutRpc::transferData($intent['recipient'], $intent['amount_atoms'])) {
            throw new \RuntimeException('Unsigned transaction does not match the reserved USDT payout');
        }
        [$store,$password,$binary] = $this->paths();
        $command = [$binary,'--keystore',$store,'--password-file',$password,'--expected-address',$intent['sender'],
            '--to',BscPayoutRpc::USDT_CONTRACT,'--value-wei','0','--nonce',(string)$intent['nonce'],
            '--gas-price',BscPayoutRpc::units($transaction['gasPrice'],0),
            '--gas-limit',BscPayoutRpc::units($transaction['gas'],0),'--chain-id','56',
            '--data',$transaction['data'],'--json'];
        $output = $this->execute($command);
        try { $signed = json_decode($output, true, 16, JSON_THROW_ON_ERROR); }
        catch (\Throwable $e) { throw new \RuntimeException('The signing helper returned an invalid result'); }
        if (!is_array($signed) || strtolower($signed['address'] ?? '') !== strtolower($intent['sender']) ||
            !preg_match('/^0x(?:[0-9a-f]{2}){100,1024}$/D', $signed['raw_transaction'] ?? '') ||
            !preg_match('/^0x[0-9a-f]{64}$/D', $signed['tx_hash'] ?? '')) {
            throw new \RuntimeException('The signing helper returned an invalid transaction');
        }
        return ['raw_transaction'=>$signed['raw_transaction'],'tx_hash'=>$signed['tx_hash']];
    }

    /** Batch-only signing path; the existing single-transfer allowlist is unchanged. */
    public function signBatch(array $intent, array $transaction, array $items): array
    {
        $status=$this->status();
        if ($status['mode']!=='keystore' || !$status['ready']) throw new \RuntimeException($status['error'] ?? 'Server keystore signing is disabled');
        $items=BscBatchPayoutRpc::items($items);
        if (($intent['payout_kind']??'')!=='batch' || BscBatchPayoutRpc::manifest($items)!==$intent['manifest_sha256'] ||
            hash('sha256',hex2bin(substr(BscBatchPayoutRpc::expectedCode($intent['sender']),2)))!==$intent['batch_code_sha256'] ||
            strtolower($transaction['from']??'')!==strtolower($intent['sender']) ||
            strtolower($transaction['to']??'')!==strtolower($intent['recipient']) ||
            BscPayoutRpc::units($transaction['chainId']??'',0)!=='56' || BscPayoutRpc::units($transaction['value']??'',0)!=='0' ||
            BscPayoutRpc::units($transaction['nonce']??'',0)!==(string)$intent['nonce'] ||
            strtolower($transaction['data']??'')!==BscBatchPayoutRpc::batchData($intent['batch_reference'],$items)) {
            throw new \RuntimeException('Unsigned transaction does not match every reserved batch recipient');
        }
        [$store,$password,$binary]=$this->paths();
        $output=$this->execute([$binary,'--keystore',$store,'--password-file',$password,'--expected-address',$intent['sender'],
            '--to',$intent['recipient'],'--value-wei','0','--nonce',(string)$intent['nonce'],
            '--gas-price',BscPayoutRpc::units($transaction['gasPrice'],0),'--gas-limit',BscPayoutRpc::units($transaction['gas'],0),
            '--chain-id','56','--data',$transaction['data'],'--json']);
        try {$signed=json_decode($output,true,16,JSON_THROW_ON_ERROR);} catch (\Throwable $e) {throw new \RuntimeException('Invalid batch signing result');}
        $raw=is_array($signed)?($signed['raw_transaction']??''):'';
        if (!is_array($signed) || strtolower($signed['address']??'')!==strtolower($intent['sender']) ||
            !is_string($raw) || strlen($raw)<202 || strlen($raw)>8194 || strlen($raw)%2!==0 || !preg_match('/^0x[0-9a-f]+$/D',$raw) ||
            !preg_match('/^0x[0-9a-f]{64}$/D',$signed['tx_hash']??'')) throw new \RuntimeException('Invalid signed batch transaction');
        return ['raw_transaction'=>$signed['raw_transaction'],'tx_hash'=>$signed['tx_hash']];
    }

    protected function execute(array $command): string
    {
        $process = proc_open($command, [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']], $pipes, null, null, ['bypass_shell'=>true]);
        if (!is_resource($process)) throw new \RuntimeException('Could not start the offline signing helper');
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
        $output = ''; $started = microtime(true); $exit = -1;
        try {
            while (true) {
                $output .= stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]); // Never log subprocess output or password errors.
                $status = proc_get_status($process);
                if (!$status['running']) { $exit = $status['exitcode']; break; }
                if (microtime(true) - $started > 30 || strlen($output) > 8192) {
                    proc_terminate($process, 9);
                    throw new \RuntimeException('Offline signing timed out or returned excessive output');
                }
                usleep(10000);
            }
            $output .= stream_get_contents($pipes[1]);
        } finally {
            fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        }
        if ($exit !== 0 || strlen($output) > 8192) throw new \RuntimeException('Could not unlock or sign with the server keystore. Check its format, password and configured address.');
        return trim($output);
    }
}
