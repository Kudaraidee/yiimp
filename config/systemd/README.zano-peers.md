# Zano admin peer addresses

The current Zano daemon has no JSON RPC method for connected peer addresses.
`bin/zano-peer-snapshot.py` reads the running systemd user service's socket
inodes and `/proc/PID/net/tcp{,6}`. It publishes only established sockets owned
by `zanod`, excluding accepted RPC connections. It does not query a wallet,
modify the daemon, restart it, or connect to peers. A TCP socket can briefly
precede the P2P handshake, so its count may momentarily differ from getinfo.

Install the helper under the runtime `bin/` directory and the matching service
and timer in the node owner's systemd user directory. Adjust ports and paths
to the deployed node. The helper must run as the node owner so it can inspect
its file descriptors; do not grant the web server sudo or procfs access.
The output parent directory must exist and be readable/traversable by PHP.
Snapshots are written atomically with mode 0644; they contain socket addresses
and process metadata only.

Configure the web application with:

```php
define('YIIMP_ZANO_PEERS_FILE', '/home/codex/yiimp-runtime/run/zano-peers.json');
```

`YAAMP_ZANO_PEERS_FILE` and environment `YIIMP_ZANO_PEERS_FILE` are supported
by the shared adapter too. Enable `yiimp-zano-peers.timer` with systemctl
--user. The timer refreshes every ten seconds; the adapter rejects snapshots
older than 45 seconds, future snapshots, and mismatched RPC endpoints. This
feature is only for a Zano daemon on the same host; remote daemons require a
separate source of peer data. A single configured snapshot serves one endpoint.

Admin peers displays addresses/direction. Unsupported metrics remain unknown;
Bitcoin addnode/remove controls and config suggestions are hidden for Zano.
Public explorer behavior is unchanged. No wallet credentials are included.

Offline validation:

```sh
python3 yiimp2/tests/zano_peer_snapshot_test.py
php yiimp2/tests/zano_rpc_test.php
```
