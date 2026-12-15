#!/usr/bin/env python3
"""In-memory EVM and public test keys only. Never accepts an RPC URL or keystore."""
import argparse
import json
import pathlib
import subprocess
from eth_tester import EthereumTester, PyEVMBackend
from eth_utils import to_canonical_address
from web3 import Web3, EthereumTesterProvider

p = argparse.ArgumentParser()
p.add_argument('--solc', required=True)
p.add_argument('--fixture-output')
args = p.parse_args()
root = pathlib.Path(__file__).resolve().parents[2]
artifact = json.loads((root/'contracts/HashsmithUSDTBatch.json').read_text())
mock_source = (root/'contracts/tests/MockBatchUSDT.sol').read_text()
request = {'language':'Solidity','sources':{'Mock.sol':{'content':mock_source}},'settings':{
    'optimizer':{'enabled':True,'runs':200},'evmVersion':'paris',
    'outputSelection':{'*':{'*':['abi','evm.deployedBytecode.object']}}}}
compiled = json.loads(subprocess.check_output([args.solc,'--standard-json'],input=json.dumps(request),text=True))
assert not [e for e in compiled.get('errors',[]) if e['severity']=='error'],compiled.get('errors')
mock = compiled['contracts']['Mock.sol']['MockBatchUSDT']
token_address = Web3.to_checksum_address('0x55d398326f99059ff775485246999027b3197955')
state = PyEVMBackend.generate_genesis_state()
state[to_canonical_address(token_address)] = {'balance':0,'nonce':1,'code':bytes.fromhex(mock['evm']['deployedBytecode']['object']),'storage':{}}
backend = PyEVMBackend(genesis_state=state); backend.chain.chain_id=56
tester = EthereumTester(backend=backend); w3=Web3(EthereumTesterProvider(tester))
sender,one,two,attacker = w3.eth.accounts[:4]
token=w3.eth.contract(address=token_address,abi=mock['abi'])
factory=w3.eth.contract(abi=artifact['abi'],bytecode='0x'+artifact['bytecode'])
def receipt(tx): return w3.eth.wait_for_transaction_receipt(tx)
receipt(token.functions.mint(sender,10_000*10**18).transact({'from':sender}))
deployment=receipt(factory.constructor(sender).transact({'from':sender}))
batch=w3.eth.contract(address=deployment.contractAddress,abi=artifact['abi'])
checks=0
def check(ok,message):
    global checks
    assert ok,message
    checks+=1
def failure(call,who=sender):
    r=receipt(call.transact({'from':who,'gas':8_000_000}))
    check(r.status==0,'Invalid batch must revert')
    return r
reference=bytes.fromhex('11'*32); amounts=[125*10**16,25*10**17]
receipt(token.functions.approve(batch.address,1000*10**18).transact({'from':sender}))
good=receipt(batch.functions.executeBatch(reference,[one,two],amounts).transact({'from':sender}))
check(good.status==1,'Two-recipient batch succeeds')
logs=[l for l in good.logs if l.address.lower()==token_address.lower()]
check(len(logs)==2 and all(l.transactionHash==good.transactionHash for l in logs),'Two transfers share exactly one transaction hash')
check(token.functions.balanceOf(one).call()==amounts[0] and token.functions.balanceOf(two).call()==amounts[1],'Both wallets receive exact amounts')
check(token.functions.balanceOf(batch.address).call()==0,'Contract never holds payout tokens')
check(batch.functions.paidBatches(reference).call(),'Paid reference recorded on chain')
failure(batch.functions.executeBatch(reference,[one,two],amounts))
check(token.functions.balanceOf(one).call()==amounts[0],'Reference replay does not pay again')
failure(batch.functions.executeBatch(bytes.fromhex('22'*32),[one,two],amounts),attacker)
for recipients,values in [([],[]),([one,two],[1]),([one,one],[1,1]),([sender,two],[1,1]),
                           ([batch.address,two],[1,1]),(['0x'+'0'*40,two],[1,1]),([one,two],[0,1])]:
    failure(batch.functions.executeBatch(bytes.fromhex('33'*32),recipients,values))
