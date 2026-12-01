#ifndef VERUS_H
#define VERUS_H

#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

#define VERUS_HEADER_SIZE     140
#define VERUS_BASE_SIZE       143	// header + 3-byte CompactSize of the solution
#define VERUS_SOLUTION_SIZE  1344
#define VERUS_NONCE_SPACE      15	// the miner's nonce: the last 15 solution bytes

// 1 if the CPU has AES-NI and PCLMULQDQ
int verus_cpu_ok(void);

// VerusHash 2.2 over header + CompactSize + solution; PBaaS solutions
// (version >= 7 with PBaaS headers) are hashed with the non-canonical fields
// cleared. Output is all 0xff without CPU support.
void verus_hash(const char *input, char *output, uint32_t len);

#ifdef __cplusplus
}
#endif

#endif
