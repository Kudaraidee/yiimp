<?php

function BackendPayments()
{
	// attempt to increase max execution time limit for the cron job
	set_time_limit(300);

	$list = getdbolist('db_coins', "enable and id in (select distinct coinid from accounts)");
	foreach($list as $coin)
		BackendCoinPayments($coin);

	dborun("update accounts set balance=0 where coinid=0");
}

function BackendUserCancelFailedPayment($userid)
{
	$user = getdbo('db_accounts', intval($userid));
	if(!$user) return false;

	$amount_failed = 0.0;
	$failed = getdbolist('db_payouts', "account_id=:uid AND IFNULL(tx,'') = ''", array(':uid'=>$user->id));
	if (!empty($failed)) {
		foreach ($failed as $payout) {
			$amount_failed += floatval($payout->amount);
			$payout->delete();
		}
		$user->balance += $amount_failed;
		$user->save();
		return $amount_failed;
	}

	return 0.0;
}

function BackendCoinPayments($coin)
{
//	debuglog("BackendCoinPayments $coin->symbol");
	$remote = new WalletRPC($coin);

	$info = $remote->getinfo();
	if ($remote->type === 'Zano' && (!$info || empty($info['wallet_ready']) || !isset($info['balance']))) {
		debuglog('ZANO payout deferred: '.($info['wallet_error'] ?? 'node or wallet is syncing'));
		return;
	}
	if(!$info) {
		debuglog("payment: can't connect to {$coin->symbol} wallet");
		return;
	}

	// NEB has no Bitcoin wallet RPC; WalletRPC reads the balance through the
	// local neb-wallet CLI. Never debit users when that balance is unknown.
	$is_neb = ($coin->algo == 'nebhash' || $coin->symbol == 'NEB');
	// GETH has no batch wallet RPC: every payout is signed locally and sent as
	// its own raw transaction, so always use the per-user sendtoaddress path.
	$is_geth = ($coin->rpcencoding == 'GETH' || $coin->rpcencoding == 'NIRO' || $remote->type == 'Ethereum');
	if ($is_neb && arraySafeVal($info, 'balance', null) === null) {
		debuglog("payment: cannot read {$coin->symbol} wallet balance ".arraySafeVal($info, 'wallet_error', ''));
		return;
	}

	$txfee = floatval($coin->txfee);
	$min_payout = max(floatval(YAAMP_PAYMENTS_MINI), floatval($coin->payout_min), $txfee);

	if(date("w", time()) == 0 && date("H", time()) > 18) { // sunday evening, minimum reduced
		$min_payout = max($min_payout/10, $txfee);
		if($coin->symbol == 'DCR') $min_payout = 0.01005;
	}

	$users = getdbolist('db_accounts', "balance>$min_payout AND (payout_threshold IS NULL OR balance>payout_threshold) AND coinid={$coin->id} and !is_locked ORDER BY balance DESC");

	// MCA has 100 units per coin. Truncate at ledger precision so dust stays credited.
	$is_mca = $coin->symbol === 'MCA' && $coin->algo === 'mercahash';
	$mca_amount = static function ($balance) {
		return intdiv((int) round($balance * 1e8), 1000000) / 100;
	};
	// todo: enhance/detect payout_max from normal sendmany error
	if($remote->type === 'Zano' || $is_geth || $coin->symbol == 'BITC' || $coin->symbol == 'BNODE' || $coin->symbol == 'BOD' || $coin->symbol == 'DIME' || $coin->symbol == 'BTCRY' || $coin->symbol == 'IOTS' || $coin->symbol == 'ECC' || $coin->symbol == 'ADOT' || $coin->symbol == 'SAPP' || $coin->symbol == 'CURVE' || $coin->symbol == 'CBE' || $coin->symbol == 'PEPEW' || !empty($coin->payout_max))
	{
		foreach($users as $user)
		{
			$user = getdbo('db_accounts', $user->id);
			if(!$user) continue;

			$amount = $user->balance;
			while($user->balance > $min_payout && $amount > $min_payout)
			{
				if ($is_mca) {
					$amount = $mca_amount(min($amount, $user->balance));
					if ($amount <= 0) break;
				}
				debuglog("$coin->symbol sendtoaddress $user->username $amount");
				$tx = $remote->sendtoaddress($user->username, round($amount, 8));
				if(!$tx)
				{
					$error = $remote->error;
					debuglog("RPC $error, {$user->username}, $amount");
					// No debit happens until a txid exists. Never halve a GETH
					// amount to work around gas/signer errors.
					if ($is_geth || $remote->type === 'Zano') break;
					if (stripos($error,'transaction too large') !== false || stripos($error,'invalid amount') !== false
						|| stripos($error,'insufficient funds') !== false || stripos($error,'transaction creation failed') !== false
					) {
						$coin->payout_max = min((double) $amount, (double) $coin->payout_max);
						$coin->save();
						$amount /= 2;
						continue;
					}
					break;
				}

				$payout = new db_payouts;
				$payout->account_id = $user->id;
				$payout->time = time();
				$payout->amount = bitcoinvaluetoa($amount);
				$payout->fee = 0;
				$payout->tx = $tx;
				$payout->idcoin = $coin->id;
				$payout->save();

				$user->balance -= $amount;
				$user->save();
			}
		}

		debuglog("payment done");
		return;
	}

	$total_to_pay = 0;
	$addresses = array();

	foreach($users as $user)
	{
		$amount = $is_mca ? $mca_amount($user->balance) : round($user->balance, 8);
		if ($is_mca && $amount <= 0) continue;
		$total_to_pay += $amount;
		$addresses[$user->username] = $amount;
		// transaction xxx has too many sigops: 1035 > 1000
		if ($coin->symbol == 'DCR' && count($addresses) > 990) {
			debuglog("payment: more than 990 {$coin->symbol} users to pay, limit to top balances...");
			break;
		}
		// MicroBitcoin doesn't like 8 decimals
		if($coin->symbol == 'MBC') 
		{
			$total_to_pay += round($user->balance, 2);
			$addresses[$user->username] = round($user->balance, 2);
		}
	}

	if(!$total_to_pay)
	{
	//	debuglog("nothing to pay");
		return;
	}

	$coef = 1.0;
	$wallet_balance = floatval(arraySafeVal($info, 'balance', 0));
	if($wallet_balance-$txfee < $total_to_pay && $coin->symbol!='BTC')
	{
		$msg = "$coin->symbol: insufficient funds for payment {$wallet_balance} < $total_to_pay!";
		debuglog($msg);
		send_email_alert('payouts', "$coin->symbol payout problem detected", $msg);

		$coef = 0.5; // so pay half for now...
		$total_to_pay = $total_to_pay * $coef;
		foreach ($addresses as $key => $val) {
			$addresses[$key] = $is_mca ? $mca_amount($val * $coef) : $val * $coef;
			if ($is_mca && !$addresses[$key]) unset($addresses[$key]);
		}
		if (!$addresses) return;
		if ($is_mca) $total_to_pay = array_sum($addresses);
		// still not possible, skip payment
		if ($wallet_balance-$txfee < $total_to_pay)
			return;
	}

	if($coin->symbol=='BTC')
	{
		global $cold_wallet_table;

		$balance = $wallet_balance;
		$stats = getdbosql('db_stats', "1 order by time desc");

		$renter = dboscalar("select sum(balance) from renters");
		$pie = $balance - $total_to_pay - $renter - 1;

		debuglog("pie to split is $pie");
		if($pie>0)
		{
			foreach($cold_wallet_table as $coldwallet=>$percent)
			{
				$coldamount = round($pie * $percent, 8);
				if($coldamount < $min_payout) break;

				debuglog("paying cold wallet $coldwallet $coldamount");

				$addresses[$coldwallet] = $coldamount;
				$total_to_pay += $coldamount;
			}
		}
	}

	debuglog("paying $total_to_pay {$coin->symbol}");

	// NEB uses neb-wallet; broadcast first so a CLI failure cannot debit users.
	$account = $is_mca ? '' : $coin->account;
	$tx = null;
	if ($is_neb) {
		if (!$coin->txmessage)
			$tx = $remote->sendmany($account, $addresses);
		else
			$tx = $remote->sendmany($account, $addresses, 1, YAAMP_SITE_NAME);
		if (!$tx || !is_string($tx)) {
			debuglog("NEB sendmany failed: {$remote->error} ".json_encode($addresses));
			return;
		}
	}

	$payouts = array();
	foreach($users as $user)
	{
		$user = getdbo('db_accounts', $user->id);
		if(!$user) continue;
		if(!isset($addresses[$user->username])) continue;

		$payment_amount = bitcoinvaluetoa($addresses[$user->username]);

		$payout = new db_payouts;
		$payout->account_id = $user->id;
		$payout->time = time();
		$payout->amount = $payment_amount;
		$payout->fee = 0;
		$payout->idcoin = $coin->id;

		if ($payout->save()) {
			$payouts[$payout->id] = $user->id;

			$user->balance = bitcoinvaluetoa(floatval($user->balance) - $payment_amount);
			$user->save();
		}
	}

	// sometimes the wallet take too much time to answer, so use tx field to double check
	set_time_limit(120);

	// default account
	if (!$is_neb) {
		if (!$coin->txmessage)
			$tx = $remote->sendmany($account, $addresses);
		else
			$tx = $remote->sendmany($account, $addresses, 1, YAAMP_SITE_NAME);
	}

	$errmsg = NULL;
	if(!$tx) {
		debuglog("sendmany: unable to send $total_to_pay {$remote->error} ".json_encode($addresses));
		$errmsg = $remote->error;
	}
	else if(!is_string($tx)) {
		debuglog("sendmany: result is not a string tx=".json_encode($tx));
		$errmsg = json_encode($tx);
	}

	// save processed payouts (tx)
	foreach($payouts as $id => $uid) {
		$payout = getdbo('db_payouts', $id);
		if ($payout && $payout->id == $id) {
			$payout->errmsg = $errmsg;
			if (empty($errmsg)) {
				$payout->tx = $tx;
				$payout->completed = 1;
			}
			$payout->save();
		} else {
			debuglog("payout $id for $uid not found!");
		}
	}

	if (!empty($errmsg)) {
		return;
	}

	debuglog("{$coin->symbol} payment done");

	sleep(2);

	// Search for previous payouts not executed (no tx)
	$addresses = array(); $payouts = array();
	$mailmsg = ''; $mailwarn = '';
	foreach($users as $user)
	{
		$amount_failed = 0.0;
		$failed = getdbolist('db_payouts', "account_id=:uid AND IFNULL(tx,'') = '' ORDER BY time", array(':uid'=>$user->id));
		if (!empty($failed)) {
			if ($coin->symbol == 'CHC' || $is_mca) {
				// tx made but payment rpc timed out
				foreach ($failed as $payout) $amount_failed += floatval($payout->amount);
				$notice = "payment: Found buggy payout without tx for {$user->username}!! $amount_failed {$coin->symbol}";
				debuglog($notice);
				$mailwarn .= "$notice\r\n";
				continue;
			}
			foreach ($failed as $payout) {
				$amount_failed += floatval($payout->amount);
				$payout->delete();
			}
			if ($amount_failed > 0.0) {
				debuglog("Found failed payment(s) for {$user->username}, $amount_failed {$coin->symbol}!");
				if ($coin->rpcencoding == 'DCR') {
					$data = $remote->validateaddress($user->username);
					if (!$data['isvalid']) {
						debuglog("Found bad address {$user->username}!! ($amount_failed {$coin->symbol})");
						$user->is_locked = 1;
						$user->save();
						continue;
					}
				}
				$payout = new db_payouts;
				$payout->account_id = $user->id;
				$payout->time = time();
				$payout->amount = $amount_failed;
				$payout->fee = 0;
				$payout->idcoin = $coin->id;
				if ($payout->save() && $amount_failed > $min_payout) {
					$payouts[$payout->id] = $user->id;
					$addresses[$user->username] = $amount_failed;
					$mailmsg .= "{$amount_failed} {$coin->symbol} to {$user->username} - user id {$user->id}\n";
				}
			}
		}
	}

	if (!empty($mailwarn)) {
		send_email_alert('payouts', "{$coin->symbol} payout tx problems to check",
			"$mailwarn\r\nCheck your wallet recent transactions to know if the payment was made, the RPC call timed out."
		);
	}

	// redo failed payouts
	if (!empty($addresses))
	{
		if ($is_geth || $remote->type === 'Zano') {
			// Raw transactions cannot be retried as a batch; a broadcast that
			// timed out may already be on chain. Require manual verification.
			debuglog("GETH: failed payouts for {$coin->symbol} require manual review, skipping sendmany retry");
		} else {
			if (!$coin->txmessage)
				$tx = $remote->sendmany($account, $addresses);
			else
				$tx = $remote->sendmany($account, $addresses, 1, YAAMP_SITE_NAME." retry");

			if(empty($tx)) {
				debuglog($remote->error);

				foreach ($payouts as $id => $uid) {
					$payout = getdbo('db_payouts', $id);
					if ($payout && $payout->id == $id) {
						$payout->errmsg = $remote->error;
						$payout->save();
					}
				}

				send_email_alert('payouts', "{$coin->symbol} payout problems detected\n {$remote->error}", $mailmsg);

			} else {

				foreach ($payouts as $id => $uid) {
					$payout = getdbo('db_payouts', $id);
					if ($payout && $payout->id == $id) {
						$payout->tx = $tx;
						$payout->save();
					} else {
						debuglog("payout retry $id for $uid not found!");
					}
				}

				$mailmsg .= "\ntxid $tx\n";
				send_email_alert('payouts', "{$coin->symbol} payout problems resolved", $mailmsg);
			}
		}
	}

}