failure(batch.functions.executeBatch(bytes(32),[one,two],[1,1]))
before=[token.functions.balanceOf(a).call() for a in [sender,one,two]]
allowance=token.functions.allowance(sender,batch.address).call()
receipt(token.functions.setFailure(two,False).transact({'from':sender}))
failure(batch.functions.executeBatch(bytes.fromhex('44'*32),[one,two],[1,2]))
check([token.functions.balanceOf(a).call() for a in [sender,one,two]]==before,'Second transfer failure rolls back first transfer')
check(token.functions.allowance(sender,batch.address).call()==allowance,'Failed batch does not consume allowance')
check(not batch.functions.paidBatches(bytes.fromhex('44'*32)).call(),'Failed reference can be reviewed and retried')
receipt(token.functions.setFailure('0x'+'0'*40,True).transact({'from':sender}))
failure(batch.functions.executeBatch(bytes.fromhex('55'*32),[one,two],[1,2]))
receipt(token.functions.setFailure('0x'+'0'*40,False).transact({'from':sender}))
receipt(token.functions.approve(batch.address,2).transact({'from':sender}))
failure(batch.functions.executeBatch(bytes.fromhex('66'*32),[one,two],[1,2]))
check([token.functions.balanceOf(a).call() for a in [sender,one,two]]==before,'Insufficient allowance rolls back the complete batch')
receipt(token.functions.approve(batch.address,1000*10**18).transact({'from':sender}))
many=[Web3.to_checksum_address('0x'+f'{i:040x}') for i in range(100,151)]
failure(batch.functions.executeBatch(bytes.fromhex('77'*32),many,[1]*51))
ok=receipt(batch.functions.executeBatch(bytes.fromhex('88'*32),many[:50],[1]*50).transact({'from':sender,'gas':8_000_000}))
check(ok.status==1 and sum(token.functions.balanceOf(a).call() for a in many[:50])==50,'Maximum 50-recipient batch succeeds')
backend.chain.chain_id=57
failure(batch.functions.executeBatch(bytes.fromhex('99'*32),[one,two],[1,2]))
backend.chain.chain_id=56
tx=w3.eth.get_transaction(good.transactionHash);block=w3.eth.get_block(good.blockNumber)
code=Web3.to_hex(w3.eth.get_code(batch.address))
php=''.join('require '+json.dumps(str(root/'yiimp2/components/rpc'/f))+ ';' for f in ['BscWalletReader.php','BscPayoutRpc.php','BscBatchPayoutRpc.php'])
expected=subprocess.check_output(['php','-r',php+'echo app\\components\\rpc\\BscBatchPayoutRpc::expectedCode('+json.dumps(sender)+');'],text=True)
check(code==expected,'Deployed code exactly matches the PHP-pinned immutable sender artifact')
items=[{'account_id':1,'coin_id':9,'recipient':one.lower(),'amount':'1.25000000'},
       {'account_id':2,'coin_id':9,'recipient':two.lower(),'amount':'2.50000000'}]
data=subprocess.check_output(['php','-r',php+'echo app\\components\\rpc\\BscBatchPayoutRpc::batchData("0x'+'11'*32+'",json_decode(stream_get_contents(STDIN),true));'],input=json.dumps(items),text=True)
check(data.lower()==Web3.to_hex(tx.input).lower(),'PHP batch ABI matches the executed contract call')
if args.fixture_output:
    def hx(v): return Web3.to_hex(v)
    fixture={'sender':sender.lower(),'contract':batch.address.lower(),'reference':'0x'+'11'*32,'items':items,'code':code,
        'transaction':{'hash':hx(tx.hash),'from':sender.lower(),'to':batch.address.lower(),'input':hx(tx.input),'nonce':hex(tx.nonce),
            'value':'0x0','chainId':'0x38','blockHash':hx(tx.blockHash),'blockNumber':hex(tx.blockNumber),'gasPrice':hex(tx.gasPrice)},
        'receipt':{'transactionHash':hx(good.transactionHash),'blockHash':hx(good.blockHash),'blockNumber':hex(good.blockNumber),
            'status':'0x1','gasUsed':hex(good.gasUsed),'effectiveGasPrice':hex(good.effectiveGasPrice),
            'logs':[{'address':l.address.lower(),'topics':[hx(t) for t in l.topics],'data':hx(l.data),'removed':False} for l in good.logs]},
        'block':{'hash':hx(block.hash)},'latest':hex(good.blockNumber+11)}
    pathlib.Path(args.fixture_output).write_text(json.dumps(fixture,indent=2)+'\n')
print(f'OK: {checks} local EVM batch contract checks; no external RPC or wallet used')
