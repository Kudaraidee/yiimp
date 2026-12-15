# NEB `nebhash` pool support

This directory adds a `neb-pool/1` stratum listener for NEB mainnet,
including the combined-ticket upgrade at block 30420 and node-supplied
block targets for the NEB 1.2.0 upgrade at block 41940.

## Files

- `blake3_shared.c/.h` — one-shot BLAKE3 wrapper over the canonical
  `stratum/third_party/blake3/` implementation shared with xelisv2.
- `chacha8.c/.h`, `nebhash2.c/.h`, `shares.c/.h` — verbatim C reference PoW
  engine from the NEB node (Apache-2.0, see `LICENSE`).
- `work.cpp/.h` — work-service TCP client, template/job builder, submit
  verification, reference k-window vardiff and chain-share forwarding.
- `tests/test_neb_pool1.py` — protocol smoke test (subscribe/authorize/notify,
  multi-login, NEB error shapes). It does not mine a share.

## Runtime requirements

- NEB node v1.2.0 or later before block 41940, with work service on
  `127.0.0.1:3441` and JSON-RPC on `127.0.0.1:8432`.
- Pinned dataset `/home/codex/lrs-nodes/neb-node/neb-datasets.bin`
  (`NMDS||LE32(2)||NMD2 arch=1 N=13404||NMD2 arch=1 N=7089`). Slot is
  `height mod 2` before block 30420. From that height, every attempt covers
  both models. The dataset file stays unchanged.
- Stratum config `/home/codex/yiimp-runtime/config/stratum/nebhash.conf`
  (port `3645`, TLS-only port `4645` intentionally commented).
- SQL migration `sql/2026-11-23-add_algo_nebhash.sql` (algo id `60`, coin id
  `13`). Expire web memcache keys after applying it.

## Protocol notes

- Subscribe result is an object: `session`, `extranonce1`,
  `extranonce2_size`, `chain_id`, `dataset_hash`. `extranonce1` is 4 bytes and
  `extranonce2_size` comes from the current node job.
- Every subscribe must send `"neb-pool/1"` as parameter 2. The generic
  notify-id reconnect path is skipped for this protocol.
- Every job push sends `mining.set_target` (exact 256-bit little-endian target
  bytes), `mining.set_model` when the model changes, then `mining.notify`.
  There is no generic `mining.set_difficulty` or default Yiimp difficulty 16.
- `mining.submit` has five parameters:
  `[login, job_id, extranonce2, time, nonce]`. A session may authorize up to
  eight `neb1` logins; shares and solo mode are attributed per login.
- Chain shares are sent to the node with JSON-RPC `submitshares`. P2P share
  forwarding is intentionally not used. Block credit is applied only after
  the node returns an accepted two-byte `Result` frame.
- V1 model frames are not supported. The loader accepts only `NMD2` /
  `neb2_model` datasets.
- All Model frames since the preceding Job belong to that job, in logical
  slot order. One frame selects the legacy ticket; multiple frames select
  `BLAKE3(digest_0 || ... || digest_K-1 || key)`. Logical slot `s` takes its
  samples from bytes `64*s..64*s+63` of `ChaCha8(key)`; a legacy job always
  takes bytes `0..63`, including jobs on TESS.
- Combined `mining.notify` jobs send `slots` and `weights_hashes` arrays in
  place of `slot` and `weights_hash`. Every required model is sent before
  the notification. Templates retain the complete model snapshot for late
  submits. The node's coinbase prefix, including its parent-state commitment,
  is used unchanged.
- Upgrade miners before block 30420: official CPU/GPU miners 1.1.0, or a
  third-party release explicitly supporting that height. Attempt rates drop
  because each attempt evaluates both models; reward and block time stay the
  same. No pool difficulty or hashrate scaling change is required.

The upstream rules and reference code are pinned to
[`v1.1.0`](https://github.com/SilasEigen/neb/blob/v1.1.0/spec/combined-ticket.md).
The same frame-driven activation works on testnet3 at block 200.
- Password tokens `d=` and `sd=` select the session target before the first
  job. An integer `1..48` keeps the reference pool's `k` shift
  (`target = share_target << k`). Any other positive number is the miner's
  display difficulty (`d=0.1` means `10^9` expected hashes); it is clamped so
  the pool target is never harder than the node's `share_target`. `d=` pins
  the value, `sd=` only seeds it and leaves vardiff active, and `d=` wins if
  both are present. Invalid tokens are ignored.

## Network upgrade at block 41940

Update the node to [NEB 1.2.0](https://github.com/SilasEigen/neb/releases/tag/v1.2.0)
before this height. Verify the signed `SHA256SUMS` and archive signature against
the release key fingerprint `EBF3A9A037BCD12104642A30D7FC52419E25BBC4`, then stop
the node, back up its binaries and data directory, replace the binary and restart.
The existing mainnet dataset and configuration are retained.

Late-block easing changes the job's block target and time window. The pool reads
`target`, `share_target`, `time_window` and `expiry` from the node's work frame,
forwards them to miners, and compares block candidates with that job's `target`.
It does not derive the candidate threshold from `bits`. Existing miners that
support the combined-ticket upgrade keep working; no miner update is required
for block 41940.

The new 63-character key-lock addresses are opt-in and require `neb-wallet`
1.2.0 to pay them. This pool's stratum login validator currently accepts the
existing 62-character addresses; new key-lock payout logins are not enabled by
replacing the node binary alone.

## Smoke test

Offline consensus and protocol regression checks (also included in `make check`):

```sh
make -C stratum/tests check-neb
```

These replay all 16 combined-ticket vectors from upstream's Python oracle,
check both model states and legacy odd-height tickets, and exercise frame
grouping, activation notifications, retained jobs and the coinbase commitment.

With the node replay complete and the stratum unit running:

```sh
python3 stratum/protocol/nebhash/tests/test_neb_pool1.py --host 127.0.0.1 --port 3645
```
