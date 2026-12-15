<?php
namespace app\components\rpc;

/** One atomic call to the bytecode-pinned, sender-restricted pool contract. */
class BscBatchPayoutRpc extends BscPayoutRpc
{
    public const MAX_RECIPIENTS = 50;
    private const TRANSFER_TOPIC = '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef';

    public static function artifact(): array
    {
        $base = dirname(__DIR__, 3).'/contracts/HashsmithUSDTBatch';
        $artifact = json_decode(file_get_contents($base.'.json'), true, 64, JSON_THROW_ON_ERROR);
        if (($artifact['source_sha256'] ?? '') !== hash_file('sha256', $base.'.sol')) throw new \RuntimeException('Rebuild the reviewed batch contract artifact');
        return $artifact;
    }

    public static function expectedCode(string $sender): string
    {
        self::address($sender);
        $artifact = self::artifact(); $code = $artifact['runtime'];
        $word = str_pad(substr(strtolower($sender), 2), 64, '0', STR_PAD_LEFT);
        foreach ($artifact['sender_references'] as $ref) {
            if ($ref['length'] !== 32 || $ref['start'] < 0 || ($ref['start']+32)*2 > strlen($code)) throw new \RuntimeException('Invalid batch artifact');
            $code = substr_replace($code, $word, $ref['start']*2, 64);
        }
        return '0x'.$code;
    }

    private static function address(string $address): void
    {
        if (!preg_match('/^0x[0-9a-f]{40}$/iD', $address) || strtolower($address) === '0x'.str_repeat('0',40)) throw new \InvalidArgumentException('Invalid payout address');
    }

    public static function items(array $items): array
    {
        if (count($items)<2 || count($items)>self::MAX_RECIPIENTS) throw new \InvalidArgumentException('Choose 2 to 50 payout accounts');
        $result=[]; $accounts=[]; $recipients=[];
        foreach ($items as $item) {
            $id=(int)($item['account_id'] ?? 0); $recipient=strtolower($item['recipient'] ?? '');
            self::address($recipient);
            if ($id<=0 || isset($accounts[$id]) || isset($recipients[$recipient])) throw new \InvalidArgumentException('Batch accounts and recipient addresses must be distinct');
            $accounts[$id]=true; $recipients[$recipient]=true;
            if ((int)($item['coin_id']??0)<=0) throw new \InvalidArgumentException('Invalid batch coin');
            $atoms=self::atoms((string)$item['amount']);$amount=bcadd((string)$item['amount'],'0',8);
            if (isset($item['amount_atoms'])&&(string)$item['amount_atoms']!==$atoms) throw new \InvalidArgumentException('Batch amount units changed');
            $result[]=['account_id'=>$id,'coin_id'=>(int)$item['coin_id'],'recipient'=>$recipient,'amount'=>$amount,'amount_atoms'=>$atoms];
        }
        usort($result, static fn($a,$b)=>$a['account_id']<=>$b['account_id']);
        return $result;
    }

    public static function manifest(array $items): string
    {
        return hash('sha256', json_encode(self::items($items), JSON_THROW_ON_ERROR));
    }

    public static function batchData(string $reference, array $items): string
    {
        if (!preg_match('/^0x[0-9a-f]{64}$/D',$reference) || $reference==='0x'.str_repeat('0',64)) throw new \InvalidArgumentException('Invalid batch reference');
        $items=self::items($items); $n=count($items);
        $word=static fn($number)=>str_pad(substr(self::quantity((string)$number),2),64,'0',STR_PAD_LEFT);
        $selector=self::artifact()['methods']['executeBatch(bytes32,address[],uint256[])'];
        $data='0x'.$selector.substr($reference,2).$word(96).$word(128+32*$n).$word($n);
        foreach ($items as $item) $data.=str_pad(substr($item['recipient'],2),64,'0',STR_PAD_LEFT);
        $data.=$word($n);
        foreach ($items as $item) $data.=$word($item['amount_atoms']);
        return $data;
    }

