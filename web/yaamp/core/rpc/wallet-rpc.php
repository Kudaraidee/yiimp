<?php
/**
 * Common yiimp Wallet RPC object
 */
class WalletRPC {

	public $type = 'Bitcoin';
	protected $rpc;
	protected $rpc_wallet;
	protected $hasGetInfo = false;
	protected $isNebhash = false;

	// cache
	protected $account;
	protected $accounts;
	protected $coin;
	protected $info;
	protected $height = 0;
	protected $ethHead = null;

	/** NEB verbose getblock results, keyed by txid, for Bitcoin-like gettransaction mapping. */
	protected $nebTxCache = array();

	/** NEB dev-fund lock: locktype 2 is a separate non-miner coinbase output. */
	const NEB_DEV_LOCK = '270bbd6380c0c7022176e202083d5671ed6bb7bc0c27350bcbd134846ce87dd5';

	// Information and debugging
	public $error;
	// public $status;
	// public $raw_response;
	// public $response;

	function __construct($userOrCoin, $pw='', $host='localhost', $port=8332, $url=null)
	{
		if (is_object($userOrCoin)) {

			$coin = $userOrCoin;
			if (($coin->algo ?? '') === 'progpowz' || strtoupper((string) ($coin->rpcencoding ?? '')) === 'ZANO') {
				// The shared adapter has no Yii dependencies.
				require_once dirname(__DIR__, 4).'/yiimp2/components/rpc/ZanoRPC.php';
				$this->type = 'Zano';
				$this->coin = $coin;
				$this->rpc = new \app\components\rpc\ZanoRPC($coin);
				return;
			}
			switch ($coin->rpcencoding) {
			case 'GETH':
			case 'NIRO':
				$this->type = 'Ethereum';
				$this->coin = $coin;
				$this->account = empty($coin->account) ? $coin->master_wallet : $coin->account;
				$this->rpc = new Ethereum($coin->rpchost, $coin->rpcport);
				break;
			case 'XMR':
				$this->type = 'CryptoNote';
				$this->rpc = new CryptoRPC($coin->rpchost, $coin->rpcport, $coin->rpcuser, $coin->rpcpasswd);
				// for now, assume the wallet in on localhost, and daemon set in the db
				$this->rpc_wallet = new CryptoRPC("127.0.0.1", $coin->rpcport, $coin->rpcuser, $coin->rpcpasswd);
				$this->coin = $coin;
				break;
			default:
				$this->type = 'Bitcoin';
				$this->coin = $coin;
				$this->rpc = new Bitcoin($coin->rpcuser, $coin->rpcpasswd, $coin->rpchost, $coin->rpcport, $url);
				// NEB nodes implement a native getinfo RPC but not the
				// Bitcoin getmininginfo/getwalletinfo/getnetworkinfo calls.
				// Keep the DB flag at 0 for stratum, which uses its own
				// NEB-specific template path.
				$this->isNebhash = (isset($coin->algo) && $coin->algo === 'nebhash') ||
					(isset($coin->symbol) && $coin->symbol === 'NEB');
				if ($this->isNebhash)
					$this->hasGetInfo = true;
				else
					$this->hasGetInfo = $coin->hasgetinfo;
			}

		} else {
			// backward compat
			$user = $userOrCoin;
			$this->rpc = new Bitcoin($user, $pw, $host, $port, $url);
		}
	}

	/**
	 * GETH mining nodes expose no unlocked wallet account. Payouts are signed
	 * locally from an Ethereum V3 keystore with gethethsig and broadcast via
	 * eth_sendRawTransaction. All paths are guarded so a missing signer can
	 * never debit a user balance before the broadcast is confirmed.
	 */
	protected function gethSignerConfig()
	{
		$bin = defined('YIIMP_GETH_SIGNER_BIN') ? constant('YIIMP_GETH_SIGNER_BIN')
			: realpath(dirname(__FILE__).'/../../../../bin/gethethsig');
		if (!$bin) $bin = dirname(__FILE__).'/../../../../bin/gethethsig';
		$password = defined('YIIMP_GETH_PASSWORD_FILE') ? constant('YIIMP_GETH_PASSWORD_FILE')
			: '/home/codex/yiimp-runtime/config/larissa-wallet/password.txt';

		$keystores = array();
		if (defined('YIIMP_GETH_KEYSTORE_FILE')) {
			$keystores[] = constant('YIIMP_GETH_KEYSTORE_FILE');
		} else {
			$dir = defined('YIIMP_GETH_KEYSTORE_DIR') ? constant('YIIMP_GETH_KEYSTORE_DIR')
				: '/home/codex/yiimp-runtime/config/larissa-wallet/keystore';
			$found = glob(rtrim($dir, '/').'/UTC*');
			if (is_array($found)) $keystores = $found;
		}

		if (!is_executable($bin)) {
			$this->error = "GETH signer is not executable: $bin";
			return null;
		}
		if (!is_readable($password)) {
			$this->error = "GETH keystore password is not readable: $password";
			return null;
		}
		if (empty($keystores)) {
			$this->error = 'No GETH keystore file configured';
			return null;
		}

		$usable = array();
		foreach ($keystores as $file) {
			if (is_readable($file)) $usable[] = $file;
		}
		if (empty($usable)) {
			$this->error = 'No readable GETH keystore file';
			return null;
		}

		return array('bin' => $bin, 'password' => $password, 'keystores' => $usable);
	}

	/** Convert an 8-decimal coin balance to an exact wei decimal string. */
	protected function gethAmountToWei($amount)
	{
		$amount = (float) $amount;
		if ($amount <= 0) return '0';
		$string = sprintf('%.8f', $amount);
		$parts = explode('.', $string, 2);
		$fraction = isset($parts[1]) ? substr($parts[1], 0, 8) : '';
		$wei = ltrim($parts[0].str_pad($fraction, 8, '0').str_repeat('0', 10), '0');
		return $wei === '' ? '0' : $wei;
	}

