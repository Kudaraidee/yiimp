#!/usr/bin/env python3
"""Publish established Zano P2P socket addresses without daemon/wallet changes."""
import argparse
import ipaddress
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time


def endpoint(value, ipv6=False):
    address, port = value.split(':')
    data = bytes.fromhex(address)
    # Linux procfs prints each address word in native byte order.
    data = b''.join(int.from_bytes(data[i:i + 4], 'big').to_bytes(4, sys.byteorder)
                    for i in range(0, len(data), 4))
    ip = ipaddress.ip_address(data)
    if isinstance(ip, ipaddress.IPv6Address) and ip.ipv4_mapped:
        ip = ip.ipv4_mapped
    return str(ip), int(port, 16)


def connections(rows, owned_inodes, rpc_port, p2p_port, ipv6=False):
    peers = []
    for row in rows:
        fields = row.split()
        if len(fields) < 10 or fields[9] not in owned_inodes or fields[3] != '01':
            continue
        local_ip, local_port = endpoint(fields[1], ipv6)
        remote_ip, remote_port = endpoint(fields[2], ipv6)
        if local_port == rpc_port or not remote_port or ipaddress.ip_address(remote_ip).is_unspecified:
            continue
        address = f'[{remote_ip}]:{remote_port}' if ':' in remote_ip else f'{remote_ip}:{remote_port}'
        peers.append({'addr': address, 'inbound': local_port == p2p_port})
    return peers


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--service', default='yiimp-zano-node.service')
    parser.add_argument('--rpc-host', choices=['127.0.0.1', '::1', 'localhost'], default='127.0.0.1')
    parser.add_argument('--rpc-port', type=int, required=True)
    parser.add_argument('--p2p-port', type=int, required=True)
    parser.add_argument('--output', type=Path, required=True)
    args = parser.parse_args()
    if not (0 < args.rpc_port < 65536 and 0 < args.p2p_port < 65536) or args.rpc_port == args.p2p_port:
        parser.error('RPC and P2P ports must be distinct valid ports')
    def service_pid():
        return int(subprocess.check_output(['systemctl', '--user', 'show', args.service,
                                           '-p', 'MainPID', '--value'], text=True, timeout=5).strip())
    pid = service_pid()
    if pid <= 1:
        raise RuntimeError('Zano service is not running')
    proc = Path('/proc') / str(pid)
    if Path(os.readlink(proc / 'exe')).name != 'zanod':
        raise RuntimeError('Service process is not zanod')
    def start_ticks():
        return (proc / 'stat').read_text().rsplit(')', 1)[1].split()[19]
    identity = start_ticks()
    inodes = set()
    for fd in (proc / 'fd').iterdir():
        try:
            target = os.readlink(fd)
        except FileNotFoundError:
            continue  # socket closed while listing
        if target.startswith('socket:['):
            inodes.add(target[8:-1])
    peers = []
    rpc_listener = False
    for name in ['tcp', 'tcp6']:
        table = proc / 'net' / name
        if not table.exists():
            continue
        rows = table.read_text().splitlines()[1:]
        for row in rows:
            fields = row.split()
            if len(fields) >= 10 and fields[9] in inodes and fields[3] == '0A':
                if endpoint(fields[1], name == 'tcp6')[1] == args.rpc_port:
                    rpc_listener = True
        peers.extend(connections(rows, inodes, args.rpc_port, args.p2p_port, name == 'tcp6'))
    if not rpc_listener or service_pid() != pid or start_ticks() != identity:
        raise RuntimeError('Zano process changed or RPC port does not match')
    if len(peers) > 1024:
        raise RuntimeError('Unexpected peer count')
    snapshot = {'generated_at': time.time(), 'rpc_host': args.rpc_host, 'rpc_port': args.rpc_port,
                'pid': pid, 'process_start_ticks': identity, 'peers': sorted(peers, key=lambda p: p['addr'])}
    temporary = None
    try:
        with tempfile.NamedTemporaryFile(mode='w', dir=args.output.parent, prefix='.zano-peers-', delete=False) as out:
            temporary = out.name
            json.dump(snapshot, out)
            out.write('\n')
            out.flush()
            os.fsync(out.fileno())
            os.fchmod(out.fileno(), 0o644)
        os.replace(temporary, args.output)
    finally:
        if temporary and os.path.exists(temporary):
            os.unlink(temporary)


if __name__ == '__main__':
    try:
        main()
    except (OSError, ValueError, RuntimeError, subprocess.SubprocessError) as error:
        print(f'Zano peer snapshot: {error}', file=sys.stderr)
        sys.exit(1)
