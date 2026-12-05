#!/usr/bin/env python3
"""Offline signer integration. Uses public test key 1, never a real wallet or RPC.
Run: python3 yiimp2/tests/keystore_signer_test.py /path/to/compiled/gethethsig
Requires Python cryptography, OpenSSL-backed encryption/signature verification.
"""
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
from cryptography.hazmat.primitives import hashes
from cryptography.hazmat.primitives.asymmetric import ec, utils
from cryptography.hazmat.primitives.ciphers import Cipher, algorithms, modes
from cryptography.hazmat.primitives.ciphers.aead import AESGCM

# Independent Keccak-256 (Ethereum padding, not SHA3-256).
MASK = (1 << 64) - 1
RC = [0x1,0x8082,0x800000000000808a,0x8000000080008000,0x808b,0x80000001,
      0x8000000080008081,0x8000000000008009,0x8a,0x88,0x80008009,0x8000000a,
      0x8000808b,0x800000000000008b,0x8000000000008089,0x8000000000008003,
      0x8000000000008002,0x8000000000000080,0x800a,0x800000008000000a,
      0x8000000080008081,0x8000000000008080,0x80000001,0x8000000080008008]
ROT = [[0,36,3,41,18],[1,44,10,45,2],[62,6,43,15,61],[28,55,25,21,56],[27,20,39,8,14]]
def rol(x,n): return ((x << n) | (x >> (64-n))) & MASK if n else x

