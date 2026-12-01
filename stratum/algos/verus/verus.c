// VerusHash 2.2. Chain functions as in cpuminer-opt algo/verus/verus-gate.c
// (from the reference verus/verusscan.cpp); the key lives on the stack, the
// stratum runs one thread per client.

#include "verus-simd.h"
#include <pthread.h>
#include <string.h>

#include "verus.h"

#if defined(VERUS_HAVE_SIMD)

#include "haraka.h"
#include "haraka_portable.h"
#include "verus_clhash.h"

#define VERUS_KEY_SIZE      8832
#define VERUS_KEY_SIZE128    552
#define VERUS_SCRATCH_U128    64
#define VERUS_PREIMAGE_MAX  (VERUS_BASE_SIZE + 2048)

// constant tables and CPU check once; hashes run in several client threads
static pthread_once_t verus_once = PTHREAD_ONCE_INIT;
static int verus_cpu;

static void verus_init(void)
{
	__builtin_cpu_init();
	verus_cpu = __builtin_cpu_supports("aes") && __builtin_cpu_supports("pclmul") &&
		__builtin_cpu_supports("sse4.1");
	if (verus_cpu) {
		load_constants();
		load_constants_port();
	}
}

int verus_cpu_ok(void)
{
	pthread_once(&verus_once, verus_init);
	return verus_cpu;
}

// CBlockHeader::ClearNonCanonicalData()
static void verus_clear_noncanonical(uint8_t *pre)
{
	memset(pre + 4, 0, 96);				// prevhash, merkle, saplingroot
	memset(pre + 104, 0, 4);			// nBits
	memset(pre + 108, 0, 32);			// nNonce
	memset(pre + VERUS_BASE_SIZE + 8, 0, 64);	// hashPrev/BlockMMRRoot
}

static void GenNewCLKey(unsigned char *seedBytes32, u128 *keyback)
{
	unsigned char *pkey = (unsigned char *) keyback;
	unsigned char *psrc = seedBytes32;
	for (int i = 0; i < (VERUS_KEY_SIZE >> 5); i++) {
		haraka256(pkey, psrc);
		psrc = pkey;
		pkey += 32;
	}
}

// undo the mutated key slots, newest first
static void FixKey(uint32_t *fixrand, uint32_t *fixrandex, u128 *keyback,
	u128 *g_prand, u128 *g_prandex)
{
	for (int i = 31; i > -1; i--) {
		keyback[fixrandex[i]] = g_prandex[i];
		keyback[fixrand[i]] = g_prand[i];
	}
}

static void VerusHashHalf(void *result2, unsigned char *data, int len)
{
	unsigned char __attribute__((aligned(32))) buf1[64] = { 0 }, buf2[64];
	unsigned char *curBuf = buf1, *result = buf2, *tmp;
	int curPos = 0;

	for (int pos = 0; pos < len; ) {
		int room = 32 - curPos;
		if (len - pos >= room) {
			memcpy(curBuf + 32 + curPos, data + pos, room);
			haraka512(result, curBuf);
			tmp = curBuf; curBuf = result; result = tmp;
			pos += room; curPos = 0;
		} else {
			memcpy(curBuf + 32 + curPos, data + pos, len - pos);
			curPos += len - pos;
			pos = len;
		}
	}
	// FillExtra
	memcpy(curBuf + 47, curBuf, 16);
	memcpy(curBuf + 63, curBuf, 1);
	memcpy(result2, curBuf, 64);
}

static int verushash_full(unsigned char *output, const unsigned char *pre, int pre_len)
{
	u128 key[VERUS_KEY_SIZE128 + VERUS_SCRATCH_U128] __attribute__((aligned(64)));
	unsigned char __attribute__((aligned(32))) half[64], curBuf[64];
	uint32_t fixrand[32], fixrandex[32];
	u128 *g_prand = key + VERUS_KEY_SIZE128;
	u128 *g_prandex = key + VERUS_KEY_SIZE128 + 32;
	const int half_len = pre_len - VERUS_NONCE_SPACE;

	VerusHashHalf(half, (unsigned char *) pre, half_len);
	GenNewCLKey(half, key);

	memcpy(curBuf, half, 64);
	memcpy(curBuf + 32, pre + half_len, VERUS_NONCE_SPACE);
	uint64_t intermediate = verusclhashv2_2(key, curBuf, 511, fixrand, fixrandex, g_prand, g_prandex);

	// keyed Haraka, round constants from the mutated key
	const __m128i shuf2 = _mm_setr_epi8(1, 2, 3, 4, 5, 6, 7, 0, 1, 2, 3, 4, 5, 6, 7, 0);
	const __m128i fill2 = _mm_shuffle_epi8(_mm_loadl_epi64((u128 *) &intermediate), shuf2);
	_mm_store_si128((u128 *) &curBuf[32 + 16], fill2);
	curBuf[32 + 15] = *((unsigned char *) &intermediate);
	haraka512_port_keyed(output, curBuf, key + (intermediate & 511));

	FixKey(fixrand, fixrandex, key, g_prand, g_prandex);
	return 1;
}

void verus_hash(const char *input, char *output, uint32_t len)
{
	unsigned char pre[VERUS_PREIMAGE_MAX] __attribute__((aligned(32)));
	if (len <= VERUS_NONCE_SPACE || len > sizeof(pre) || !verus_cpu_ok()) {
		memset(output, 0xff, 32);
		return;
	}
	memcpy(pre, input, len);

	const unsigned char *sol = pre + VERUS_BASE_SIZE;
	if (len >= VERUS_BASE_SIZE + 6 + 72 && sol[0] >= 7 && sol[5] > 0)
		verus_clear_noncanonical(pre);

	verushash_full((unsigned char *) output, pre, (int) len);
}

#else

int verus_cpu_ok(void) { return 0; }
void verus_hash(const char *input, char *output, uint32_t len) { memset(output, 0xff, 32); }

#endif
