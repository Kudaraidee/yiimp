#pragma once

#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

/* FDCXHash PoW for yiimp stratum share verification.
 *
 * Uses the light-cache context, matching FDCX Core's CBlockHeader::GetPoWHash()
 * with FDCXHash::get_context(false). The serialized Bitcoin-style block header
 * is normally 80 bytes; output is the 32-byte PoW hash in node byte order.
 */
/* Build the shared ~75 MB light cache once at startup. */
int fdcxhash_init(void);

void fdcxhash_hash(const char *input, char *output, uint32_t len);

#ifdef __cplusplus
}
#endif