    public function inspectContract(string $sender, string $contract): array
    {
        self::address($sender); self::address($contract); $contract=strtolower($contract);
        if (in_array($contract,[strtolower($sender),self::USDT_CONTRACT],true)) throw new \InvalidArgumentException('Invalid batch contract address');
        $methods=self::artifact()['methods'];
        [$chain,$code,$token,$owner,$allowance]=$this->batch([
            ['eth_chainId',[]], ['eth_getCode',[$contract,'latest']],
            ['eth_call',[['to'=>$contract,'data'=>'0x'.$methods['TOKEN()']],'latest']],
            ['eth_call',[['to'=>$contract,'data'=>'0x'.$methods['sender()']],'latest']],
            ['eth_call',[['to'=>self::USDT_CONTRACT,'data'=>'0xdd62ed3e'.str_pad(substr(strtolower($sender),2),64,'0',STR_PAD_LEFT).str_pad(substr($contract,2),64,'0',STR_PAD_LEFT)],'latest']],
        ]);
        if (self::units($chain,0)!=='56' || strtolower((string)$code)!==self::expectedCode($sender) ||
            strtolower((string)$token)!=='0x'.str_pad(substr(self::USDT_CONTRACT,2),64,'0',STR_PAD_LEFT) ||
            strtolower((string)$owner)!=='0x'.str_pad(substr(strtolower($sender),2),64,'0',STR_PAD_LEFT)) {
            throw new \RuntimeException('The batch contract does not match the reviewed code, USDT token and central wallet');
        }
        return ['contract'=>$contract,'code_sha256'=>hash('sha256',hex2bin(substr($code,2))),'allowance_atoms'=>self::units($allowance,0)];
    }

    public function previewBatch(string $sender, string $contract, string $reference, array $items): array
    {
        $items=self::items($items); $total='0.00000000';
        foreach ($items as $item) {
            if (in_array($item['recipient'],[strtolower($sender),strtolower($contract)],true)) throw new \InvalidArgumentException('Batch recipients must differ from the sender and contract');
            $total=bcadd($total,$item['amount'],8);
        }
        $atoms=self::atoms($total); $verified=$this->inspectContract($sender,$contract);
        if (bccomp($verified['allowance_atoms'],$atoms,0)<0) throw new \RuntimeException('Batch USDT allowance is insufficient. Review and approve a bounded allowance before preparing payments');
        $snapshot=$this->snapshot($sender);
        if (bccomp($snapshot['usdt_balance'],$total,18)<0) throw new \RuntimeException('Insufficient central USDT balance for the complete batch');
        $data=self::batchData($reference,$items);
        [$nonce,$pending,$gasPrice,$gas]=$this->batch([
            ['eth_getTransactionCount',[$sender,'latest']],['eth_getTransactionCount',[$sender,'pending']],['eth_gasPrice',[]],
            ['eth_estimateGas',[['from'=>$sender,'to'=>strtolower($contract),'value'=>'0x0','data'=>$data]]],
        ]);
        if (self::units($nonce,0)!==self::units($pending,0)) throw new \RuntimeException('The central wallet has another pending transaction');
        $limit=bcdiv(bcadd(bcmul(self::units($gas,0),'125',0),'99',0),'100',0);
        if (bccomp($limit,'0',0)<=0 || bccomp(self::units($gasPrice,0),'0',0)<=0) throw new \RuntimeException('Invalid network fee estimate');
        $fee=bcdiv(bcmul($limit,self::units($gasPrice,0),0),'1000000000000000000',18);
        if (bccomp($snapshot['bnb_balance'],$fee,18)<0) throw new \RuntimeException('Insufficient BNB for batch network fees');
        return ['amount'=>$total,'amount_atoms'=>$atoms,'nonce'=>self::units($nonce,0),'estimated_fee_bnb'=>$fee,
            'batch_code_sha256'=>$verified['code_sha256'],'transaction'=>['from'=>$sender,'to'=>strtolower($contract),
            'chainId'=>'0x38','value'=>'0x0','data'=>$data,'nonce'=>$nonce,'gas'=>self::quantity($limit),'gasPrice'=>$gasPrice]];
    }

