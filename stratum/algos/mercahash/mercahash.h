#pragma once

#include <cstdint>

#ifdef __cplusplus
extern "C" {
#endif

/* MercaHash V2 hash function for stratum share verification.
 *
 * input:  80-byte Mercatura block header (binary)
 * output: 32-byte MercaHash V2 proof-of-work hash (binary)
 * len:    must be 80
 *
 * Allocates a 16 MiB scratchpad internally; thread-safe via mutex.
 */
void mercahash_hash(const char *input, char *output, uint32_t len);

#ifdef __cplusplus
}
#endif
