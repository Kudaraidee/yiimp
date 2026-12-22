// FDCXHash adapter for yiimp stratum.
//
// FDCXHash is vendored from fdcx-chain/fdcx-hash (commit
// ab0d3b0191737cbf38b5b7f6ed4e024221e926e7), the consensus PoW used by
// fdcx-core. See LICENSE (MPL-2.0) and README.md in this directory.
//
// The node hashes the 80-byte serialized block header with the light-cache
// context: FDCXHash::get_context(false) + FDCXHash::hash(). This host cannot
// hold the ~4.83 GB full dataset, so stratum uses the same ~75 MB light cache.

#include "fdcxhash_stratum.h"
#include "fdcxhash.h"

#include <cstring>

extern "C" int fdcxhash_init(void)
{
	return FDCXHash::get_context(false) != nullptr;
}

extern "C" void fdcxhash_hash(const char *input, char *output, uint32_t len)
{
	if (!output)
		return;

	FDCXHash::fdcxhash_context *ctx = FDCXHash::get_context(false);
	if (!input || !ctx) {
		std::memset(output, 0, 32);
		return;
	}

	FDCXHash::hash(reinterpret_cast<uint8_t *>(output), ctx,
		reinterpret_cast<const uint8_t *>(input), len);
}
