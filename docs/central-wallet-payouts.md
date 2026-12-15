# Central wallet USDT payouts

The admin page `/admin/central_wallet` uses one payout journal for manual and
automatic BEP-20 transfers. Browser signing and server keystore signing remain
available for manual payouts. Automatic sending requires the server signer.

Apply the existing central-wallet journal/signing migrations, followed by
`sql/2026-12-15-central-wallet-automation.sql`. The new policy installs **off**.
Install `config/systemd/yiimp-central-payout.service` and its timer alongside the
existing receipt reconciliation timer. Restarting either timer does not enable
automatic sending: the saved policy controls that separately.

The page offers three modes:

- **Off:** manual payouts only.
- **Prepare for approval:** reserve the next eligible payout for admin review;
  no signing or broadcast occurs automatically.
- **Send automatically:** prepare, sign and submit eligible payments serially.

The worker checks every minute. Each miner must meet the largest of the saved
minimum, their personal threshold and the USDT coin minimum. Only available
ledger balances qualify; immature or uncredited mining earnings do not.
The interval is the minimum time since that miner's last completed USDT payout,
not a delay between individual miners in the queue. Oldest-paid accounts are
considered first, then account ID. The queue preview displays up to 200 accounts.

Manual entries reserve the sender and are never taken over by automation.
An unresolved entry blocks the next payout. Signed bytes and the transaction
hash are committed before any broadcast; retries reuse them. A submitted entry
waits for 12 verified chain confirmations before the existing atomic ledger
settlement records a payout and deducts the miner balance. Errors or unknown
submission results never release a signed reservation automatically.
A miner whose latest automatic transfer failed on chain is excluded from new
automatic attempts until an administrator reviews and starts a new manual entry.

Turning automation off stops new automated submissions. Already submitted
transactions continue through receipt verification; a signed entry retained
before submission can be reviewed from the manual controls. A policy version
check prevents an older admin tab from overwriting newer settings.

Read-only queue preview:

```sh
php yii central-wallet/run
```

The timer explicitly calls `central-wallet/run --execute=1`. Do not use that
option during a read-only check. The older `central-wallet/reconcile` command
only verifies existing hashes and settles verified receipts; it never broadcasts.

`yiimp2/tests/central_payout_service_test.php` and
`yiimp2/tests/central_payout_automation_test.php` require separate empty disposable
`yiimp_central_test_*` databases. Both inject fake signers/RPC/broadcasters and
must never be pointed at the production ledger or actual keystore.

## Several recipients in one transaction

Apply `sql/2026-12-15-central-wallet-batches.sql` after the automation migration.
It adds an opt-in batch rail and defaults it to **disabled**, with no contract
configured. Existing automation settings and single-recipient entries are
preserved. Install `contracts/HashsmithUSDTBatch.sol` and its public JSON artifact
at the repository/runtime root alongside the PHP services.

`HashsmithUSDTBatch` is restricted to BSC chain 56, the standard BSC USDT token,
and one immutable central-wallet sender. It transfers USDT directly from that
wallet to each recipient; it does not hold payouts. A group has 2–50 distinct
recipients. The contract rejects duplicate batch references and reverts the
entire transaction if any transfer fails. There is no administrator, upgrade
function or alternative token/recipient authority.

Before use, separately review and deploy the contract with the central-wallet
address as its constructor argument. Then approve a **bounded** USDT allowance
to that verified contract. Deployment and approval are separate setup
transactions; subsequent groups each use one transaction hash. Neither the
admin page nor the timer deploys a contract or grants an allowance. A depleted
allowance pauses preparation until a new allowance is explicitly approved.

Enter the deployed address in the admin page. Saving verifies exact deployed
bytecode (including the immutable sender), token, chain and allowance. Select
2–50 accounts to prepare a manual group, then review every recipient, individual
amount, total and fee before confirming. Automatic grouping has its own switch
and group size and follows the existing minimum/interval policy; a single
eligible account uses the original single-transfer flow.

Each group reserves all its accounts and one sender nonce. Its immutable
manifest, exact signed bytes and one hash are saved before broadcast. Receipt
verification requires every USDT Transfer to match, plus 12 canonical chain
confirmations. All recipient ledger deductions and payout rows commit together,
with the same hash on each row. A changed account or failed database write
deducts none of the group. Unknown send results retain reservations and retries
reuse the saved bytes. Existing single payouts retain their original signing,
size limits and reconciliation path.

Rebuild the public artifact with a verified Solidity 0.8.x compiler (the checked
artifact uses 0.8.39, optimizer 200, Paris EVM):

```sh
python3 bin/build-usdt-batch.py --solc /path/to/verified/solc
python3 -m venv /tmp/hashsmith-contract-test
/tmp/hashsmith-contract-test/bin/pip install -r contracts/tests/requirements.txt
/tmp/hashsmith-contract-test/bin/python contracts/tests/test_batch_contract.py --solc /path/to/verified/solc
php yiimp2/tests/bsc_batch_rpc_test.php
```

`yiimp2/tests/central_batch_payout_test.php` also requires a disposable
`yiimp_central_test_*` database and fake adapters. Contract tests use an isolated
EVM with a mock token; signer tests accept only a known public test-key fixture.
These tests do not deploy, approve or transfer anything on BSC.
