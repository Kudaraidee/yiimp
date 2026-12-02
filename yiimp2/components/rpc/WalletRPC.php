<?php
namespace app\components\rpc;

use Yii;
use app\components\rpc\cBitcoinRPC;
use app\components\rpc\EthereumRPC;
use app\components\rpc\MoneroRPC;
use app\components\rpc\iRPCConnector;

/**
 * Unified wallet RPC facade used by all pool backend logic.
 *
 * Wraps cBitcoinRPC, EthereumRPC, or MoneroRPC depending on the coin's
 * rpcencoding field, and exposes a Bitcoin-compatible API surface so that
 * callers do not need to know which underlying daemon they are talking to.
 *
 * Usage:
 *   $wallet = new WalletRPC($coinModel);
 *   $info   = $wallet->getinfo();
 */
class WalletRPC
{
    public string $type = 'Bitcoin';

    /** @var cBitcoinRPC|EthereumRPC|MoneroRPC */
    private mixed $rpc;

    /** Monero only: separate wallet-RPC daemon process */
    private ?MoneroRPC $rpcWallet = null;

    /** Bitcoin: whether the daemon supports getinfo directly */
    private bool $hasGetInfo = false;

    /** NEB nodes only implement their native getinfo/getpeerinfo RPCs. */
    private bool $isNebhash = false;

    /** NEB dev-fund lock: locktype 2 is a separate non-miner coinbase output. */
    private const NEB_DEV_LOCK = '270bbd6380c0c7022176e202083d5671ed6bb7bc0c27350bcbd134846ce87dd5';

    /**
     * NEB getblock returns raw hex unless verbose=true, and its verbose tx
     * entries are objects rather than txid strings. Cache them so the explorer
     * can still render transactions through getrawtransaction().
     * @var array<string,array{height:int,hash:string,time:int,tx:array}>
     */
    private array $nebTxCache = [];

    /** Ethereum: default account / master wallet address */
    private ?string $account = null;

    // Ethereum caches (reset on each getinfo call)
    private ?array  $accounts = null;
    private ?array  $info     = null;
    private mixed   $height   = 0;
    private mixed   $ethHead  = null;

    /**
     * Geth has no Bitcoin-style listtransactions RPC and native transfers do
     * not appear in eth_getLogs. Bound the block scan used to reconstruct the
     * admin wallet transaction list so the page stays responsive.
     */
    private const ETH_TX_MIN_SCAN_BLOCKS = 1000;
    private const ETH_TX_MAX_SCAN_BLOCKS = 5000;

    /** Monero: full coin model (needed for master_wallet in getblocktemplate) */
    private mixed $coin = null;

    public ?string $error = null;

    // -------------------------------------------------------------------------

    /**
     * @param object|string $userOrCoin  A Coins ActiveRecord, or a plain
     *                                   username string for backward-compat.
     */
    public function __construct(
        mixed   $userOrCoin,
        string  $pw   = '',
        string  $host = 'localhost',
        int     $port = 8332,
        ?string $url  = null
    ) {
        if (is_object($userOrCoin)) {
            $coin = $userOrCoin;
            if (($coin->algo ?? '') === 'progpowz' || strtoupper((string) ($coin->rpcencoding ?? '')) === 'ZANO') {
                $this->type = 'Zano';
                $this->coin = $coin;
                $this->rpc = new ZanoRPC($coin);
                return;
            }
            $this->isNebhash = ($coin->algo ?? '') === 'nebhash' || ($coin->symbol ?? '') === 'NEB';
            switch ($coin->rpcencoding) {
                case 'GETH':
                case 'NIRO':
                    $this->type    = 'Ethereum';
                    $this->coin    = $coin;
                    $this->account = empty($coin->account) ? $coin->master_wallet : $coin->account;
                    $this->rpc     = new EthereumRPC(
                        (string) ($coin->rpchost ?? 'localhost'),
                        (int)    ($coin->rpcport ?? 8545)
                    );
                    if (empty($coin->rpchost)) {
                        $this->error = 'RPC not configured';
                    }
                    break;

                case 'XMR':
                    $this->type      = 'CryptoNote';
                    $this->coin      = $coin;
                    $this->rpc       = new MoneroRPC(
                        (string) ($coin->rpchost   ?? 'localhost'),
                        (int)    ($coin->rpcport   ?? 18081),
                        (string) ($coin->rpcuser   ?? ''),
                        (string) ($coin->rpcpasswd ?? '')
                    );
                    $this->rpcWallet = new MoneroRPC(
                        '127.0.0.1',
                        (int)    ($coin->rpcport   ?? 18081),
                        (string) ($coin->rpcuser   ?? ''),
                        (string) ($coin->rpcpasswd ?? '')
                    );
                    if (empty($coin->rpchost)) {
                        $this->error = 'RPC not configured';
                    }
                    break;

                default:
                    $this->type       = 'Bitcoin';
                    $this->coin       = $coin;
                    $this->rpc        = new cBitcoinRPC(
                        (string) ($coin->rpcuser   ?? ''),
                        (string) ($coin->rpcpasswd ?? ''),
                        (string) ($coin->rpchost   ?? 'localhost'),
                        (int)    ($coin->rpcport   ?? 8332),
                        $url
                    );
                    // NEB implements native getinfo/getpeerinfo but no Bitcoin
                    // getmininginfo/getwalletinfo/getnetworkinfo calls. Keep the
                    // DB flag at 0 for stratum's NEB-specific template path.
                    $this->hasGetInfo = $this->isNebhash || (bool) ($coin->hasgetinfo ?? false);
                    if (empty($coin->rpcuser) && !$this->isNebhash) {
                        $this->error = 'RPC not configured';
                    }
                    break;
            }
        } else {
            // Backward-compat: direct user/password/host/port
            $this->rpc = new cBitcoinRPC($userOrCoin, $pw, $host, $port, $url);
        }
    }

    /**
     * GETH mining nodes expose no unlocked wallet account. Payouts are signed
     * locally from an Ethereum V3 keystore with gethethsig and broadcast via
     * eth_sendRawTransaction. A missing signer stops the payout before any
     * user balance is debited.
     */
    private function gethSignerConfig(): ?array
    {
        $bin = defined('YIIMP_GETH_SIGNER_BIN') ? (string) constant('YIIMP_GETH_SIGNER_BIN')
            : (realpath(dirname(__DIR__, 2) . '/bin/gethethsig') ?: dirname(__DIR__, 2) . '/bin/gethethsig');
        $password = defined('YIIMP_GETH_PASSWORD_FILE') ? (string) constant('YIIMP_GETH_PASSWORD_FILE')
            : '/home/codex/yiimp-runtime/config/larissa-wallet/password.txt';

        $keystores = [];
        if (defined('YIIMP_GETH_KEYSTORE_FILE')) {
            $keystores[] = (string) constant('YIIMP_GETH_KEYSTORE_FILE');
        } else {
            $dir = defined('YIIMP_GETH_KEYSTORE_DIR') ? (string) constant('YIIMP_GETH_KEYSTORE_DIR')
                : '/home/codex/yiimp-runtime/config/larissa-wallet/keystore';
            $found = glob(rtrim($dir, '/') . '/UTC*');
            if (is_array($found)) {
                $keystores = $found;
            }
        }

        if (!is_executable($bin)) {
            $this->error = "GETH signer is not executable: {$bin}";
            return null;
        }
        if (!is_readable($password)) {
            $this->error = "GETH keystore password is not readable: {$password}";
            return null;
        }

        $usable = [];
        foreach ($keystores as $file) {
            if (is_readable($file)) {
                $usable[] = $file;
            }
        }
        if (empty($usable)) {
            $this->error = 'No readable GETH keystore file';
            return null;
        }

        return ['bin' => $bin, 'password' => $password, 'keystores' => $usable];
    }

