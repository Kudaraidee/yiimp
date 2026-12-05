#!/bin/sh
# Build the local GETH payout signer. It links only OpenSSL and the sph
# keccak implementation already vendored in stratum/third_party/sph.
set -eu

ROOT=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
WORK=${TMPDIR:-/tmp}/opencode
mkdir -p "$WORK"

cc -O2 -c -I"$ROOT/stratum/third_party/sph" \
	"$ROOT/stratum/third_party/sph/sph_keccak.c" -o "$WORK/sph_keccak.o"

c++ -std=c++17 -O2 -w \
	-I"$ROOT/stratum/third_party/sph" \
	"$ROOT/bin/gethethsig.cpp" "$WORK/sph_keccak.o" \
	-o "${GETH_SIGNER_OUTPUT:-$ROOT/bin/gethethsig}" -lcrypto

echo "built ${GETH_SIGNER_OUTPUT:-$ROOT/bin/gethethsig}"
