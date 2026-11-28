# GETH / Parallax payouts

GETH-family coins (`rpcencoding=GETH` or `NIRO`) have no Bitcoin-style
`sendmany`/`sendtoaddress` RPC and mining nodes normally expose no unlocked
account. Yiimp therefore signs each payout locally and broadcasts a raw
transaction.

## Flow

1. `PaymentService::payCoin()` / `BackendCoinPayments()` force the per-user
   `sendtoaddress` path for GETH coins.
2. `WalletRPC::gethSendToAddress()` reads `eth_chainId`, `eth_gasPrice`,
   `eth_getTransactionCount` and the configured pool address.
3. `gethethsig` decrypts the Ethereum V3 keystore with the password file,
   signs a legacy EIP-155 transfer and prints the RLP transaction. It never
   prints the private key.
4. `eth_sendRawTransaction` broadcasts it. Only after a 32-byte txid is
   returned does the payout row get created and the user balance debited.

A missing signer, wrong password, invalid address or failed broadcast stops
the payout **before** any balance is debited. Failed payouts are never retried
as a batch because a timed-out raw transaction may already be on chain.

## Configuration

Defaults are resolved relative to the running tree, so the same code works in
`yiimp/` and `yiimp-runtime/`. These defines can override them in
`serverconfig.php`:

| Define | Purpose | Default |
|---|---|---|
| `YIIMP_GETH_SIGNER_BIN` | signer binary | `<tree>/bin/gethethsig` |
| `YIIMP_GETH_KEYSTORE_DIR` | directory scanned for `UTC*` files | `/home/codex/yiimp-runtime/config/larissa-wallet/keystore` |
| `YIIMP_GETH_KEYSTORE_FILE` | explicit keystore file (optional) | auto-discovery |
| `YIIMP_GETH_PASSWORD_FILE` | keystore password file | `/home/codex/yiimp-runtime/config/larissa-wallet/password.txt` |
| `YIIMP_GETH_GAS_LIMIT` | gas limit for a native transfer | `21000` |
| `YIIMP_GETH_GAS_PRICE` | fixed wei gas price (optional) | `eth_gasPrice()` |

Build the signer after changing `bin/gethethsig.cpp`:

```sh
./bin/build-gethethsig.sh
```

## Safety check (no broadcast)

```sh
KS=$(echo /home/codex/yiimp-runtime/config/larissa-wallet/keystore/UTC*)
bin/gethethsig --keystore "$KS" \
  --password-file /home/codex/yiimp-runtime/config/larissa-wallet/password.txt \
  --expected-address 0x084aA43e293a9945AEEA0E1C038766dd26A4329a \
  --to 0x72b546804152cdcd3756c694722b27d3cc4eefc3 \
  --value-wei 49750000000000000000 --nonce 0 \
  --gas-price 1000000000 --gas-limit 21000 --chain-id 2102
```

The output is a signed raw transaction; it is **not** sent to the node. Only
the payout cron path calls `eth_sendRawTransaction`.