    public function verifyBatch(array $intent, array $items, int $required=12): array
    {
        $items=self::items($items); $hash=$intent['tx_hash'];
        [$chain,$tx,$receipt,$latest]=$this->batch([['eth_chainId',[]],['eth_getTransactionByHash',[$hash]],['eth_getTransactionReceipt',[$hash]],['eth_blockNumber',[]]]);
        if (self::units($chain,0)!=='56') throw new \RuntimeException('RPC chain is not BNB Smart Chain');
        $pending=['state'=>'pending','confirmations'=>0];
        if ($tx===null) return $pending;
        if (!is_array($tx)) throw new \RuntimeException('Invalid batch transaction response');
        if (strtolower($tx['hash']??'')!==strtolower($hash) || strtolower($tx['from']??'')!==strtolower($intent['sender']) ||
            strtolower($tx['to']??'')!==strtolower($intent['recipient']) || self::units($tx['value']??'',0)!=='0' ||
            self::units($tx['nonce']??'',0)!==(string)$intent['nonce'] || (isset($tx['chainId']) && self::units($tx['chainId'],0)!=='56') ||
            strtolower($tx['input']??'')!==self::batchData($intent['batch_reference'],$items) || self::manifest($items)!==$intent['manifest_sha256']) {
            return ['state'=>'review','confirmations'=>0,'error'=>'Transaction does not match every recipient in the prepared batch'];
        }
        if ($receipt===null) return $pending;
        if (!is_array($receipt) || strtolower($receipt['transactionHash']??'')!==strtolower($hash)) throw new \RuntimeException('Invalid batch receipt');
        $block=$receipt['blockNumber']??''; $height=self::units($block,0);
        if (strlen($height)>12) throw new \RuntimeException('Invalid receipt block');
        [$canonical,$code]=$this->batch([['eth_getBlockByNumber',[$block,false]],['eth_getCode',[$intent['recipient'],$block]]]);
        if (!is_array($canonical) || empty($receipt['blockHash']) || strtolower($canonical['hash']??'')!==strtolower($receipt['blockHash']) ||
            strtolower($tx['blockHash']??'')!==strtolower($receipt['blockHash']) || self::units($tx['blockNumber']??'',0)!==$height) return $pending;
        if (strtolower((string)$code)!==self::expectedCode($intent['sender']) ||
            hash('sha256',hex2bin(substr($code,2)))!==$intent['batch_code_sha256']) return ['state'=>'review','confirmations'=>0,'error'=>'Batch contract code did not match the reserved contract'];
        $confirmations=max(0,(int)self::units($latest,0)-(int)$height+1);
        if ($confirmations<$required) return ['state'=>'pending','confirmations'=>$confirmations];
        $status=self::units($receipt['status']??'',0);
        if ($status==='0') return ['state'=>'failed','confirmations'=>$confirmations,'error'=>'The entire batch reverted on chain'];
        if ($status!=='1') throw new \RuntimeException('Unknown batch receipt status');
        $expected=[]; foreach ($items as $item) $expected[$item['recipient']]=$item['amount_atoms'];
        $from='0x'.str_pad(substr(strtolower($intent['sender']),2),64,'0',STR_PAD_LEFT); $seen=[];
        foreach ($receipt['logs']??[] as $log) {
            if (strtolower($log['address']??'')!==self::USDT_CONTRACT || strtolower($log['topics'][0]??'')!==self::TRANSFER_TOPIC || strtolower($log['topics'][1]??'')!==$from) continue;
            $to=strtolower($log['topics'][2]??''); $recipient='0x'.substr($to,-40);
            if (($log['removed']??false) || count($log['topics']??[])!==3 || $to!=='0x'.str_pad(substr($recipient,2),64,'0',STR_PAD_LEFT) ||
                !isset($expected[$recipient]) || isset($seen[$recipient]) || self::units($log['data']??'',0)!==$expected[$recipient]) {
                return ['state'=>'review','confirmations'=>$confirmations,'error'=>'Unexpected, duplicate or incorrect USDT transfer in the batch'];
            }
            $seen[$recipient]=true;
        }
        if (count($seen)!==count($expected)) return ['state'=>'review','confirmations'=>$confirmations,'error'=>'One or more batch recipients have no matching USDT Transfer event'];
        $fee=bcdiv(bcmul(self::units($receipt['gasUsed']??'',0),self::units($receipt['effectiveGasPrice']??$tx['gasPrice']??'',0),0),'1000000000000000000',18);
        return ['state'=>'confirmed','confirmations'=>$confirmations,'block'=>(int)$height,'fee_bnb'=>$fee];
    }
}
