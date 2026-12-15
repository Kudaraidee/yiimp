<?php
namespace app\components\rpc;

/** Used only after an administrator confirms a reserved, durably signed transaction. */
class BscTransactionBroadcaster
{
    private string $url;
    private $transport;

    public function __construct(?string $url = null, ?callable $transport = null)
    {
        $this->url = $url ?? (defined('YIIMP_CENTRAL_WALLET_RPC_URL') ? YIIMP_CENTRAL_WALLET_RPC_URL : BscWalletReader::DEFAULT_RPC);
        if (parse_url($this->url, PHP_URL_SCHEME) !== 'https' || !parse_url($this->url, PHP_URL_HOST)) throw new \InvalidArgumentException('BSC RPC requires HTTPS');
        $this->transport = $transport;
    }

    private function request(string $method, array $params): array
    {
        $payload = ['jsonrpc'=>'2.0','id'=>1,'method'=>$method,'params'=>$params];
        if ($this->transport) $response = ($this->transport)($payload);
        else {
            $curl = curl_init($this->url);
            curl_setopt_array($curl, [CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,
                CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Content-Type: application/json'],
                CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>10]);
            $raw = curl_exec($curl); $http = curl_getinfo($curl,CURLINFO_HTTP_CODE); curl_close($curl);
            if ($raw === false || $http !== 200) throw new \RuntimeException('BSC submission is unavailable; the signed transaction and hash are saved');
            $response = json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        }
        if (!is_array($response) || ($response['id'] ?? null) !== 1) throw new \RuntimeException('Invalid BSC submission response; check the saved hash');
        return $response;
    }

    /** Explicit larger envelope for the bounded batch ABI; single sends keep their original limit. */
    public function sendBatch(string $raw, string $expectedHash): string
    {
        if (strlen($raw)<202 || strlen($raw)>8194 || strlen($raw)%2!==0 || !preg_match('/^0x[0-9a-f]+$/D',$raw) || !preg_match('/^0x[0-9a-f]{64}$/D',$expectedHash)) throw new \InvalidArgumentException('Invalid signed batch transaction');
        $chain=$this->request('eth_chainId',[]);
        if (!empty($chain['error']) || BscWalletReader::units($chain['result']??'',0)!=='56') throw new \RuntimeException('RPC chain is not BNB Smart Chain');
        $response=$this->request('eth_sendRawTransaction',[$raw]);
        if (!empty($response['error'])) {
            if (stripos((string)($response['error']['message']??''),'already known')!==false) return $expectedHash;
            throw new \RuntimeException('Batch submission result is unknown. Verify the saved hash before retrying');
        }
        if (strtolower($response['result']??'')!==$expectedHash) throw new \RuntimeException('BSC returned a different batch transaction hash');
        return $expectedHash;
    }

    public function send(string $raw, string $expectedHash): string
    {
        if (!preg_match('/^0x(?:[0-9a-f]{2}){100,1024}$/D',$raw) || !preg_match('/^0x[0-9a-f]{64}$/D',$expectedHash)) throw new \InvalidArgumentException('Invalid signed transaction');
        $chain = $this->request('eth_chainId',[]);
        if (!empty($chain['error']) || BscWalletReader::units($chain['result'] ?? '',0) !== '56') throw new \RuntimeException('RPC chain is not BNB Smart Chain');
        $response = $this->request('eth_sendRawTransaction',[$raw]);
        if (!empty($response['error'])) {
            if (stripos((string)($response['error']['message'] ?? ''),'already known') !== false) return $expectedHash;
            throw new \RuntimeException('BSC did not accept the submission. The signed transaction and hash remain saved; check confirmation before retrying.');
        }
        if (strtolower($response['result'] ?? '') !== $expectedHash) throw new \RuntimeException('BSC returned a different hash; review the saved transaction');
        return $expectedHash;
    }
}