def keccak(data):
    a=[[0]*5 for _ in range(5)]
    buf=bytearray(data)+b'\x01'
    buf.extend(b'\0'*((-len(buf))%136)); buf[-1]^=128
    for off in range(0,len(buf),136):
        for i in range(17): a[i%5][i//5]^=int.from_bytes(buf[off+8*i:off+8*i+8],'little')
        for rc in RC:
            c=[a[x][0]^a[x][1]^a[x][2]^a[x][3]^a[x][4] for x in range(5)]
            d=[c[(x-1)%5]^rol(c[(x+1)%5],1) for x in range(5)]
            b=[[0]*5 for _ in range(5)]
            for x in range(5):
                for y in range(5): b[y][(2*x+3*y)%5]=rol(a[x][y]^d[x],ROT[x][y])
            for x in range(5):
                for y in range(5): a[x][y]=(b[x][y]^((~b[(x+1)%5][y])&b[(x+2)%5][y]))&MASK
            a[0][0]^=rc
    return b''.join(a[i%5][i//5].to_bytes(8,'little') for i in range(4))

def rlp(value):
    if isinstance(value,int): value=value.to_bytes((value.bit_length()+7)//8,'big')
    if isinstance(value,list): raw=b''.join(rlp(x) for x in value); base=192
    else:
        raw=value; base=128
        if len(raw)==1 and raw[0]<128:return raw
    if len(raw)<56:return bytes([base+len(raw)])+raw
    length=len(raw).to_bytes((len(raw).bit_length()+7)//8,'big')
    return bytes([base+55+len(length)])+length+raw

def decode(data):
    prefix=data[0]
    if prefix<128:return bytes([prefix]),data[1:]
    if prefix<184:n=prefix-128;start=1;is_list=False
    elif prefix<192:width=prefix-183;n=int.from_bytes(data[1:1+width],'big');start=1+width;is_list=False
    elif prefix<248:n=prefix-192;start=1;is_list=True
    else:width=prefix-247;n=int.from_bytes(data[1:1+width],'big');start=1+width;is_list=True
    raw=data[start:start+n]
    assert len(raw)==n
    result=[]
    if is_list:
        while raw:item,raw=decode(raw);result.append(item)
    else:result=raw
    return result,data[start+n:]

checks=0
def check(value,message):
    global checks
    checks+=1
    if not value: raise AssertionError(message)

binary=str(Path(sys.argv[1]).resolve())
key=(1).to_bytes(32,'big');password=b'yiimp-test-only'
address='0x7e5f4552091a69125d5dfcb7b8c2659029395bdf'
pub=ec.derive_private_key(1,ec.SECP256K1()).public_key()
check(keccak(b'').hex()=='c5d2460186f7233c927e7db2dcc703c0e500b653ca82273b7bfad8045d85a470','Keccak known vector')
with tempfile.TemporaryDirectory(prefix='yiimp-offline-signer-') as tmp:
    root=Path(tmp);os.chmod(root,0o700)
    store=root/'keystore.json';passfile=root/'password';passfile.write_bytes(password+b'\n');os.chmod(passfile,0o600)
    salt=bytes(range(16));iv=bytes(range(12));iterations=250000
    derived=hashlib.pbkdf2_hmac('sha256',password,salt,iterations,32)
    encrypted=AESGCM(derived).encrypt(iv,key,None)
    custom={'version':1,'kdf':'pbkdf2-sha256','iterations':iterations,'cipher':'aes-256-gcm','salt':salt.hex(),
            'iv':iv.hex(),'tag':encrypted[-16:].hex(),'ciphertext':encrypted[:-16].hex(),'address':address}
    dk=hashlib.scrypt(password,salt=salt,n=16384,r=8,p=1,dklen=32)
    ctriv=bytes(range(16));enc=Cipher(algorithms.AES(dk[:16]),modes.CTR(ctriv)).encryptor();ct=enc.update(key)+enc.finalize()
    v3={'version':3,'address':address[2:],'crypto':{'cipher':'aes-128-ctr','ciphertext':ct.hex(),
        'cipherparams':{'iv':ctriv.hex()},'kdf':'scrypt','kdfparams':{'dklen':32,'n':16384,'r':8,'p':1,'salt':salt.hex()},
        'mac':keccak(dk[16:]+ct).hex()}}
    base=[binary,'--keystore',str(store),'--password-file',str(passfile),'--expected-address',address]
    contract='55d398326f99059ff775485246999027b3197955'
    calldata='a9059cbb'+'2'.rjust(64,'0')+hex(46078420000000000)[2:].rjust(64,'0')
    args=['--to','0x'+contract,'--value-wei','0','--nonce','0','--gas-price','50000000','--gas-limit','65000','--chain-id','56']
    def write(value):store.write_text(json.dumps(value));os.chmod(store,0o600)
    def call(extra):return subprocess.run(base+extra,capture_output=True,text=True,timeout=10)
    for name,wallet in [('opencode-v1',custom),('ethereum-v3',v3)]:
        write(wallet)
        check(call(['--check-only']).stdout.strip()==address,name+' derives expected sender')
        for data in ['',calldata]:
            result=call(args+['--data','0x'+data,'--json'])
            check(result.returncode==0,name+' signs without network')
            signed=json.loads(result.stdout);raw=bytes.fromhex(signed['raw_transaction'][2:]);fields,tail=decode(raw)
            check(tail==b'' and len(fields)==9,'One complete legacy transaction')
            check(rlp(fields)==raw,'Canonical RLP')
            check([int.from_bytes(fields[i],'big') for i in (0,1,2,4)]==[0,50000000,65000,0],'Exact nonce, gas, zero BNB value')
            check(fields[3].hex()==contract and fields[5].hex()==data,'Exact contract and ERC20 calldata')
            v,r,s=[int.from_bytes(fields[i],'big') for i in (6,7,8)]
            check(v in (147,148),'EIP155 binds chain 56')
            check(all(not fields[i].startswith(b'\0') for i in (6,7,8)),'Minimal signature integers')
            check(s<=0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141//2,'Low-s signature')
            digest=keccak(rlp(fields[:6]+[56,0,0]))
            pub.verify(utils.encode_dss_signature(r,s),digest,ec.ECDSA(utils.Prehashed(hashes.SHA256())))
            check(True,'OpenSSL independently verifies signature')
            check(signed['tx_hash']=='0x'+keccak(raw).hex(),'Hash matches signed bytes')
            check(signed['address']==address,'Expected address only, no private key in output')
        # Existing native payout callers omit --data and --json; preserve that contract.
        native=call(args)
        check(native.returncode==0 and native.stdout.startswith('0x'),'Legacy CLI compatibility')
        passfile.write_bytes(b'incorrect\n');check(call(args).returncode!=0,'Wrong password rejected');passfile.write_bytes(password+b'\n')
    write(custom)
    mismatch=subprocess.run(base+['--expected-address','0x'+'1'*40,'--check-only'],capture_output=True,text=True)
    check(mismatch.returncode!=0,'Derived address must match configured central address')
    for field,value in [('tag','00'*16),('ciphertext','00'*33),('iv','00'*16),('iterations',1)]:
        bad=dict(custom);bad[field]=value;write(bad);check(call(args).returncode!=0,'Reject malformed/authentication-failed '+field)
    write(custom)
    for flags in [['--data','0xabc'],['--nonce','-1'],['--value-wei','1e18'],['--gas-limit','9'*79]]:
        check(call(args+flags).returncode!=0,'Reject malformed signing arguments')
    fixture=os.environ.get('CENTRAL_SIGNER_FIXTURE_DIR')
    if fixture:
        # Export ONLY this known test key fixture for PHP adapter tests.
        target=Path(fixture);target.mkdir(mode=0o700,parents=True,exist_ok=True);os.chmod(target,0o700)
        (target/'keystore.json').write_text(json.dumps(custom));os.chmod(target/'keystore.json',0o600)
        (target/'password').write_bytes(password+b'\n');os.chmod(target/'password',0o600)
print(f'OK: {checks} offline keystore signer checks (public test key only)')
