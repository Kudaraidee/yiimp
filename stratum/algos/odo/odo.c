// Odo (DigiByte): KeccakP800_12(OdoCrypt(key).Encrypt(header || 0x01)),
// key from the header nTime. Cipher as in cpuminer-opt algo/odo (scalar path).

#include <pthread.h>
#include <stdlib.h>
#include <string.h>

#include "odocrypt.h"
#include "odo.h"

// current and previous epoch; ciphers are never freed, a hash may still use one
#define ODO_SLOTS 2

static pthread_mutex_t odo_lock = PTHREAD_MUTEX_INITIALIZER;
static struct { uint32_t key; const OdoCrypt *c; } odo_slot[ODO_SLOTS];
static int odo_next;

static const OdoCrypt *odo_cipher(uint32_t key)
{
	const OdoCrypt *c = NULL;
	pthread_mutex_lock(&odo_lock);
	for (int i = 0; i < ODO_SLOTS; i++)
		if (odo_slot[i].c && odo_slot[i].key == key) c = odo_slot[i].c;
	if (!c) {
		OdoCrypt *n = (OdoCrypt *) malloc(sizeof(OdoCrypt));
		if (n) {
			odocrypt_init(n, key);
			odo_slot[odo_next].key = key;
			odo_slot[odo_next].c = n;
			odo_next = (odo_next + 1) % ODO_SLOTS;
			c = n;
		}
	}
	pthread_mutex_unlock(&odo_lock);
	return c;
}

void odo_hash(const char *input, char *output, uint32_t len)
{
	uint8_t state[100];
	const OdoCrypt *c = NULL;

	if (len == ODO_DIGEST_SIZE) {
		const uint8_t *t = (const uint8_t *) input + 68;
		uint32_t ntime = t[0] | (t[1] << 8) | (t[2] << 16) | ((uint32_t) t[3] << 24);
		c = odo_cipher(ntime - ntime % ODO_SHAPECHANGE_INTERVAL);
	}
	if (!c) {
		memset(output, 0xff, 32);
		return;
	}

	memset(state, 0, sizeof(state));
	memcpy(state, input, ODO_DIGEST_SIZE);
	state[ODO_DIGEST_SIZE] = 1;
	odocrypt_encrypt(c, (char *) state, (const char *) state);
	odo_keccakp800_12(state);
	memcpy(output, state, 32);
}