    /** Convert an 8-decimal coin balance to an exact wei decimal string. */
    private function gethAmountToWei(mixed $amount): string
    {
        $amount = (float) $amount;
        if ($amount <= 0) {
            return '0';
        }
        $string = sprintf('%.8f', $amount);
        $parts = explode('.', $string, 2);
        $fraction = isset($parts[1]) ? substr($parts[1], 0, 8) : '';
        $wei = ltrim($parts[0] . str_pad($fraction, 8, '0') . str_repeat('0', 10), '0');
        return $wei === '' ? '0' : $wei;
    }

    /** Sign one legacy EIP-155 transfer and broadcast it. */
    private function gethSendToAddress(mixed $address, mixed $amount): mixed
    {
        $this->error = null;
        $address = (string) $address;
        if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $address)) {
            $this->error = "invalid GETH address: {$address}";
            return false;
        }

        $from = (string) ($this->account ?? '');
        if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $from)) {
            $this->error = 'GETH master_wallet is not a valid address';
            return false;
        }

        $config = $this->gethSignerConfig();
        if ($config === null) {
            return false;
        }

        /** @var EthereumRPC $eth */
        $eth = $this->rpc;
        $chain = $eth->eth_chainId();
        if (!is_numeric($chain) || (int) $chain <= 0) {
            $this->error = $eth->getError() ?: 'eth_chainId failed';
            return false;
        }
        $gasPrice = $eth->eth_gasPrice();
        if (defined('YIIMP_GETH_GAS_PRICE')) {
            $gasPrice = (int) constant('YIIMP_GETH_GAS_PRICE');
        }
        if (!is_numeric($gasPrice) || (int) $gasPrice <= 0) {
            $this->error = $eth->getError() ?: 'eth_gasPrice failed';
            return false;
        }
        $gasLimit = defined('YIIMP_GETH_GAS_LIMIT') ? (int) constant('YIIMP_GETH_GAS_LIMIT') : 21000;
        if ($gasLimit < 21000) {
            $gasLimit = 21000;
        }

        $valueWei = $this->gethAmountToWei($amount);
        $gasWei = (float) $gasPrice * $gasLimit;
        if ($valueWei === '0' || (float) $valueWei <= $gasWei) {
            $this->error = 'GETH payout is below the estimated gas cost';
            return false;
        }

        $nonce = $eth->eth_getTransactionCount($from, 'latest');
        if (!is_numeric($nonce)) {
            $this->error = $eth->getError() ?: 'eth_getTransactionCount failed';
            return false;
        }

        $cmdBase = [
            $config['bin'],
            '--password-file', $config['password'],
            '--expected-address', $from,
            '--to', $address,
            '--value-wei', $valueWei,
            '--nonce', (string) (int) $nonce,
            '--gas-price', (string) (int) $gasPrice,
            '--gas-limit', (string) $gasLimit,
            '--chain-id', (string) (int) $chain,
        ];

        $signerError = 'gethethsig failed';
        foreach ($config['keystores'] as $keystore) {
            $cmd = $cmdBase;
            array_splice($cmd, 1, 0, ['--keystore', $keystore]);

            $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $process = proc_open($cmd, $descriptors, $pipes);
            if (!is_resource($process)) {
                $this->error = 'cannot start gethethsig';
                return false;
            }
            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $status = proc_close($process);

            $out = trim((string) $out);
            if ($status !== 0 || !preg_match('/^0x[0-9a-f]+$/i', $out)) {
                $signerError = trim((string) $err);
                if ($signerError === '') {
                    $signerError = 'gethethsig returned no raw transaction';
                }
                continue;
            }

            $tx = $eth->eth_sendRawTransaction($out);
            if (is_string($tx) && preg_match('/^0x[0-9a-f]{64}$/i', $tx)) {
                $this->error = null;
                return $tx;
            }
            $this->error = $eth->getError() ?: 'eth_sendRawTransaction failed';
            return false;
        }

        $this->error = $signerError;
        return false;
    }

    /**
     * Decode a NEB bech32m payout address into the 32-byte lock hex used by
     * the node's coinbase outputs, so only the pool's reward is credited.
     */
    private function nebAddressLock(mixed $address): ?string
    {
        $address = strtolower(trim((string) $address));
        if (strlen($address) !== 62 || strncmp($address, 'neb1', 4) !== 0) {
            return null;
        }

        $charset = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
        $values  = [];
        $length  = strlen($address) - 6; // drop the bech32m checksum
        for ($i = 4; $i < $length; $i++) {
            $pos = strpos($charset, $address[$i]);
            if ($pos === false) {
                return null;
            }
            $values[] = $pos;
        }

        $acc   = 0;
        $bits  = 0;
        $bytes = '';
        foreach ($values as $value) {
            $acc  = ($acc << 5) | $value;
            $bits += 5;
            while ($bits >= 8) {
                $bits -= 8;
                $bytes .= chr(($acc >> $bits) & 0xff);
                $acc &= (1 << $bits) - 1;
            }
        }
        return (strlen($bytes) === 32 && $bits === 4 && $acc === 0) ? bin2hex($bytes) : null;
    }

    /**
     * Split a NEB coinbase into its raw emission, dev-fund portion and the
     * output controlled by the pool wallet. `locktype 2` is the protocol-level
     * dev-fund flag; the known lock hex is kept as a fallback for older nodes.
     *
     * @return array{0:float,1:float,2:float,3:float} raw total, devfee,
     *               pool-controlled amount, effective miner amount (satoshis)
     */
    private function nebCoinbaseAmounts(array $outputs): array
    {
        $total    = 0.0;
        $devFee   = 0.0;
        $poolAmt  = 0.0;
        $poolLock = $this->coin ? $this->nebAddressLock($this->coin->master_wallet ?? '') : null;

        foreach ($outputs as $out) {
            $amount = (float) ($out['amount'] ?? 0);
            $lock   = strtolower((string) ($out['lock'] ?? ''));
            $type   = (int) ($out['locktype'] ?? -1);

            $total += $amount;
            if ($type === 2 || $lock === self::NEB_DEV_LOCK) {
                $devFee += $amount;
            }
            if ($poolLock !== null && $lock === $poolLock) {
                $poolAmt += $amount;
            }
        }

        return [$total, $devFee, $poolAmt, $total - $devFee];
    }

    /**
     * NEB nodes have no Bitcoin-style wallet RPC, so balances and payouts are
     * handled by the official `neb-wallet` CLI. Paths can be overridden with
     * YIIMP_* defines; defaults match the local node deployment.
     */
    private function nebWalletConfig(): array
    {
        return [
            'bin'      => defined('YIIMP_NEB_WALLET_BIN') ? (string) YIIMP_NEB_WALLET_BIN
                : '/home/codex/lrs-nodes/neb-node/bin/neb-wallet',
            'wallet'   => defined('YIIMP_NEB_WALLET_FILE') ? (string) YIIMP_NEB_WALLET_FILE
                : '/home/codex/lrs-nodes/neb-node/wallet/pool-wallet.txt',
            'password' => defined('YIIMP_NEB_WALLET_PASSWORD_FILE') ? (string) YIIMP_NEB_WALLET_PASSWORD_FILE
                : '/home/codex/lrs-nodes/neb-node/wallet/wallet-password.txt',
            'rpc'      => defined('YIIMP_NEB_RPC_URL') ? (string) YIIMP_NEB_RPC_URL : '',
        ];
    }

    /**
     * Run neb-wallet without a shell interpolation of user data. The password
     * is passed through the child environment, never on the command line.
     *
     * @return array{out:string,err:string}|false
     */
    private function nebWalletCli(array $args): array|false
    {
        $cfg = $this->nebWalletConfig();
        foreach (['bin', 'wallet', 'password'] as $key) {
            if ($cfg[$key] === '' || !is_readable($cfg[$key])) {
                $this->error = "NEB wallet {$key} is not readable: {$cfg[$key]}";
                return false;
            }
        }
        if (!is_executable($cfg['bin'])) {
            $this->error = "NEB wallet binary is not executable: {$cfg['bin']}";
            return false;
        }

        $password = trim((string) file_get_contents($cfg['password']));
        $cmd = escapeshellarg($cfg['bin']) . ' --wallet ' . escapeshellarg($cfg['wallet']);
        if ($cfg['rpc'] !== '') {
            $cmd .= ' --rpc ' . escapeshellarg($cfg['rpc']);
        }
        foreach ($args as $arg) {
            $cmd .= ' ' . escapeshellarg((string) $arg);
        }

        $env = [
            'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            'NEB_WALLET_PASSWORD' => $password,
        ];
        $pipes = [];
        $proc = @proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, $env);
        if (!is_resource($proc)) {
            $this->error = 'unable to start neb-wallet';
            return false;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline) {
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(20000);
        }
        $status = proc_get_status($proc);
        if (!empty($status['running'])) {
            proc_terminate($proc, 9);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        $err .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        if (!empty($status['running'])) {
            $this->error = 'neb-wallet timed out';
            return false;
        }
        if ($code !== 0) {
            $this->error = trim('neb-wallet: ' . $out . ' ' . $err);
            return false;
        }
        return ['out' => $out, 'err' => $err];
    }

    /** Return the spendable pool balance in NEB, or false on CLI failure. */
    private function nebWalletBalance(): float|false
    {
        $res = $this->nebWalletCli(['balance']);
        if ($res === false) {
            return false;
        }
        if (preg_match('/^total\s+([0-9]+(?:\.[0-9]+)?)\s+NEB\b/mi', $res['out'], $m)) {
            return (float) $m[1];
        }
        $this->error = 'unable to parse neb-wallet balance output';
        return false;
    }

    /** Send one multi-output NEB payment; return the broadcast txid. */
    private function nebWalletSend(array $addresses): string|false
    {
        if (empty($addresses)) {
            $this->error = 'NEB payment has no recipients';
            return false;
        }

        $args = ['send'];
        foreach ($addresses as $address => $amount) {
            $address = (string) $address;
            $value   = (float) $amount;
            if ($this->nebAddressLock($address) === null) {
                $this->error = "invalid NEB payout address: {$address}";
                return false;
            }
            if ($value <= 0) {
                $this->error = "invalid NEB payout amount for {$address}: {$amount}";
                return false;
            }
            $formatted = rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.');
            $args[] = $address;
            $args[] = $formatted === '' ? '0' : $formatted;
        }

        $res = $this->nebWalletCli($args);
        if ($res === false) {
            return false;
        }
        $text = $res['out'] . "\n" . $res['err'];
        if (preg_match('/\btxid\s+([0-9a-f]{64})\b/i', $text, $m)) {
            return strtolower($m[1]);
        }
        $this->error = 'NEB send returned no txid: ' . trim($text);
        return false;
    }

    /** Add wallet balance data to NEB's native getinfo response. */
    private function nebAddWalletInfo(array &$res): void
    {
        $balance = $this->nebWalletBalance();
        if ($balance === false) {
            $res['balance'] = null;
            $res['wallet_error'] = $this->error;
            return;
        }
        $res['balance'] = $balance;
        $res['unlocked_balance'] = $balance;
    }

    /**
     * NEB needs the block height to fetch a mined transaction and uses
     * different verbose field names. Return a Bitcoin-like transaction for
     * the generic block/accounting code.
     */
    private function nebTransaction(string $txid, int $height, ?array $entry = null): array|false
    {
        $raw         = $this->rpc->call('gettransaction', [$txid, $height]);
        $this->error = $this->rpc->getError();

        $tx = is_array($entry) ? ($entry['tx'] ?? null) : null;
        if (!is_array($tx) && is_array($raw)) {
            $tx = $raw;
        }
        if (!is_array($tx)) {
            return false;
        }

        $outputs = is_array($tx['outputs'] ?? null) ? $tx['outputs'] : [];
        [$totalRaw, $devFeeRaw, $poolRaw, $effectiveRaw] = $this->nebCoinbaseAmounts($outputs);

        // Coinbase accounting: use the actual block output and remove the
        // non-miner dev-fund output. For ordinary transactions keep the old
        // pool-lock/first-output behaviour used by the explorer views.
        $isCoinbase = !empty($tx['coinbase']);
        if ($isCoinbase) {
            $amount = max(0, $effectiveRaw) / 1e8;
            if ($poolRaw > 0 && abs($poolRaw - $effectiveRaw) > 1) {
                Yii::warning(
                    "NEB coinbase mismatch at height {$height}: pool " . ($poolRaw / 1e8)
                    . ' vs effective ' . ($effectiveRaw / 1e8),
                    __CLASS__
                );
            }
        } else {
            $amount = $poolRaw > 0 ? $poolRaw / 1e8 : 0.0;
            if ($amount <= 0 && isset($outputs[0]['amount'])) {
                $amount = (float) $outputs[0]['amount'] / 1e8;
            }
        }

        $vin = [];
        if (!empty($tx['coinbase'])) {
            $vin[] = ['coinbase' => 'NEB coinbase'];
        } else {
            foreach ($tx['inputs'] ?? [] as $in) {
                $inTxid = (string) ($in['txid'] ?? '');
                $index  = (int) ($in['index'] ?? 0);
                $vin[]  = [
                    'txid' => $inTxid,
                    'vout' => $index,
                    'addr' => 'input ' . substr($inTxid, 0, 8) . '…:' . $index,
                ];
            }
        }

        $vout = [];
        foreach ($outputs as $out) {
            $vout[] = [
                'value'        => (float) ($out['amount'] ?? 0) / 1e8,
                'n'            => (int) ($out['index'] ?? 0),
                'scriptPubKey' => ['hex' => (string) ($out['lock'] ?? '')],
            ];
        }

        $hex  = is_array($raw) ? (string) ($raw['hex'] ?? '') : '';
        $size = is_array($raw)
            ? (int) ($raw['size'] ?? (strlen($hex) / 2))
            : (int) ($tx['size'] ?? 0);

        return [
            'txid'          => $txid,
            'hex'           => $hex,
            'size'          => $size,
            'vin'           => $vin,
            'vout'          => $vout,
            'blockhash'     => is_array($raw) ? (string) ($raw['blockhash'] ?? '') : (string) ($entry['hash'] ?? ''),
            'confirmations' => is_array($raw)
                ? (int) ($raw['confirmations'] ?? 0)
                : (int) ($entry['confirmations'] ?? 0),
            'height'        => $height,
            'time'          => is_array($raw) ? (int) ($raw['time'] ?? 0) : (int) ($entry['time'] ?? 0),
            'category'      => 'generate',
            'amount'        => $amount,
            'coinbase_amount' => $totalRaw / 1e8,
            'devfee'        => $devFeeRaw / 1e8,
            'pool_amount'   => $poolRaw / 1e8,
            'details'       => [[
                'category' => 'generate',
                'amount'   => $amount,
                'txid'     => $txid,
                'vout'     => 0,
            ]],
        ];
    }

    /**
     * Map an Ethereum block to the Bitcoin-like shape used by the explorer
     * views. Original keys are preserved so backend callers are unaffected.
     */
    private function ethExplorerBlock(mixed $block): array|false
    {
        if (!is_object($block) && !is_array($block)) {
            return false;
        }

        /** @var EthereumRPC $eth */
        $eth = $this->rpc;
        $get = static function (mixed $src, string $key, mixed $default = null): mixed {
            return is_object($src) ? ($src->$key ?? $default) : (is_array($src) ? ($src[$key] ?? $default) : $default);
        };

        $number = (int) $eth->decodeHex((string) ($get($block, 'number', '0x0')));
        if (!isset($this->ethHead)) {
            $this->ethHead = $eth->eth_blockNumber();
        }
        $head = $this->ethHead;
        $result = is_object($block) ? (array) $block : $block;

        $result['height'] = $number;
        $result['confirmations'] = is_numeric($head) ? max(0, ((int) $head) - $number + 1) : 0;
        $result['time'] = (int) $eth->decodeHex((string) ($get($block, 'timestamp', '0x0')));
        $result['difficulty'] = $eth->decodeHex((string) ($get($block, 'difficulty', '0x0')));
        $result['version'] = (int) $eth->decodeHex((string) ($get($block, 'version', '0x0')));
        $result['size'] = (int) $eth->decodeHex((string) ($get($block, 'size', '0x0')));
        $result['bits'] = $get($block, 'bits', '');
        $result['merkleroot'] = $get($block, 'transactionsRoot', '');
        $result['previousblockhash'] = $get($block, 'parentHash', '');

        $txhashes = [];
        $rawtxs = $get($block, 'transactions', []);
        if (is_array($rawtxs)) {
            foreach ($rawtxs as $tx) {
                $hash = (is_object($tx) || is_array($tx)) ? $get($tx, 'hash') : $tx;
                if (!empty($hash)) {
                    $txhashes[] = $hash;
                }
            }
        }
        $result['tx'] = $txhashes;

        return $result;
    }

    /** Map an Ethereum transaction to the Bitcoin-like shape used by explorer views. */
    private function ethExplorerTx(mixed $tx): array|false
    {
        if (!is_object($tx) && !is_array($tx)) {
            return false;
        }

        /** @var EthereumRPC $eth */
        $eth = $this->rpc;
        $get = static function (mixed $src, string $key, mixed $default = null): mixed {
            return is_object($src) ? ($src->$key ?? $default) : (is_array($src) ? ($src[$key] ?? $default) : $default);
        };

        $value = (float) $eth->decodeHex((string) ($get($tx, 'value', '0x0'))) / 1e18;
        $to = $get($tx, 'to', '');
        if (empty($to)) {
            $to = $get($tx, 'contractAddress', '');
        }

        $result = is_object($tx) ? (array) $tx : $tx;
        $result['txid'] = $get($tx, 'hash', '');
        $result['hex'] = $get($tx, 'hex', '');
        $result['vout'] = [[
            'value' => $value,
            'scriptPubKey' => ['addresses' => [$to]],
        ]];
        $result['vin'] = [['addr' => $get($tx, 'from', '')]];

        return $result;
    }

    /**
     * Probe a Geth peer's public JSON-RPC port. Geth's admin_peers has no
     * height, ping or byte counters, so use the round-trip time and payload
     * sizes of a real eth_blockNumber/eth_chainId request instead. Public
     * bootnodes normally answer on port 8545.
     *
     * @return array{height:?int,ping:?float,rx:int,tx:int}
     */
    private function ethPeerStats(string $addr, mixed $localChain, float $deadline): array
    {
        $empty = ['height' => null, 'ping' => null, 'rx' => 0, 'tx' => 0];
        $host = '';
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $addr, $m)) {
            $host = $m[1];
        } elseif (preg_match('/^\[([^\]]+)\]:\d+$/', $addr, $m)) {
            $host = $m[1];
        }
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return $empty;
        }
        if (!function_exists('curl_init') || microtime(true) >= $deadline) {
            return $empty;
        }

        $payload = json_encode([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_blockNumber', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'eth_chainId', 'params' => []],
        ]);
        $ch = curl_init('http://' . $host . ':8545/');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 700,
            CURLOPT_TIMEOUT_MS     => 1500,
        ]);
        $t0   = microtime(true);
        $resp = curl_exec($ch);
        $rtt  = microtime(true) - $t0;
        curl_close($ch);
        if (!is_string($resp)) {
            return $empty;
        }
        $stats = [
            'height' => null,
            'ping'   => $rtt,
            'rx'     => strlen($resp),
            'tx'     => strlen((string) $payload),
        ];

        $data = json_decode($resp, true);
        if (!is_array($data)) {
            return $stats;
        }
        $block = null;
        $chain = null;
        foreach ($data as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (($row['id'] ?? null) === 1) {
                $block = $row['result'] ?? null;
            } elseif (($row['id'] ?? null) === 2) {
                $chain = $row['result'] ?? null;
            }
        }
        if (!is_string($block) || !preg_match('/^0x[0-9a-f]+$/i', $block)) {
            return $stats;
        }
        // eth_chainId() on the local node is decoded to int; a raw hex string is
        // also accepted here for callers using etherRequest() directly.
        $expected = null;
        if (is_string($localChain) && preg_match('/^0x[0-9a-f]+$/i', $localChain)) {
            $expected = (int) hexdec($localChain);
        } elseif (is_numeric($localChain)) {
            $expected = (int) $localChain;
        }
        if ($expected !== null && is_string($chain) && preg_match('/^0x[0-9a-f]+$/i', $chain)) {
            if (hexdec($chain) !== $expected) {
                return $stats;
            }
        }
        $stats['height'] = (int) hexdec($block);
        return $stats;
    }

    /**
     * Fallback ping for peers that do not expose an HTTP RPC port: time the TCP
     * handshake to the advertised devp2p address. Only public IPs are probed.
     */
    private function ethPeerTcpPing(string $addr, float $deadline): ?float
    {
        if (microtime(true) >= $deadline) {
            return null;
        }
        $host = '';
        $port = 0;
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):(\d+)$/', $addr, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        } elseif (preg_match('/^\[([^\]]+)\]:(\d+)$/', $addr, $m)) {
            $host = $m[1];
            $port = (int) $m[2];
        }
        if ($host === '' || $port < 1 || $port > 65535) {
            return null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }
        $url = strpos($host, ':') === false ? "tcp://{$host}:{$port}" : "tcp://[{$host}]:{$port}";
        $t0  = microtime(true);
        $sock = @stream_socket_client($url, $errno, $errstr, 0.35, STREAM_CLIENT_CONNECT);
        $rtt = microtime(true) - $t0;
        if (!$sock) {
            return null;
        }
        fclose($sock);
        return $rtt;
    }

    /**
     * Bitcoin-style getpeerinfo for Ethereum nodes.
     *
     * Geth only exposes the detailed peer list through the optional `admin`
     * namespace; fall back to net_peerCount() + web3_clientVersion() when it is
     * disabled so the admin peers page is never blank.
     */
    private function ethPeerInfo(): array
    {
        /** @var EthereumRPC $eth */
        $eth   = $this->rpc;
        $saved = $this->error;
        $peers = [];
        $localChain = $eth->eth_chainId();
        $deadline   = microtime(true) + 4.0;

        $raw = $eth->etherRequest('admin_peers', []);
        if (is_array($raw)) {
            foreach (array_slice($raw, 0, 12) as $p) {
                // JSON-RPC decodes each peer as stdClass, some nodes as array.
                if (is_object($p)) {
                    $p = (array) $p;
                }
                if (!is_array($p)) {
                    continue;
                }
                $network = is_object($p['network'] ?? null) ? (array) $p['network'] : ($p['network'] ?? []);
                $caps = $p['caps'] ?? [];
                $addr = (string) ($network['remoteAddress']
                    ?? ($p['listenAddr'] ?? ($p['ip'] ?? ($p['enode'] ?? ''))));
                $stats  = $this->ethPeerStats($addr, $localChain, $deadline);
                $ping   = $stats['ping'] ?? $this->ethPeerTcpPing($addr, $deadline);
                $peers[] = [
                    'addr'           => $addr,
                    'subver'         => (string) ($p['name'] ?? ''),
                    'currentheight'  => $stats['height'] ?? 0,
                    'pingtime'       => $ping !== null ? round($ping * 1000, 1) . ' ms' : '',
                    'services'       => is_array($caps) ? implode(' ', $caps) : (string) $caps,
                    'conntime'       => time(),
                    'startingheight' => '',
                    'lastrecv'       => time(),
                    'lastsend'       => time(),
                    'bytesrecv'      => $stats['rx'],
                    'bytessent'      => $stats['tx'],
                    'synthetic'      => false,
                ];
            }
        }

        if (empty($peers)) {
            $count   = $eth->net_peerCount();
            $version = $eth->web3_clientVersion();
            if (is_string($count) && preg_match('/^0x[0-9a-f]+$/i', $count)) {
                $count = hexdec($count);
            }
            $peers[] = [
                'addr'           => 'Peer count: ' . (int) $count,
                'subver'         => is_string($version) ? $version : '',
                'currentheight'  => 0,
                'pingtime'       => '',
                'services'       => '',
                'conntime'       => time(),
                'startingheight' => '',
                'lastrecv'       => time(),
                'lastsend'       => time(),
                'bytesrecv'      => 0,
                'bytessent'      => 0,
                'synthetic'      => true,
            ];
        }

        // admin_peers is unavailable on most mining nodes; do not surface that
        // failed probe as a page-level RPC error.
        $this->error = $saved;
        return $peers;
    }

    // -------------------------------------------------------------------------
    // Unified API (called by pool backend logic)
    // -------------------------------------------------------------------------

    public function __call(string $method, array $params): mixed
    {
        if ($this->type === 'Zano') {
            $result = $this->rpc->call($method, $params);
            $this->error = $this->rpc->getError();
            return $result;
        }
        if (stripos($method, 'dump') !== false || stripos($method, 'backupwallet') !== false) {
            $this->error = "{$method} not authorized!";
            Yii::warning("{$method} rpc method is not authorized!", __METHOD__);
            return false;
        }

        // --- Ethereum --------------------------------------------------------
        if ($this->type === 'Ethereum') {
            /** @var EthereumRPC $eth */
            $eth = $this->rpc;

            if (!isset($this->accounts)) {
                $accounts    = $eth->eth_accounts();
                $this->error = $eth->getError();
                if (is_array($accounts)) {
                    // A mining node may expose no local wallet accounts while
                    // still paying rewards to the configured pool address.
                    if (!empty($this->account)) {
                        $known = array_map('strtolower', $accounts);
                        if (!in_array(strtolower($this->account), $known, true)) {
                            $accounts[] = $this->account;
                        }
                    }
                    $this->accounts = $accounts;
                } else {
                    $this->accounts = null;
                }
            }
            if (!is_array($this->accounts)) {
                return false;
            }

            switch ($method) {
                case 'validateaddress':
                    $address = (string) ($params[0] ?? '');
                    return [
                        'isvalid' => preg_match('/^0x[0-9a-fA-F]{40}$/', $address) === 1,
                        'address' => $address,
                    ];

                case 'sendtoaddress':
                    return $this->gethSendToAddress($params[0] ?? '', $params[1] ?? 0);

                case 'sendmany':
                    // GETH has no batch wallet RPC; PaymentService forces the
                    // per-user sendtoaddress path for these coins.
                    $this->error = 'GETH wallet does not support sendmany; use per-user payouts';
                    return false;

                case 'getaccountaddress':
                    return !empty($params[0]) ? $params[0] : $this->account;

                case 'getinfo':
                    if (!isset($this->info)) {
                        $info    = ['accounts' => []];
                        $balance = 0.0;
                        foreach ($this->accounts as $addr) {
                            $b = (float) $eth->eth_getBalance($addr, 'latest', true);
                            $b /= 1e18;
                            $balance                 += $b;
                            $info['accounts'][$addr]  = $b;
                        }
                        $this->height        = $this->height ?: $eth->eth_blockNumber();
                        $info['balance']     = $balance;
                        $info['blocks']      = $this->height;
                        $info['gasprice']    = (float) $eth->eth_gasPrice() / 1e18;
                        $info['connections'] = $eth->net_peerCount();
                        $info['version']     = $eth->web3_clientVersion();
                        $info['chainid']     = $eth->eth_chainId();

                        // EIP-1559 fields — present on ETH mainnet, absent on ETC; ignore errors.
                        $tip = $eth->eth_maxPriorityFeePerGas();
                        if ($tip !== false) {
                            $info['maxpriorityfee'] = (float) $tip / 1e18;
                        }
                        $latestBlock = $eth->eth_getBlockByNumber('latest', false);
                        if (is_object($latestBlock) && isset($latestBlock->baseFeePerGas)) {
                            $info['basefee'] = (float) $eth->decodeHex((string) $latestBlock->baseFeePerGas) / 1e18;
                        }

                        $this->info = $info;
                    }
                    return $this->info;

                case 'getdifficulty':
                    $this->height = $eth->eth_blockNumber();
                    $this->error  = $eth->getError();
                    $block        = $eth->eth_getBlockByNumber($this->height, false);
                    $difficulty   = is_object($block) ? ($block->difficulty ?? 0) : ($block['difficulty'] ?? 0);
                    return $eth->decodeHex((string) $difficulty);

                case 'getmininginfo':
                    $this->height = $eth->eth_blockNumber();
                    $block        = $eth->eth_getBlockByNumber($this->height, false);
                    $difficulty   = is_object($block) ? ($block->difficulty ?? 0) : ($block['difficulty'] ?? 0);
                    $this->error  = $eth->getError();
                    $info = [
                        'blocks'     => $this->height,
                        'difficulty' => $eth->decodeHex((string) $difficulty),
                        'generate'   => $eth->eth_mining(),
                        'errors'     => '',
                    ];
                    // EIP-1559 nodes include baseFeePerGas in the block (ETH mainnet only)
                    $baseFee = is_object($block) ? ($block->baseFeePerGas ?? null) : ($block['baseFeePerGas'] ?? null);
                    if ($baseFee !== null) {
                        $info['basefee'] = (float) $eth->decodeHex((string) $baseFee) / 1e18;
                    }
                    return $info;

                case 'getblock':
                    $hash        = (string) ($params[0] ?? '');
                    $block       = $eth->eth_getBlockByHash($hash, true);
                    $this->error = $eth->getError();
                    return $this->ethExplorerBlock($block);

                case 'getblockhash':
                    $n           = $params[0] ?? null;
                    // eth_getBlockByNumber requires a hex quantity, not a decimal height.
                    if (is_numeric($n)) {
                        $n = '0x' . dechex((int) $n);
                    }
                    $block       = $eth->eth_getBlockByNumber($n, false);
                    $this->error = $eth->getError();
                    if (!$block) {
                        return false;
                    }
                    return is_object($block) ? ($block->hash ?? null) : ($block['hash'] ?? null);

                case 'gettransaction':
                case 'getrawtransaction':
                    $txid = (string) ($params[0] ?? '');
                    $tx   = $eth->eth_getTransactionByHash($txid);
                    if (!$tx) {
                        // Ethereum has no coinbase transaction. Backend block
                        // accounting passes the block hash for PoW rewards, so
                        // synthesize a Bitcoin-like generated transaction.
                        $block = $eth->eth_getBlockByHash($txid, false);
                        if ($block) {
                            $mapped = $this->ethExplorerBlock($block);
                            $this->error = null;
                            $conf = (int) ($mapped['confirmations'] ?? 0);
                            // Keep the reward immature until the chain's
                            // coinbase maturity is reached, otherwise earnings
                            // are credited before the node can spend them.
                            // No configured value means let the normal
                            // auto-calibration path decide mature_blocks.
                            $maturity = (int) ($this->coin->mature_blocks ?? 0);
                            $category = ($maturity > 0 && $conf < $maturity) ? 'immature' : 'generate';
                            return [
                                'txid'          => $txid,
                                'blockhash'     => $txid,
                                'time'          => (int) ($mapped['time'] ?? 0),
                                'confirmations' => $conf,
                                'details'       => [[
                                    'category' => $category,
                                    'amount'   => (float) ($this->coin->reward ?? 0),
                                ]],
                            ];
                        }
                    }
                    $this->error = $eth->getError();
                    return $this->ethExplorerTx($tx);

                case 'getwork':
                    return false;

                case 'getpeerinfo':
                    return $this->ethPeerInfo();

                case 'listsinceblock':
                    return [];

                case 'listtransactions':
                    return $this->ethListTransactions($params);

                default:
                    $res         = $eth->etherRequest($method, $params);
                    $this->error = $eth->getError();
                    return $res;
            }
        }

        // --- CryptoNote (Monero / BBR) ----------------------------------------
        if ($this->type === 'CryptoNote') {
            /** @var MoneroRPC $xmr */
            $xmr = $this->rpc;

            switch ($method) {
                case 'getinfo':
                    $res              = $xmr->call('get_info', []);
                    $res['blocks']    = $res['height'] ?? null;
                    $res['connections'] = $res['white_peerlist_size'] ?? null;
                    $balances         = $this->rpcWallet->call('get_balance', []);
                    $res['balance']   = (float) ($balances['unlocked_balance'] ?? 0) / 1e12;
                    $res['pending']   = (float) ($balances['balance'] ?? 0) / 1e12 - $res['balance'];
                    $ver              = $res['mi'] ?? null;
                    $res['version']   = (int) sprintf('%02d%02d%02d%02d',
                        $ver['ver_major'] ?? 0, $ver['ver_minor'] ?? 0,
                        $ver['ver_revision'] ?? 0, $ver['build_no'] ?? 0);
                    $this->error      = ($this->rpcWallet->error ?? '') . ($xmr->error ?? '');
                    unset($res['mi']);
                    return $res;

                case 'getmininginfo':
                    $res = $xmr->call('get_info', []);
                    $res['networkhps'] = $res['current_network_hashrate_50'] ?? null;
                    $data   = $xmr->call('get_last_block_header', []);
                    $header = $data['block_header'] ?? [];
                    $res['reward'] = (float) ($header['reward'] ?? 0) / 1e12;
                    $this->error   = $xmr->getError();
                    unset($res['current_network_hashrate_50'], $res['current_network_hashrate_350'],
                          $res['mi'], $res['grey_peerlist_size'], $res['white_peerlist_size'],
                          $res['incoming_connections_count'], $res['outgoing_connections_count'],
                          $res['max_net_seen_height'], $res['synchronization_start_height'],
                          $res['transactions_cnt_per_day'], $res['transactions_volume_per_day']);
                    return $res;

                case 'getnetworkinfo':
                    $res = $xmr->call('get_info', []);
                    $res['connections'] = $res['white_peerlist_size'] ?? null;
                    $res['networkhps']  = $res['current_network_hashrate_50'] ?? null;
                    $this->error        = $xmr->getError();
                    unset($res['current_network_hashrate_50'], $res['current_network_hashrate_350'], $res['mi']);
                    return $res;

                case 'getaccountaddress':
                    $res         = $this->rpcWallet->call('get_address', []);
                    $this->error = $this->rpcWallet->getError();
                    return $res['address'] ?? null;

                case 'getblocktemplate':
                    $gbtParams = [
                        'wallet_address' => $this->coin->master_wallet,
                        'reserve_size'   => 8,
                    ];
                    $res    = $xmr->call('get_block_template', [$gbtParams]);
                    $data   = $xmr->call('get_last_block_header', []);
                    $header = $data['block_header'] ?? [];
                    $res['coinbase'] = (float) ($header['reward'] ?? 0) / 1e4;
                    $res['reward']   = (float) ($header['reward'] ?? 0) / 1e12;
                    $this->error     = $xmr->getError();
                    return $res;

                case 'getbalance':
                    $res         = $this->rpcWallet->call('get_balance', []);
                    $this->error = $this->rpcWallet->getError();
                    return (float) ($res['unlocked_balance'] ?? 0) / 1e12;

                case 'getbalances':
                    $res         = $this->rpcWallet->call('get_balance', []);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'listtransactions':
                    return $this->xmrListTransactions($xmr);

                case 'getaddress':
                    $res         = $this->rpcWallet->call('get_address', []);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'get_bulk_payments':
                    $res         = $this->rpcWallet->call('get_bulk_payments', []);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'get_payments':
                    $namedParams = ['payment_id' => ($params[0] ?? null)];
                    $res         = $this->rpcWallet->call('get_payments', [$namedParams]);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'get_transfers':
                    $res         = $this->rpcWallet->call('get_transfers', []);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'incoming_transfers':
                    $namedParams = ['transfer_type' => ($params[0] ?? null)];
                    $res         = $this->rpcWallet->call('incoming_transfers', [$namedParams]);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'sendtoaddress':
                    $destination = [
                        'address' => $params[0] ?? '',
                        'amount'  => (float) ($params[1] ?? 0) * 1e12,
                    ];
                    $namedParams = [
                        'ring_size'    => 16,
                        'destinations' => [(object) $destination],
                        'payment_id'   => $params[2] ?? null,
                    ];
                    $res         = $this->rpcWallet->call('transfer', [$namedParams]);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'sendmany':
                    $destinations = [];
                    foreach ($params as $dest) {
                        foreach ($dest as $addr => $amount) {
                            $destinations[] = (object) ['amount' => (float) $amount * 1e12, 'address' => $addr];
                        }
                    }
                    $namedParams = [
                        'ring_size'    => 16,
                        'destinations' => $destinations,
                    ];
                    $res         = $this->rpcWallet->call('transfer', [$namedParams]);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'transfer':
                case 'transfer_original':
                    $destination = [
                        'address' => $params[1] ?? '',
                        'amount'  => (float) ($params[2] ?? 0) * 1e12,
                    ];
                    $namedParams = [
                        'ring_size'    => 16,
                        'destinations' => [(object) $destination],
                        'payment_id'   => $params[3] ?? null,
                    ];
                    $res         = $this->rpcWallet->call('transfer', [$namedParams]);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'reset':
                    $res         = $this->rpcWallet->call('rescan_blockchain', []);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'store':
                    $res         = $this->rpcWallet->call('store', []);
                    $this->error = $this->rpcWallet->getError();
                    return $res;

                case 'gettransactions':
                    $namedParams = [
                        'txs_hashes'     => [$params[0] ?? []],
                        'decode_as_json' => true,
                    ];
                    $res = $xmr->call('get_transactions', [$namedParams]);
                    unset($res['txs_as_hex'], $res['txs_as_json']);
                    $this->error = $xmr->getError();
                    return $res;

                default:
                    $res         = $xmr->call($method, $params);
                    $this->error = $xmr->getError();
                    return $res;
            }
        }

        // --- Bitcoin (default) -----------------------------------------------

        // NEB reports each peer's height as `height`; the admin peer table
        // reads `currentheight`. Normalise it without dropping the native key.
        if ($method === 'getpeerinfo') {
            $res         = $this->rpc->call($method, $params);
            $this->error = $this->rpc->getError();
            if (is_array($res)) {
                foreach ($res as &$peer) {
                    if (is_array($peer) && !isset($peer['currentheight']) && isset($peer['height'])) {
                        $peer['currentheight'] = $peer['height'];
                    }
                }
                unset($peer);
            }
            return $res;
        }

        if ($this->isNebhash && $method === 'getblock') {
            // NEB's default getblock result is a raw hex string. Always ask for
            // the verbose object, then make it look like a Bitcoin core block.
            $params[1] = true;
            $res         = $this->rpc->call($method, $params);
            $this->error = $this->rpc->getError();
            if (is_array($res)) {
                // NEB uses different field names for the same block properties.
                if (!isset($res['merkleroot']) && isset($res['bodyroot'])) {
                    $res['merkleroot'] = $res['bodyroot'];
                }
                if (!isset($res['previousblockhash']) && isset($res['parent'])) {
                    $res['previousblockhash'] = $res['parent'];
                }

                // NEB reports compact bits instead of `difficulty`.
                if (!isset($res['difficulty']) && isset($res['bits'])) {
                    $bits     = (int) $res['bits'];
                    $shift    = ($bits >> 24) & 0xff;
                    $mantissa = $bits & 0x00ffffff;
                    if ($mantissa > 0 && $shift <= 255) {
                        $res['difficulty'] = pow(2.0, 256 - $shift) / $mantissa;
                    }
                }

                // Keep the explorer's txid list intact but retain the verbose
                // entries for the getrawtransaction() bridge below.
                if (isset($res['tx']) && is_array($res['tx'])) {
                    $txids = [];
                    foreach ($res['tx'] as $tx) {
                        if (is_array($tx) && isset($tx['txid'])) {
                            $txid   = (string) $tx['txid'];
                            $txids[] = $txid;
                            $this->nebTxCache[$txid] = [
                                'height'        => (int) ($res['height'] ?? 0),
                                'hash'          => (string) ($res['hash'] ?? ''),
                                'time'          => (int) ($res['time'] ?? 0),
                                'confirmations' => (int) ($res['confirmations'] ?? 0),
                                'tx'            => $tx,
                            ];
                        } elseif (is_string($tx)) {
                            $txids[] = $tx;
                        }
                    }
                    $res['tx'] = $txids;
                }
            }
            return $res;
        }

        if ($this->isNebhash && ($method === 'sendmany' || $method === 'sendtoaddress')) {
            if ($method === 'sendmany') {
                // Bitcoin signature: sendmany account {address: amount, ...} minconf comment
                $addresses = $params[1] ?? $params[0] ?? [];
            } else {
                $addresses = [(string) ($params[0] ?? '') => (float) ($params[1] ?? 0)];
            }
            return is_array($addresses) ? $this->nebWalletSend($addresses) : false;
        }

        if ($this->isNebhash && ($method === 'getrawtransaction' || $method === 'gettransaction')) {
            $txid  = (string) ($params[0] ?? '');
            $entry = $this->nebTxCache[$txid] ?? null;
            $height = $entry
                ? (int) ($entry['height'] ?? 0)
                : (int) ($params[1] ?? 0);
            // Callers processing stored blocks pass the height explicitly;
            // explorer calls rely on the getblock() cache above.
            if ($height > 0) {
                return $this->nebTransaction($txid, $height, $entry);
            }
        }

        if ($method === 'getinfo') {
            if ($this->hasGetInfo) {
                $res = $this->rpc->call('getinfo', $params);
                if ($this->isNebhash && is_array($res)) {
                    $this->nebAddWalletInfo($res);
                }
            } else {
                $miningInfo = $this->rpc->call('getmininginfo', []);
                if (!$miningInfo) {
                    $this->error = $this->rpc->getError();
                    return false;
                }
                $walletInfo  = $this->rpc->call('getwalletinfo', []);
                $networkInfo = $this->rpc->call('getnetworkinfo', []);
                // Modern Bitcoin Core (descriptor wallets) no longer returns
                // "balance" from getwalletinfo; fall back to getbalance /
                // getbalances so updatePoolBalances() keeps coins.balance fresh.
                $walletBalance = $walletInfo['balance'] ?? null;
                if (!is_numeric($walletBalance)) {
                    $walletBalance = $this->rpc->call('getbalance', []);
                    if (!is_numeric($walletBalance)) {
                        $balances = $this->rpc->call('getbalances', []);
                        $walletBalance = $balances['mine']['trusted']
                            ?? $balances['mine']['total']
                            ?? null;
                    }
                }
                $res = [
                    'blocks'          => $miningInfo['blocks'] ?? null,
                    'difficulty'      => $miningInfo['difficulty'] ?? null,
                    'testnet'         => 'main' !== ($miningInfo['chain'] ?? 'main'),
                    'walletversion'   => $walletInfo['walletversion'] ?? null,
                    'balance'         => is_numeric($walletBalance) ? (float) $walletBalance : null,
                    'keypoololdest'   => $walletInfo['keypoololdest'] ?? null,
                    'keypoolsize'     => $walletInfo['keypoolsize'] ?? null,
                    'paytxfee'        => $walletInfo['paytxfee'] ?? null,
                    'version'         => $networkInfo['version'] ?? null,
                    'protocolversion' => $networkInfo['protocolversion'] ?? null,
                    'timeoffset'      => $networkInfo['timeoffset'] ?? null,
                    'connections'     => $networkInfo['connections'] ?? null,
                    'relayfee'        => $networkInfo['relayfee'] ?? null,
                ];
            }
        } else {
            $res = $this->rpc->call($method, $params);
        }

        $this->error = $this->rpc->getError();
        return $res;
    }

    /**
     * Reconstruct a Bitcoin-like transaction list for Ethereum wallets.
     *
     * Geth has no listtransactions RPC and native transfers are not exposed by
     * eth_getLogs, so scan a bounded number of recent blocks for transactions
     * involving the requested account (or all known accounts for '*'). Block
     * rewards mined to a wallet address are included as `generate` rows.
     */
    private function ethListTransactions(array $params): array
    {
        /** @var EthereumRPC $eth */
        $eth     = $this->rpc;
        $account = strtolower((string) ($params[0] ?? ''));
        $count   = max(1, min(2500, (int) ($params[1] ?? 500)));

        $wanted = [];
        if ($account !== '' && $account !== '*') {
            $wanted = [$account];
        } else {
            foreach ($this->accounts ?? [] as $addr) {
                $wanted[] = strtolower((string) $addr);
            }
        }
        $wanted = array_values(array_unique(array_filter($wanted)));
        if (empty($wanted)) {
            return [];
        }

        $head = (int) $eth->eth_blockNumber();
        if ($head <= 0) {
            $this->error = $eth->getError();
            return [];
        }

        // More requested rows => scan more history, within a hard cap.
        $scan = max(self::ETH_TX_MIN_SCAN_BLOCKS, min(self::ETH_TX_MAX_SCAN_BLOCKS, $count * 4));
        $from = max(0, $head - $scan + 1);
        $rows = [];

        for ($n = $head; $n >= $from && count($rows) < $count; $n--) {
            $block = $eth->eth_getBlockByNumber('0x' . dechex($n), true);
            if (!is_object($block)) {
                continue;
            }

            $blockHash = (string) ($block->hash ?? '');
            $time      = (int) $eth->decodeHex((string) ($block->timestamp ?? '0x0'));
            $confs     = $head - $n + 1;
            $miner     = strtolower((string) ($block->miner ?? ''));

            if (in_array($miner, $wanted, true)) {
                $rows[] = [
                    'blockhash'     => $blockHash,
                    'time'          => $time,
                    'category'      => 'generate',
                    'amount'        => (float) ($this->coin->reward ?? 0),
                    'address'       => (string) ($block->miner ?? ''),
                    'confirmations' => $confs,
                ];
                if (count($rows) >= $count) {
                    break;
                }
            }

            $txs = $block->transactions ?? [];
            if (!is_array($txs)) {
                continue;
            }
            foreach ($txs as $tx) {
                if (!is_object($tx)) {
                    continue;
                }
                $fromAddr = strtolower((string) ($tx->from ?? ''));
                $toAddr   = strtolower((string) ($tx->to   ?? ''));
                $receive  = in_array($toAddr, $wanted, true);
                $send     = in_array($fromAddr, $wanted, true);
                if (!$receive && !$send) {
                    continue;
                }

                $value = (float) $eth->decodeHex((string) ($tx->value ?? '0x0')) / 1e18;
                $rows[] = [
                    'txid'          => (string) ($tx->hash ?? ''),
                    'blockhash'     => $blockHash,
                    'time'          => $time,
                    'category'      => $receive ? 'receive' : 'send',
                    'amount'        => $receive ? $value : -$value,
                    'address'       => $receive ? (string) ($tx->from ?? '') : (string) ($tx->to ?? ''),
                    'confirmations' => $confs,
                ];
                if (count($rows) >= $count) {
                    break 2;
                }
            }
        }

        $this->error = $eth->getError();

        // The pool's own block records are the authoritative source for mined
        // rewards. Geth reports the physical miner address in block headers,
        // which may differ from the configured pool wallet, so the chain scan
        // above alone can miss every block this coin actually found. Put the
        // DB rows first so they win the dedupe below (they also carry a usable
        // blockhash-as-txid for the admin explorer link).
        $rows = array_merge($this->ethPoolMinedBlocks(), $rows);

        // Deduplicate (chain + DB can describe the same block), newest first.
        // Generated rewards have no real transaction, so their txid is either
        // absent (chain scan) or the block hash (DB) — they must share a key.
        $seen = [];
        $rows = array_values(array_filter($rows, static function (array $row) use (&$seen): bool {
            $blockhash = (string) ($row['blockhash'] ?? '');
            if (($row['category'] ?? '') === 'generate') {
                $key = 'generate|' . $blockhash;
            } else {
                $key = 'tx|' . $blockhash . '|' . (string) ($row['txid'] ?? '');
            }
            if ($blockhash === '' || isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;
            return true;
        }));
        // The blocks table stores confirmations as-of insertion time; refresh
        // them against the current head so the admin wallet table is live.
        foreach ($rows as &$row) {
            if (($row['category'] ?? '') !== 'generate' || empty($row['height'])) {
                continue;
            }
            $row['confirmations'] = max(0, $head - (int) $row['height'] + 1);
        }
        unset($row);

        usort($rows, static fn (array $a, array $b): int =>
            ((int) ($b['time'] ?? 0)) <=> ((int) ($a['time'] ?? 0))
        );

        return array_slice($rows, 0, $count);
    }

    /**
     * Convert the pool's `blocks` rows for this coin into Bitcoin-like
     * `generate` entries for the admin wallet transaction table.
     */
    private function ethPoolMinedBlocks(): array
    {
        $coinId = (int) ($this->coin->id ?? 0);
        if ($coinId <= 0 || Yii::$app === null || !Yii::$app->has('db')) {
            return [];
        }

        try {
            $dbRows = Yii::$app->db->createCommand(
                'SELECT height, time, amount, confirmations, blockhash, txhash ' .
                'FROM blocks WHERE coin_id = :cid ORDER BY time DESC LIMIT 2500',
                [':cid' => $coinId]
            )->queryAll();
        } catch (\Throwable $e) {
            return [];
        }

        $wallet = (string) ($this->coin->master_wallet ?? $this->account ?? '');
        $rows   = [];
        foreach ($dbRows as $b) {
            $blockHash = (string) ($b['blockhash'] ?? '');
            $rows[] = [
                'txid'          => (string) (($b['txhash'] ?? '') ?: $blockHash),
                'blockhash'     => $blockHash,
                'height'        => (int) ($b['height'] ?? 0),
                'time'          => (int) ($b['time'] ?? 0),
                'category'      => 'generate',
                'amount'        => (float) ($b['amount'] ?? 0),
                'address'       => $wallet,
                // Stored value is a snapshot from when the block was found.
                // ethListTransactions() refreshes it from the live chain head.
                'confirmations' => (int) ($b['confirmations'] ?? 0),
            ];
        }

        return $rows;
    }

    // Passthrough property access to the underlying connector
    public function __get(string $prop): mixed
    {
        return $this->rpc->$prop ?? null;
    }

    public function __set(string $prop, mixed $value): void
    {
        $this->rpc->$prop = $value;
    }

    // -------------------------------------------------------------------------
    // Admin console: execute a free-form RPC command string
    // -------------------------------------------------------------------------

    public function execute(string $query): mixed
    {
        if (empty($query)) {
            return '';
        }

        try {
            // Raw JSON passthrough (Bitcoin only)
            if (str_contains($query, '{') && json_decode($query)) {
                if ($this->rpc instanceof cBitcoinRPC) {
                    try {
                        return $this->rpc->requestJson($query);
                    } catch (\Exception $e) {
                        return false;
                    }
                }
                return false;
            }

            $parts   = explode(' ', trim($query));
            $command = array_shift($parts);

            $p = [];
            foreach ($parts as $part) {
                if ($part === 'true' || $part === 'false') {
                    $p[] = $part === 'true';
                } elseif (str_starts_with($part, '0x')) {
                    $p[] = $part; // keep ETH hex strings as-is
                } else {
                    $p[] = is_numeric($part) ? (0 + $part) : trim($part, '"');
                }
            }

            return match (count($p)) {
                0 => $this->$command(),
                1 => $this->$command($p[0]),
                2 => $this->$command($p[0], $p[1]),
                3 => $this->$command($p[0], $p[1], $p[2]),
                4 => $this->$command($p[0], $p[1], $p[2], $p[3]),
                5 => $this->$command($p[0], $p[1], $p[2], $p[3], $p[4]),
                6 => $this->$command($p[0], $p[1], $p[2], $p[3], $p[4], $p[5]),
                7 => $this->$command($p[0], $p[1], $p[2], $p[3], $p[4], $p[5], $p[6]),
                8 => $this->$command($p[0], $p[1], $p[2], $p[3], $p[4], $p[5], $p[6], $p[7]),
                default => 'error: too many parameters',
            };
        } catch (\Exception $e) {
            return false;
        }
    }

    // -------------------------------------------------------------------------
    // Private helpers
    // -------------------------------------------------------------------------

    /**
     * Build a Bitcoin-style listtransactions array from Monero's transfer APIs.
     */
    private function xmrListTransactions(MoneroRPC $xmr): array
    {
        $txs = [];

        // Incoming transfers
        $res = $this->rpcWallet->call('incoming_transfers', [['transfer_type' => 'all']]);
        $res = $res['transfers'] ?? [];
        $this->error = $this->rpcWallet->getError();

        foreach ($res as $k => $tx) {
            $tx['category'] = 'receive';
            $tx['txid']     = $tx['tx_hash'];
            $tx['amount']   = $tx['amount'] / 1e12;

            $raw = $xmr->call('get_transactions', [[
                'txs_hashes'     => [$tx['tx_hash']],
                'decode_as_json' => true,
            ]]);
            $raw = reset($raw['txs'] ?? []);
            if (!empty($raw)) {
                $k = (float) ($raw['block_height'] ?? 0) + ($k / 1000.0);
                unset($raw['as_hex'], $raw['tx_hash'], $raw['as_json']);
                $tx = array_merge($tx, $raw);
            }
            unset($tx['tx_hash']);
            $txs[sprintf('%015.4F', $k)] = $tx;
        }

        // Outgoing payments
        $res = $this->rpcWallet->call('get_bulk_payments', [['min_block_height' => 1]]);
        $res = $res['payments'] ?? [];

        foreach ($res as $k => $tx) {
            $tx['category'] = 'send';
            $tx['txid']     = $tx['tx_hash'];
            $tx['amount']   = $tx['amount'] / 1e12;

            $raw = $xmr->call('get_transactions', [[
                'txs_hashes'     => [$tx['tx_hash']],
                'decode_as_json' => true,
            ]]);
            $raw = reset($raw['txs'] ?? []);
            if (!empty($raw)) {
                $k = (float) ($raw['block_height'] ?? 0) + 0.5 + ($k / 1000.0);
                unset($raw['as_hex'], $raw['tx_hash'], $raw['as_json']);
                $tx = array_merge($tx, $raw);
            }
            unset($tx['tx_hash']);
            $txs[sprintf('%015.4F', $k)] = $tx;
        }

        krsort($txs);
        return array_values($txs);
    }
}
