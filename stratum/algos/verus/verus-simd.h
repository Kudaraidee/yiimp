/* VerusHash needs hardware AES and carryless multiply. Only the verus sources
 * include this, so the rest of the build keeps the baseline target; the
 * stratum checks the CPU before it uses the algo (verus_cpu_ok). */
#ifndef VERUS_SIMD_H
#define VERUS_SIMD_H

#if defined(__x86_64__)
#pragma GCC target("aes,pclmul,ssse3,sse4.1")
#define VERUS_HAVE_SIMD 1
#include <immintrin.h>
#endif

#endif  /* VERUS_SIMD_H */
