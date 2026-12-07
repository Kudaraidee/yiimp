"""Offline socket ownership, state, RPC exclusion and address decoding checks."""
import importlib.util
from pathlib import Path
import sys
import unittest

sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location('snapshot', Path(__file__).parents[2] / 'bin/zano-peer-snapshot.py')
snapshot = importlib.util.module_from_spec(spec)
spec.loader.exec_module(snapshot)


def address(hex_bytes):
    raw = bytes.fromhex(hex_bytes)
    return ''.join(f'{int.from_bytes(raw[i:i+4], sys.byteorder):08X}' for i in range(0, len(raw), 4))


def row(local, remote, state='01', inode='123'):
    return f'0: {local} {remote} {state} 0:0 00:0 0 1001 0 {inode}'


class SocketTests(unittest.TestCase):
    def test_ownership_state_and_rpc_exclusion(self):
        loop = address('7f000001')
        peer = address('01020304')
        rows = [row(f'{loop}:C000', f'{peer}:2B71'),
                row(f'{loop}:5281', f'{peer}:CAFE'),  # P2P inbound, port 21121
                row(f'{loop}:52DB', f'{loop}:CAFE'),  # daemon RPC accepted connection
                row(f'{loop}:C001', f'{peer}:2B71', inode='999'),
                row(f'{loop}:C002', f'{peer}:2B71', state='02'),
                row(f'{loop}:5281', '00000000:0000', state='0A')]
        self.assertEqual(snapshot.connections(rows, {'123'}, 21211, 21121), [
            {'addr': '1.2.3.4:11121', 'inbound': False},
            {'addr': '1.2.3.4:51966', 'inbound': True}])

    def test_ipv6_and_mapped_ipv4(self):
        loop = address('00000000000000000000000000000001')
        peer = address('20010db8000000000000000000000001')
        mapped = address('00000000000000000000ffff01020304')
        self.assertEqual(snapshot.endpoint(f'{mapped}:2B71', True), ('1.2.3.4', 11121))
        self.assertEqual(snapshot.connections([row(f'{loop}:C000', f'{peer}:2B71')], {'123'}, 21211, 21121, True),
                         [{'addr': '[2001:db8::1]:11121', 'inbound': False}])


if __name__ == '__main__':
    unittest.main()