	/** Sign one legacy EIP-155 transfer and broadcast it. */
	protected function gethSendToAddress($address, $amount)
	{
		$this->error = null;
		$address = (string) $address;
		if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $address)) {
			$this->error = "invalid GETH address: $address";
			return false;
		}

		$from = (string) $this->account;
		if (!preg_match('/^0x[0-9a-fA-F]{40}$/', $from)) {
			$this->error = 'GETH master_wallet is not a valid address';
			return false;
		}

		$config = $this->gethSignerConfig();
		if (!$config) return false;

		$chain = $this->rpc->eth_chainId();
		if (!is_numeric($chain) || (int) $chain <= 0) {
			$this->error = $this->rpc->error ?: 'eth_chainId failed';
			return false;
		}
		$gasPrice = $this->rpc->eth_gasPrice();
		if (defined('YIIMP_GETH_GAS_PRICE')) $gasPrice = (int) constant('YIIMP_GETH_GAS_PRICE');
		if (!is_numeric($gasPrice) || (int) $gasPrice <= 0) {
			$this->error = $this->rpc->error ?: 'eth_gasPrice failed';
			return false;
		}
		$gasLimit = defined('YIIMP_GETH_GAS_LIMIT') ? (int) constant('YIIMP_GETH_GAS_LIMIT') : 21000;
		if ($gasLimit < 21000) $gasLimit = 21000;

		$valueWei = $this->gethAmountToWei($amount);
		$gasWei = (float) $gasPrice * $gasLimit;
		if ($valueWei === '0' || (float) $valueWei <= $gasWei) {
			$this->error = 'GETH payout is below the estimated gas cost';
			return false;
		}

		$nonce = $this->rpc->eth_getTransactionCount($from, 'latest');
		if (!is_numeric($nonce)) {
			$this->error = $this->rpc->error ?: 'eth_getTransactionCount failed';
			return false;
		}

		$cmdBase = array(
			$config['bin'],
			'--password-file', $config['password'],
			'--expected-address', $from,
			'--to', $address,
			'--value-wei', $valueWei,
			'--nonce', (string) (int) $nonce,
			'--gas-price', (string) (int) $gasPrice,
			'--gas-limit', (string) $gasLimit,
			'--chain-id', (string) (int) $chain,
		);

		$signerError = 'gethethsig failed';
		foreach ($config['keystores'] as $keystore) {
			$cmd = $cmdBase;
			array_splice($cmd, 1, 0, array('--keystore', $keystore));

			$descriptors = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w'));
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
				if ($signerError === '') $signerError = 'gethethsig returned no raw transaction';
				continue;
			}

			$tx = $this->rpc->eth_sendRawTransaction($out);
			if (is_string($tx) && preg_match('/^0x[0-9a-f]{64}$/i', $tx)) {
				$this->error = null;
				return $tx;
			}
			$this->error = $this->rpc->error ?: 'eth_sendRawTransaction failed';
			return false;
		}

		$this->error = $signerError;
		return false;
	}

	/**
	 * Decode a NEB bech32m payout address into the 32-byte lock hex used by
	 * the node's coinbase outputs. Used to credit only the pool's reward.
	 */
	protected function nebAddressLock($address)
	{
		$address = strtolower(trim((string) $address));
		if (strlen($address) !== 62 || strncmp($address, 'neb1', 4) !== 0) return null;

		$charset = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
		$values = array();
		$dataLength = strlen($address) - 6; // drop the bech32m checksum
		for ($i = 4; $i < $dataLength; $i++) {
			$pos = strpos($charset, $address[$i]);
			if ($pos === false) return null;
			$values[] = $pos;
		}

		$acc = 0;
		$bits = 0;
		$bytes = '';
		foreach ($values as $value) {
			$acc = ($acc << 5) | $value;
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
	 */
	protected function nebCoinbaseAmounts($outputs)
	{
		$total   = 0;
		$devFee  = 0;
		$poolAmt = 0;
		$poolLock = $this->coin ? $this->nebAddressLock($this->coin->master_wallet) : null;

		foreach ($outputs as $out) {
			$amount = (float) (isset($out['amount']) ? $out['amount'] : 0);
			$lock   = strtolower((string) (isset($out['lock']) ? $out['lock'] : ''));
			$type   = (int) (isset($out['locktype']) ? $out['locktype'] : -1);

			$total += $amount;
			if ($type === 2 || $lock === self::NEB_DEV_LOCK)
				$devFee += $amount;
			if ($poolLock !== null && $lock === $poolLock)
				$poolAmt += $amount;
		}

		return array($total, $devFee, $poolAmt, $total - $devFee);
	}

	/**
	 * NEB nodes have no Bitcoin-style wallet RPC, so balances and payouts are
	 * handled by the official `neb-wallet` CLI. Paths can be overridden with
	 * YIIMP_* defines; defaults match the local node deployment.
	 */
	protected function nebWalletConfig()
	{
		return array(
			'bin' => defined('YIIMP_NEB_WALLET_BIN') ? YIIMP_NEB_WALLET_BIN
				: '/home/codex/lrs-nodes/neb-node/bin/neb-wallet',
			'wallet' => defined('YIIMP_NEB_WALLET_FILE') ? YIIMP_NEB_WALLET_FILE
				: '/home/codex/lrs-nodes/neb-node/wallet/pool-wallet.txt',
			'password' => defined('YIIMP_NEB_WALLET_PASSWORD_FILE') ? YIIMP_NEB_WALLET_PASSWORD_FILE
				: '/home/codex/lrs-nodes/neb-node/wallet/wallet-password.txt',
			'rpc' => defined('YIIMP_NEB_RPC_URL') ? YIIMP_NEB_RPC_URL : '',
		);
	}

	/**
	 * Run neb-wallet without a shell interpolation of user data. The password
	 * is passed through the child environment, never on the command line.
	 */
	protected function nebWalletCli($args)
	{
		$cfg = $this->nebWalletConfig();
		foreach (array('bin', 'wallet', 'password') as $key) {
			if (empty($cfg[$key]) || !is_readable($cfg[$key])) {
				$this->error = "NEB wallet $key is not readable: {$cfg[$key]}";
				return false;
			}
		}
		if (!is_executable($cfg['bin'])) {
			$this->error = "NEB wallet binary is not executable: {$cfg['bin']}";
			return false;
		}

		$password = trim((string) @file_get_contents($cfg['password']));
		$cmd = escapeshellarg($cfg['bin']).' --wallet '.escapeshellarg($cfg['wallet']);
		if ($cfg['rpc'] !== '') $cmd .= ' --rpc '.escapeshellarg($cfg['rpc']);
		foreach ($args as $arg) $cmd .= ' '.escapeshellarg((string) $arg);

		$env = array(
			'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
			'NEB_WALLET_PASSWORD' => $password,
		);
		$pipes = array();
		$proc = @proc_open($cmd, array(
			0 => array('pipe', 'r'),
			1 => array('pipe', 'w'),
			2 => array('pipe', 'w'),
		), $pipes, null, $env);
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
			if (!$status['running']) break;
			usleep(20000);
		}
		$status = proc_get_status($proc);
		if (!empty($status['running'])) proc_terminate($proc, 9);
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
			$this->error = trim('neb-wallet: '.$out.' '.$err);
			return false;
		}
		return array('out' => $out, 'err' => $err);
	}

	/** Return the spendable pool balance in NEB, or false on CLI failure. */
	protected function nebWalletBalance()
	{
		$res = $this->nebWalletCli(array('balance'));
		if (!$res) return false;
		if (preg_match('/^total\s+([0-9]+(?:\.[0-9]+)?)\s+NEB\b/mi', $res['out'], $m))
			return (float) $m[1];
		$this->error = 'unable to parse neb-wallet balance output';
		return false;
	}

	/** Send one multi-output NEB payment; return the broadcast txid. */
	protected function nebWalletSend($addresses)
	{
		if (!is_array($addresses) || !count($addresses)) {
			$this->error = 'NEB payment has no recipients';
			return false;
		}

		$args = array('send');
		foreach ($addresses as $address => $amount) {
			$address = (string) $address;
			$value = (float) $amount;
			if ($this->nebAddressLock($address) === null) {
				$this->error = "invalid NEB payout address: $address";
				return false;
			}
			if ($value <= 0) {
				$this->error = "invalid NEB payout amount for $address: $amount";
				return false;
			}
			$formatted = rtrim(rtrim(number_format($value, 8, '.', ''), '0'), '.');
			$args[] = $address;
			$args[] = ($formatted === '' ? '0' : $formatted);
		}

		$res = $this->nebWalletCli($args);
		if (!$res) return false;
		$text = $res['out']."\n".$res['err'];
		if (preg_match('/\btxid\s+([0-9a-f]{64})\b/i', $text, $m))
			return strtolower($m[1]);
		$this->error = 'NEB send returned no txid: '.trim($text);
		return false;
	}

	/** Add wallet balance data to NEB's native getinfo response. */
	protected function nebAddWalletInfo(&$res)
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
	 * NEB needs the block height to fetch a mined transaction and its verbose
	 * output uses different field names. Expose a Bitcoin-like transaction so
	 * the generic block/accounting code can consume it unchanged.
	 */
	protected function nebTransaction($txid, $height, $entry = null)
	{
		$raw = $this->rpc->__call('gettransaction', array($txid, (int) $height));
		$this->error = $this->rpc->error;

		$tx = (is_array($entry) && isset($entry['tx'])) ? $entry['tx'] : null;
		if (!is_array($tx) && is_array($raw)) $tx = $raw;
		if (!is_array($tx)) return false;

		$outputs = (isset($tx['outputs']) && is_array($tx['outputs'])) ? $tx['outputs'] : array();
		list($totalRaw, $devFeeRaw, $poolRaw, $effectiveRaw) = $this->nebCoinbaseAmounts($outputs);

		// Coinbase accounting: use the actual block output and remove the
		// non-miner dev-fund output. For ordinary transactions keep the old
		// pool-lock/first-output behaviour used by the explorer views.
		$isCoinbase = !empty($tx['coinbase']);
		if ($isCoinbase) {
			$amount = max(0, $effectiveRaw) / 1e8;
			if ($poolRaw > 0 && abs($poolRaw - $effectiveRaw) > 1 && function_exists('debuglog'))
				debuglog("NEB coinbase mismatch at height {$height}: pool ".($poolRaw/1e8)." vs effective ".($effectiveRaw/1e8));
		} else {
			$amount = $poolRaw > 0 ? $poolRaw / 1e8 : 0.0;
			if ($amount <= 0 && isset($outputs[0]['amount']))
				$amount = (float) $outputs[0]['amount'] / 1e8;
		}

		$vin = array();
		if (!empty($tx['coinbase'])) {
			$vin[] = array('coinbase' => 'NEB coinbase');
		} else {
			foreach ((isset($tx['inputs']) && is_array($tx['inputs'])) ? $tx['inputs'] : array() as $in) {
				$inTxid = (string) (isset($in['txid']) ? $in['txid'] : '');
				$vout = (int) (isset($in['index']) ? $in['index'] : 0);
				$vin[] = array(
					'txid' => $inTxid,
					'vout' => $vout,
					'addr' => 'input '.substr($inTxid, 0, 8).'…:'.$vout,
				);
			}
		}

		$voutList = array();
		foreach ($outputs as $out) {
			$voutList[] = array(
				'value' => (float) (isset($out['amount']) ? $out['amount'] : 0) / 1e8,
				'n' => (int) (isset($out['index']) ? $out['index'] : 0),
				'scriptPubKey' => array('hex' => (string) (isset($out['lock']) ? $out['lock'] : '')),
			);
		}

		$hex = (is_array($raw) && isset($raw['hex'])) ? (string) $raw['hex'] : '';
		$size = (is_array($raw) && isset($raw['size']))
			? (int) $raw['size']
			: (isset($tx['size']) ? (int) $tx['size'] : (int) (strlen($hex) / 2));
		$confirmations = (is_array($raw) && isset($raw['confirmations']))
			? (int) $raw['confirmations']
			: (int) (isset($entry['confirmations']) ? $entry['confirmations'] : 0);
		$blockhash = (is_array($raw) && isset($raw['blockhash']))
			? (string) $raw['blockhash']
			: (string) (isset($entry['hash']) ? $entry['hash'] : '');
		$time = (is_array($raw) && isset($raw['time']))
			? (int) $raw['time']
			: (int) (isset($entry['time']) ? $entry['time'] : 0);

		return array(
			'txid' => $txid,
			'hex' => $hex,
			'size' => $size,
			'vin' => $vin,
			'vout' => $voutList,
			'blockhash' => $blockhash,
			'confirmations' => $confirmations,
			'height' => (int) $height,
			'time' => $time,
			'category' => 'generate',
			'amount' => $amount,
			'coinbase_amount' => $totalRaw / 1e8,
			'devfee' => $devFeeRaw / 1e8,
			'pool_amount' => $poolRaw / 1e8,
			'details' => array(array(
				'category' => 'generate',
				'amount' => $amount,
				'txid' => $txid,
				'vout' => 0,
			)),
		);
	}

	/**
	 * Ethereum RPC returns its own field names. Map them onto the Bitcoin-like
	 * shape expected by the explorer views while keeping the original keys, so
	 * backend callers that already use Ethereum fields are unaffected.
	 */
	protected function ethExplorerBlock($block)
	{
		if (!is_object($block) && !is_array($block)) return false;

		$result = is_object($block) ? (array) $block : $block;
		$number = (int) $this->rpc->decode_hex((string) arraySafeVal($block, 'number', '0x0'));
		if (!isset($this->ethHead)) $this->ethHead = $this->rpc->eth_blockNumber();
		$head = $this->ethHead;

		$result['height'] = $number;
		$result['confirmations'] = is_numeric($head) ? max(0, ((int)$head) - $number + 1) : 0;
		$result['time'] = (int) $this->rpc->decode_hex((string) arraySafeVal($block, 'timestamp', '0x0'));
		$result['difficulty'] = $this->rpc->decode_hex((string) arraySafeVal($block, 'difficulty', '0x0'));
		$result['version'] = (int) $this->rpc->decode_hex((string) arraySafeVal($block, 'version', '0x0'));
		$result['size'] = (int) $this->rpc->decode_hex((string) arraySafeVal($block, 'size', '0x0'));
		$result['bits'] = arraySafeVal($block, 'bits', '');
		$result['merkleroot'] = arraySafeVal($block, 'transactionsRoot', '');
		$result['previousblockhash'] = arraySafeVal($block, 'parentHash', '');

		$txhashes = array();
		$rawtxs = arraySafeVal($block, 'transactions', array());
		if (is_array($rawtxs)) foreach ($rawtxs as $tx) {
			$hash = (is_object($tx) || is_array($tx)) ? arraySafeVal($tx, 'hash') : $tx;
			if (!empty($hash)) $txhashes[] = $hash;
		}
		$result['tx'] = $txhashes;

		return $result;
	}

	protected function ethExplorerTx($tx)
	{
		if (!is_object($tx) && !is_array($tx)) return false;

		$result = is_object($tx) ? (array) $tx : $tx;
		$value = (double) $this->rpc->decode_hex((string) arraySafeVal($tx, 'value', '0x0')) / 1e18;
		$to = arraySafeVal($tx, 'to', '');
		if (empty($to)) $to = arraySafeVal($tx, 'contractAddress', '');

		$result['txid'] = arraySafeVal($tx, 'hash', '');
		$result['hex'] = arraySafeVal($tx, 'hex', '');
		$result['vout'] = array(array(
			'value' => $value,
			'scriptPubKey' => array('addresses' => array($to)),
		));
		$result['vin'] = array(array('addr' => arraySafeVal($tx, 'from', '')));

		return $result;
	}

	/** Time the TCP handshake to the peer's advertised devp2p address. */
	protected function ethPeerTcpPing($addr, $deadline)
	{
		if (microtime(true) >= $deadline) return null;
		$host = ''; $port = 0;
		if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):(\d+)$/', $addr, $m)) {
			$host = $m[1]; $port = (int) $m[2];
		} elseif (preg_match('/^\[([^\]]+)\]:(\d+)$/', $addr, $m)) {
			$host = $m[1]; $port = (int) $m[2];
		}
		if ($host === '' || $port < 1 || $port > 65535) return null;
		if (filter_var($host, FILTER_VALIDATE_IP,
				FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return null;
		$url = strpos($host, ':') === false ? "tcp://{$host}:{$port}" : "tcp://[{$host}]:{$port}";
		$t0 = microtime(true);
		$sock = @stream_socket_client($url, $errno, $errstr, 0.35, STREAM_CLIENT_CONNECT);
		$rtt = microtime(true) - $t0;
		if (!$sock) return null;
		fclose($sock);
		return $rtt;
	}

	/**
	 * Probe a Geth peer's public JSON-RPC port for height, round-trip time and
	 * the bytes exchanged (admin_peers exposes none of these).
	 */
	protected function ethPeerStats($addr, $localChain, $deadline)
	{
		$empty = array('height' => null, 'ping' => null, 'rx' => 0, 'tx' => 0);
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
		if (!function_exists('curl_init') || microtime(true) >= $deadline) return $empty;

		$payload = json_encode(array(
			array('jsonrpc' => '2.0', 'id' => 1, 'method' => 'eth_blockNumber', 'params' => array()),
			array('jsonrpc' => '2.0', 'id' => 2, 'method' => 'eth_chainId', 'params' => array()),
		));
		$ch = curl_init('http://'.$host.':8545/');
		curl_setopt_array($ch, array(
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $payload,
			CURLOPT_HTTPHEADER => array('Content-Type: application/json'),
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT_MS => 700,
			CURLOPT_TIMEOUT_MS => 1500,
		));
		$t0 = microtime(true);
		$resp = curl_exec($ch);
		$rtt = microtime(true) - $t0;
		curl_close($ch);
		if (!is_string($resp)) return $empty;
		$stats = array(
			'height' => null,
			'ping' => $rtt,
			'rx' => strlen($resp),
			'tx' => strlen((string) $payload),
		);

		$data = json_decode($resp, true);
		if (!is_array($data)) return $stats;

		$block = null; $chain = null;
		foreach ($data as $row) {
			if (!is_array($row)) continue;
			if (isset($row['id']) && $row['id'] == 1) $block = isset($row['result']) ? $row['result'] : null;
			if (isset($row['id']) && $row['id'] == 2) $chain = isset($row['result']) ? $row['result'] : null;
		}
		if (!is_string($block) || !preg_match('/^0x[0-9a-f]+$/i', $block)) return $stats;
		$expected = null;
		if (is_string($localChain) && preg_match('/^0x[0-9a-f]+$/i', $localChain)) {
			$expected = (int) hexdec($localChain);
		} elseif (is_numeric($localChain)) {
			$expected = (int) $localChain;
		}
		if ($expected !== null && is_string($chain) && preg_match('/^0x[0-9a-f]+$/i', $chain)) {
			if (hexdec($chain) !== $expected) return $stats;
		}
		$stats['height'] = (int) hexdec($block);
		return $stats;
	}

	function __call($method, $params)
	{
		if ($this->type === 'Zano') {
			$result = $this->rpc->call($method, $params);
			$this->error = $this->rpc->getError();
			return $result;
		}
		if (stripos($method, "dump") !== false || stripos($method, "backupwallet") !== false) {
			$this->error = "$method not authorized!";
			debuglog("$method rpc method is not authorized!");
			return false;
		}

		if ($this->type == 'Ethereum') {
			// A mining node does not need to expose a local wallet. Use the
			// configured pool address instead of eth_accounts() when present.
			if (!isset($this->accounts)) {
				$accounts = $this->rpc->eth_accounts();
				$this->error = $this->rpc->error;
				if (is_array($accounts)) {
					// A mining node can expose no local wallet accounts while
					// still paying block rewards to the configured pool address.
					if (!empty($this->account)) {
						$known = array_map('strtolower', $accounts);
						if (!in_array(strtolower($this->account), $known, true)) {
							$accounts[] = $this->account;
						}
					}
					$this->accounts = $accounts;
				} elseif (!empty($this->account)) {
					$this->accounts = array($this->account);
					$this->error = '';
				}
			}
			if (!is_array($this->accounts)) {
				// if wallet is stopped
				return false;
			}
			// convert common methods used by yiimp
			switch ($method) {
			case 'validateaddress':
				$address = arraySafeVal($params, 0, '');
				$valid = preg_match('/^0x[0-9a-fA-F]{40}$/', (string) $address) === 1;
				return array('isvalid' => $valid, 'address' => $address);
			case 'sendtoaddress':
				return $this->gethSendToAddress(arraySafeVal($params, 0, ''), arraySafeVal($params, 1, 0));
			case 'sendmany':
				// GETH has no batch wallet RPC. Payment code forces the
				// per-user sendtoaddress path for these coins.
				$this->error = 'GETH wallet does not support sendmany; use per-user payouts';
				return false;
			case 'getaccountaddress':
				if (!empty($params[0]))
					return $params[0];
				return $this->account;
			case 'getinfo':
				if (!isset($this->info)) {
					$info = array();
					$info['accounts'] = array();
					$balances = 0;

					foreach ($this->accounts as $addr) {
						// web3.fromWei(eth.getBalance("0x..."), "ether")
						$balance = (double) $this->rpc->eth_getBalance($addr,'latest', true);
						$balance /= 1e18;
						$balances += $balance;
						$info['accounts'][$addr] = $balance;
					}
					$info['balance'] = $balances;
					$this->height = $this->height ? $this->height : $this->rpc->eth_blockNumber();
					$info['blocks'] = $this->height;
					$block = $this->rpc->eth_getBlockByNumber('latest', false);
					$info['difficulty'] = $this->rpc->decode_hex(objSafeVal($block, 'difficulty', 0));
					$info['gasprice'] = (double) $this->rpc->eth_gasPrice();
					$info['gasprice'] /= 1e18;
					$info['connections'] = $this->rpc->net_peerCount();
					$info['version'] = $this->rpc->web3_clientVersion();
					$this->info = $info;
				}
				return $this->info;
			case 'getdifficulty':
				$this->error = $this->rpc->error;
				$block = $this->rpc->eth_getBlockByNumber('latest', false);
				$difficulty = objSafeVal($block, 'difficulty', 0);
				return $this->rpc->decode_hex($difficulty);
			case 'getmininginfo':
				$info = array();
				$this->height = $this->height ? $this->height : $this->rpc->eth_blockNumber();
				$info['blocks'] = $this->height;
				$block = $this->rpc->eth_getBlockByNumber('latest', false);
				$difficulty = objSafeVal($block, 'difficulty', 0);
				$info['difficulty'] = $this->rpc->decode_hex($difficulty);
				$info['generate'] = $this->rpc->eth_mining();
				$info['errors'] = '';
				$this->error = $this->rpc->error;
				return $info;
			case 'getblock':
				$hash = arraySafeVal($params,0);
				$block = $this->rpc->eth_getBlockByHash($hash, true);
				$this->error = $this->rpc->error;
				return $this->ethExplorerBlock($block);
			case 'getblockhash':
				$n = arraySafeVal($params,0);
				// eth_getBlockByNumber requires a hex quantity, not a decimal height.
				if (is_numeric($n)) $n = '0x'.dechex((int)$n);
				$block = $this->rpc->eth_getBlockByNumber($n, false);
				$this->error = $this->rpc->error;
				if (!$block) return false;
				return arraySafeVal($block, 'hash');
			case 'gettransaction':
			case 'getrawtransaction':
				$txid = arraySafeVal($params,0,'');
				$tx = $this->rpc->eth_getTransactionByHash($txid);
				if (!$tx) {
					// Ethereum has no coinbase transaction. Backend block accounting
					// passes the block hash for PoW rewards, so synthesize the
					// Bitcoin-like generated transaction from the coin's reward.
					$block = $this->rpc->eth_getBlockByHash($txid, false);
					if ($block) {
						$mapped = $this->ethExplorerBlock($block);
						$this->error = NULL;
						$conf = (int) arraySafeVal($mapped, 'confirmations', 0);
						// Parallax/XHash chains defer the coinbase reward by
						// mature_blocks (100 on LAX). With no configured value,
						// keep the old `generate` response so the normal
						// auto-calibration path can still set mature_blocks.
						$maturity = (int) ($this->coin ? $this->coin->mature_blocks : 0);
						$category = ($maturity > 0 && $conf < $maturity) ? 'immature' : 'generate';
						return array(
							'txid' => $txid,
							'blockhash' => $txid,
							'time' => arraySafeVal($mapped, 'time', 0),
							'confirmations' => $conf,
							'details' => array(array(
								'category' => $category,
								// Yii AR exposes columns via __get, so arraySafeVal() cannot see them.
								'amount' => (double) ($this->coin ? $this->coin->reward : 0),
							)),
						);
					}
				}
				$this->error = $this->rpc->error;
				return $this->ethExplorerTx($tx);
			case 'getwork':
				return false; //$this->rpc->eth_getWork(); auto enable miner!
			// todo...
			case 'getpeerinfo':
				// Geth hides its peer list behind the optional admin namespace. Try
				// admin_peers, then fall back to the peer count + client string so
				// the admin peers page is not blank on mining nodes.
				$saved = $this->error;
				$peers = array();
				$localChain = $this->rpc->ether_request('eth_chainId', array());
				$deadline = microtime(true) + 4.0;
				$raw = $this->rpc->ether_request('admin_peers', array());
				if (is_array($raw)) {
					foreach (array_slice($raw, 0, 12) as $p) {
						// JSON-RPC decodes each peer as stdClass, some nodes as array.
						if (is_object($p)) $p = (array) $p;
						if (!is_array($p)) continue;
						$caps = isset($p['caps']) && is_array($p['caps']) ? implode(' ', $p['caps']) : '';
						$network = isset($p['network']) ? $p['network'] : array();
						if (is_object($network)) $network = (array) $network;
						$node = isset($network['remoteAddress']) ? $network['remoteAddress'] :
							(isset($p['listenAddr']) ? $p['listenAddr'] :
							(isset($p['ip']) ? $p['ip'] : (isset($p['enode']) ? $p['enode'] : '')));
						$stats = $this->ethPeerStats($node, $localChain, $deadline);
						$ping = $stats['ping'] !== null ? $stats['ping'] : $this->ethPeerTcpPing($node, $deadline);
						$peers[] = array(
							'addr' => $node, 'subver' => isset($p['name']) ? $p['name'] : '',
							'currentheight' => $stats['height'] !== null ? $stats['height'] : 0,
							'pingtime' => $ping !== null ? round($ping * 1000, 1).' ms' : '',
							'services' => $caps,
							'conntime' => time(), 'startingheight' => '',
							'lastrecv' => time(), 'lastsend' => time(),
							'bytesrecv' => $stats['rx'], 'bytessent' => $stats['tx'], 'synthetic' => false,
						);
					}
				}
				if (empty($peers)) {
					$count = $this->rpc->net_peerCount();
					$version = $this->rpc->web3_clientVersion();
					$peers[] = array(
						'addr' => 'Peer count: '.(int)$count,
						'subver' => is_string($version) ? $version : '',
						'currentheight' => 0, 'pingtime' => '', 'services' => '',
						'conntime' => time(), 'startingheight' => '',
						'lastrecv' => time(), 'lastsend' => time(),
						'bytesrecv' => 0, 'bytessent' => 0, 'synthetic' => true,
					);
				}
				$this->error = $saved;
				return $peers;
			case 'listtransactions':
				$txs = array();
				return $txs;
			case 'listsinceblock':
				$txs = array();
				return $txs;
			default:
				$res = $this->rpc->ether_request($method,$params);
				$this->error = $this->rpc->error;
				return $res;
			}
		}

		// XMR & BBR
		else if ($this->type == 'CryptoNote')
		{
			// convert some rpc methods used by yiimp (and handle wallet rpc, very limited)
			switch ($method) {
			case "getinfo":
				$res = $this->rpc->getinfo();
				$res["blocks"] = arraySafeVal($res,"height");
				$res["connections"] = arraySafeVal($res,"white_peerlist_size");
				$balances = $this->rpc_wallet->getbalance();
				$res["balance"] = arraySafeVal($balances,"unlocked_balance") / 1e12;
				$res["pending"] = arraySafeVal($balances,"balance",0) / 1e12 - $res["balance"];
				$ver = arraySafeVal($res,"mi");
				$res["version"] = (int) sprintf("%02d%02d%02d%02d", // BBR
					arraySafeVal($ver,"ver_major"), arraySafeVal($ver,"ver_minor"), arraySafeVal($ver,"ver_revision"), arraySafeVal($ver,"build_no"));
				$this->error = $this->rpc_wallet->error.$this->rpc->error;
				unset($res["mi"]);
				break;
			case "getmininginfo":
				$res = $this->rpc->getinfo();
				$res["networkhps"] = arraySafeVal($res,"current_network_hashrate_50");
				unset($res["current_network_hashrate_50"]);
				unset($res["current_network_hashrate_350"]);
				unset($res["mi"]);
				unset($res["grey_peerlist_size"]);
				unset($res["white_peerlist_size"]);
				unset($res["incoming_connections_count"]);
				unset($res["outgoing_connections_count"]);
				unset($res["max_net_seen_height"]);
				unset($res["synchronization_start_height"]);
				unset($res["transactions_cnt_per_day"]);
				unset($res["transactions_volume_per_day"]);
				unset($res["mi"]);
				$data = $this->rpc->getlastblockheader();
				$header = arraySafeVal($data,"block_header");
				$res["reward"] = (double) arraySafeVal($header,"reward") / 1e12;
				$this->error = $this->rpc->error;
				break;
			case "getnetworkinfo":
				$res = $this->rpc->getinfo();
				$res["connections"] = arraySafeVal($res,"white_peerlist_size");
				$res["networkhps"] = arraySafeVal($res,"current_network_hashrate_50");
				unset($res["current_network_hashrate_50"]);
				unset($res["current_network_hashrate_350"]);
				unset($res["mi"]);
				$this->error = $this->rpc->error;
				break;
			case 'getaccountaddress':
				$res = $this->rpc_wallet->getaddress();
				$res = objSafeVal($res, "address");
				$this->error = $this->rpc_wallet->error;
				break;
			case 'getblocktemplate':
				$gbt_params = array(
					"wallet_address" => $this->coin->master_wallet,
					"reserve_size"   => 8, // extra data
					"alias_details"  => null,
				);
				$res = $this->rpc->getblocktemplate($gbt_params);
				$data = $this->rpc->getlastblockheader();
				$header = arraySafeVal($data,"block_header");
				$res["coinbase"] = (double) arraySafeVal($header,"reward") / 1e4;
				$res["reward"] = (double) arraySafeVal($header,"reward") / 1e12;
				$this->error = $this->rpc->error;
				break;
			case "getbalance":
				$res = $this->rpc_wallet->getbalance();
				$this->error = $this->rpc_wallet->error;
				$res = arraySafeVal($res,"unlocked_balance") / 1e12;
				break;
			case "getbalances":
				$res = $this->rpc_wallet->getbalance();
				$this->error = $this->rpc_wallet->error;
				break;
			case 'listtransactions':
				// make it as close as possible as bitcoin rpc... sigh (todo: xmr-rpc function)
				$txs = array();
				$named_params = array('transfer_type' => 'all');
				$res = $this->rpc_wallet->incoming_transfers($named_params);
				$res = isset($res['transfers']) ? $res['transfers'] : array();
				$this->error = $this->rpc_wallet->error;
				foreach ($res as $k=>$tx) {
					$tx['category'] = 'receive';
					$tx['txid'] = $tx['tx_hash'];
					$tx['amount'] = $tx['amount'] / 1e12;
					$raw = $this->rpc->gettransactions(array(
						'txs_hashes' => array($tx['tx_hash']),
						'decode_as_json' => true
					));
					$raw = reset(arraySafeVal($raw,'txs',array()));
					if (!empty($raw)) {
						$k = (double) $raw['block_height'] + ($k/1000.0);
						unset($raw['as_hex']);
						unset($raw['tx_hash']);
						//$raw['json'] = json_decode($raw['as_json']);
						unset($raw['as_json']);
					}
					$tx = array_merge($tx, $raw);
					unset($tx['tx_hash']);
					$k = sprintf("%015.4F", $k); // sort key
					$txs[$k] = $tx;
				}
				$named_params = array('min_block_height' => 1);
				$res = $this->rpc_wallet->get_bulk_payments($named_params);
				$res = isset($res['payments']) ? $res['payments'] : array();
				foreach ($res as $k=>$tx) {
					$tx['category'] = 'send';
					$k = (double) $raw['block_height'] + 0.5 + ($k/1000.0); // sort key
					$tx['txid'] = $tx['tx_hash'];
					$tx['amount'] = $tx['amount'] / 1e12;
					$raw = $this->rpc->gettransactions(array(
						'txs_hashes' => array($tx['tx_hash']),
						'decode_as_json' => true
					));
					$raw = reset(arraySafeVal($raw,'txs',array()));
					if (!empty($raw)) {
						unset($raw['as_hex']);
						unset($raw['tx_hash']);
						//$raw['json'] = json_decode($raw['as_json']);
						unset($raw['as_json']);
					}
					$tx = array_merge($tx, $raw);
					unset($tx['tx_hash']);
					$k = sprintf("%015.4F", $k);
					$txs[$k] = $tx;
				}
				krsort($txs);
				$res = array_values($txs);
				break;
			case 'getaddress':
				$res = $this->rpc_wallet->getaddress();
				$this->error = $this->rpc_wallet->error;
				break;
			case 'get_bulk_payments':
				$res = $this->rpc_wallet->get_bulk_payments();
				$this->error = $this->rpc_wallet->error;
				break;
			case 'get_payments':
				$named_params = array(
					"payment_id"=>arraySafeVal($params, 0)
				);
				$res = $this->rpc_wallet->get_payments($named_params);
				$this->error = $this->rpc_wallet->error;
				break;
			case 'get_transfers': // deprecated ?
				$res = $this->rpc_wallet->get_transfers();
				$this->error = $this->rpc_wallet->error;
				break;
			case 'incoming_transfers': // deprecated ?
				$named_params = array(
					"transfer_type"=>arraySafeVal($params, 0)
				);
				$res = $this->rpc_wallet->incoming_transfers($named_params);
				$this->error = $this->rpc_wallet->error;
				break;
			case 'sendtoaddress':
				// 3rd param is "payment id"
				$destination = array(
					"address"=>arraySafeVal($params, 0),
					"amount"=> (double) arraySafeVal($params, 1) * 1e12,
				);
				$named_params = array(
					"mixin"=>0,
					"destinations" => array((object)$destination),
					"payment_id" => arraySafeVal($params, 2),
				);
				$res = $this->rpc_wallet->transfer($named_params);
				$this->error = $this->rpc_wallet->error;
				break;
			case 'sendmany':
				$destinations = array();
				foreach ($params as $dest) {
					foreach ($dest as $addr => $amount) {
						$data = array("amount" => (double) $amount * 1e12, "address"=>$addr);
						$destinations[] = (object) $data;
					}
				}
				$named_params = array(
					"mixin"=>arraySafeVal($params, 0, 0),
					"destinations"=>$destinations,
				);
				$res = $this->rpc_wallet->transfer($named_params);
				$this->error = $this->rpc_wallet->error;
				break;
			case 'transfer':
			case 'transfer_original':
				$destination = array(
					"address"=> arraySafeVal($params, 1),
					"amount"=> (double) arraySafeVal($params, 2, 0) * 1e12,
					// also: "fee" "unlock_time"
				);
				$destinations = array();
				$destinations[] = (object)$destination;
				$named_params = array(
					"mixin" => arraySafeVal($params, 0, 0),
					"destinations" => $destinations,
					"payment_id" => arraySafeVal($params, 3),
				);
				$res = $this->rpc_wallet->transfer($named_params);
				$this->error = $this->rpc_wallet->error;
				break;
			case 'reset':
				$res = $this->rpc_wallet->reset();
				$this->error = $this->rpc_wallet->error;
				break;
			case 'store':
				$res = $this->rpc_wallet->store();
				$this->error = $this->rpc_wallet->error;
				break;
			case 'gettransactions':
				$named_params = array(
					"txs_hashes" => array(arraySafeVal($params, 0, array())),
					'decode_as_json' => true
				);
				$res = $this->rpc->gettransactions($named_params);
				unset($res['txs_as_hex']); // dup
				unset($res['txs_as_json']); // dup
				$this->error = $this->rpc->error;
				return $res;
			default:
				// default to daemon
				$res = $this->rpc->__call($method,$params);
				$this->error = $this->rpc->error;
			}

			return $res;
		}

		// Bitcoin RPC
		if ($this->isNebhash && $method === 'getblock') {
			// NEB's default getblock result is a raw hex string. Ask for the
			// verbose object and expose the Bitcoin field names used by yiimp.
			$params[1] = true;
			$res = $this->rpc->__call($method, $params);
			$this->error = $this->rpc->error;
			if (is_array($res)) {
				if (!isset($res['merkleroot']) && isset($res['bodyroot']))
					$res['merkleroot'] = $res['bodyroot'];
				if (!isset($res['previousblockhash']) && isset($res['parent']))
					$res['previousblockhash'] = $res['parent'];
				if (!isset($res['difficulty']) && isset($res['bits'])) {
					$bits = (int) $res['bits'];
					$shift = ($bits >> 24) & 0xff;
					$mantissa = $bits & 0x00ffffff;
					if ($mantissa > 0 && $shift <= 255)
						$res['difficulty'] = pow(2.0, 256 - $shift) / $mantissa;
				}
				if (isset($res['tx']) && is_array($res['tx'])) {
					$txids = array();
					foreach ($res['tx'] as $tx) {
						if (is_array($tx) && isset($tx['txid'])) {
							$txid = (string) $tx['txid'];
							$txids[] = $txid;
							$this->nebTxCache[$txid] = array(
								'height' => (int) (isset($res['height']) ? $res['height'] : 0),
								'hash' => (string) (isset($res['hash']) ? $res['hash'] : ''),
								'time' => (int) (isset($res['time']) ? $res['time'] : 0),
								'confirmations' => (int) (isset($res['confirmations']) ? $res['confirmations'] : 0),
								'tx' => $tx,
							);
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
				$addresses = isset($params[1]) ? $params[1] : (isset($params[0]) ? $params[0] : array());
			} else {
				$addresses = array(
					(string) (isset($params[0]) ? $params[0] : '') =>
					(float) (isset($params[1]) ? $params[1] : 0),
				);
			}
			return is_array($addresses) ? $this->nebWalletSend($addresses) : false;
		}

		if ($this->isNebhash && ($method === 'gettransaction' || $method === 'getrawtransaction')) {
			$txid = (string) (isset($params[0]) ? $params[0] : '');
			$entry = isset($this->nebTxCache[$txid]) ? $this->nebTxCache[$txid] : null;
			$height = $entry
				? (int) $entry['height']
				: (int) (isset($params[1]) ? $params[1] : 0);
			if ($height > 0)
				return $this->nebTransaction($txid, $height, $entry);
		}

		switch ($method) {
			case 'getpeerinfo':
				$res = $this->rpc->__call($method,$params);
				// NEB reports peer height as `height`; legacy views read
				// `currentheight`. Keep the native key and add the alias.
				if (is_array($res)) foreach ($res as &$peer) {
					if (is_array($peer) && !isset($peer['currentheight']) && isset($peer['height']))
						$peer['currentheight'] = $peer['height'];
				}
				unset($peer);
				break;
			case 'getinfo':
				if ($this->hasGetInfo) {
					$res = $this->rpc->__call($method,$params);
					if ($this->isNebhash && is_array($res)) $this->nebAddWalletInfo($res);
				} else {
					$miningInfo = $this->rpc->getmininginfo();
					if (!$miningInfo) { $res = false; break; }
					$res["blocks"] = arraySafeVal($miningInfo,"blocks");
					$res["difficulty"] = arraySafeVal($miningInfo,"difficulty");
					$res["testnet"] = "main" != arraySafeVal($miningInfo,"chain");
					$walletInfo = $this->rpc->getwalletinfo();
					$res["walletversion"] = arraySafeVal($walletInfo,"walletversion");
					// Descriptor wallets (including Telestai 3.x) omit balance
					// from getwalletinfo. Read spendable funds explicitly.
					$walletBalance = arraySafeVal($walletInfo, 'balance');
					if (!is_numeric($walletBalance)) {
						$walletBalance = $this->rpc->getbalance();
						if (!is_numeric($walletBalance)) {
							$balances = $this->rpc->getbalances();
							$walletBalance = $balances['mine']['trusted'] ?? $balances['mine']['total'] ?? null;
						}
					}
					$res["balance"] = is_numeric($walletBalance) ? (float) $walletBalance : null;
					$res["keypoololdest"] = arraySafeVal($walletInfo,"keypoololdest");
					$res["keypoolsize"] = arraySafeVal($walletInfo,"keypoolsize");
					$res["paytxfee"] = arraySafeVal($walletInfo,"paytxfee");
					$networkInfo = $this->rpc->getnetworkinfo();
					$res["version"] = arraySafeVal($networkInfo,"version");
					$res["protocolversion"] = arraySafeVal($networkInfo,"protocolversion");
					$res["timeoffset"] = arraySafeVal($networkInfo,"timeoffset");
					$res["connections"] = arraySafeVal($networkInfo,"connections");
//                    			$res["proxy"] = arraySafeVal($networkInfo,"networks")[0]["proxy"];
					$res["relayfee"] = arraySafeVal($networkInfo,"relayfee");
				}
				break;
			default:
				$res = $this->rpc->__call($method,$params);
        	}

		$this->error = $this->rpc->error;
		return $res;
	}

	function __get($prop)
	{
		return $this->rpc->$prop;
	}

	function __set($prop, $value)
	{
		//debuglog("wallet set $prop ".json_encode($value));
		$this->rpc->$prop = $value;
	}

	function execute($query)
	{
		$result = '';

		if (!empty($query)) try {

			// if its a raw json query...
			if (strpos($query,"{") !== false && json_decode($query)) {
				try {
					debuglog($query);
					$result = $this->rpc->request_json($query);
				} catch (Exception $e) {
					$result = false;
				}
				return $result;
			}

			$params = explode(' ', trim($query));
			$command = array_shift($params);

			$p = array();
			foreach ($params as $param) {
				if ($param === 'true' || $param === 'false') {
					$param = $param === 'true' ? true : false;
				}
				else if (strpos($param, '0x') === 0)
					$param = "$param"; // eth hex crap
				else
					$param = (is_numeric($param)) ? 0 + $param : trim($param,'"');
				$p[] = $param;
			}

			switch (count($params)) {
			case 0:
				$result = $this->$command();
				break;
			case 1:
				$result = $this->$command($p[0]);
				break;
			case 2:
				$result = $this->$command($p[0], $p[1]);
				break;
			case 3:
				$result = $this->$command($p[0], $p[1], $p[2]);
				break;
			case 4:
				$result = $this->$command($p[0], $p[1], $p[2], $p[3]);
				break;
			case 5:
				$result = $this->$command($p[0], $p[1], $p[2], $p[3], $p[4]);
				break;
			case 6:
				$result = $this->$command($p[0], $p[1], $p[2], $p[3], $p[4], $p[5]);
				break;
			case 7:
				$result = $this->$command($p[0], $p[1], $p[2], $p[3], $p[4], $p[5], $p[6]);
				break;
			case 8:
				$result = $this->$command($p[0], $p[1], $p[2], $p[3], $p[4], $p[5], $p[6], $p[7]);
				break;
			default:
				$result = 'error: too much parameters';
			}

		} catch (Exception $e) {
			$result = false;
		}

		return $result;
	}

}
