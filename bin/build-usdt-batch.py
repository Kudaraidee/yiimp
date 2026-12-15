#!/usr/bin/env python3
"""Compile a public contract artifact. No wallet, network or deployment access."""
import argparse
import hashlib
import json
import pathlib
import subprocess

parser = argparse.ArgumentParser()
parser.add_argument("--solc", required=True, help="Verified Solidity 0.8.x compiler")
args = parser.parse_args()
root = pathlib.Path(__file__).resolve().parents[1]
source = (root / "contracts/HashsmithUSDTBatch.sol").read_text()
version = subprocess.check_output([args.solc, "--version"], text=True).strip()
assert "Version: 0.8." in version, "Use the reviewed Solidity 0.8.x compiler"
settings = {"optimizer": {"enabled": True, "runs": 200}, "evmVersion": "paris",
            "metadata": {"bytecodeHash": "none"},
            "outputSelection": {"*": {"*": ["abi", "evm.bytecode.object", "evm.deployedBytecode", "evm.methodIdentifiers"]}}}
request = {"language": "Solidity", "sources": {"HashsmithUSDTBatch.sol": {"content": source}}, "settings": settings}
result = json.loads(subprocess.check_output([args.solc, "--standard-json"], input=json.dumps(request), text=True))
errors = [e for e in result.get("errors", []) if e["severity"] == "error"]
if errors:
    raise SystemExit("\n".join(e["formattedMessage"] for e in errors))
contract = result["contracts"]["HashsmithUSDTBatch.sol"]["HashsmithUSDTBatch"]
runtime = contract["evm"]["deployedBytecode"]
refs = runtime["immutableReferences"]
assert len(refs) == 1, "Only the immutable sender may vary in deployed code"
artifact = {"contract": "HashsmithUSDTBatch", "compiler": version, "settings": settings,
            "source_sha256": hashlib.sha256(source.encode()).hexdigest(), "abi": contract["abi"],
            "bytecode": contract["evm"]["bytecode"]["object"], "runtime": runtime["object"],
            "sender_references": next(iter(refs.values())), "methods": contract["evm"]["methodIdentifiers"]}
path = root / "contracts/HashsmithUSDTBatch.json"
path.write_text(json.dumps(artifact, indent=2) + "\n")
print(f"Built {path.name}; runtime {len(artifact['runtime']) // 2} bytes")
