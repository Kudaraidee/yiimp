#ifndef BLAKE3_H
#define BLAKE3_H

#include <stddef.h>
#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

#define BLAKE3_NO_AVX512 1
#define BLAKE3_NO_AVX2 1
#define BLAKE3_NO_SSE41 1
#define BLAKE3_NO_SSE2 1

#define BLAKE3_VERSION_STRING "1.3.1"
#define BLAKE3_KEY_LEN 32
#define BLAKE3_OUT_LEN 32
#define BLAKE3_BLOCK_LEN 64
#define BLAKE3_CHUNK_LEN 1024
#define BLAKE3_MAX_DEPTH 54

// This struct is a private implementation detail. It has to be here because
// it's part of fdcxhash_blake3_hasher below.
typedef struct {
  uint32_t cv[8];
  uint64_t chunk_counter;
  uint8_t buf[BLAKE3_BLOCK_LEN];
  uint8_t buf_len;
  uint8_t blocks_compressed;
  uint8_t flags;
} fdcxhash_blake3_chunk_state;

typedef struct {
  uint32_t key[8];
  fdcxhash_blake3_chunk_state chunk;
  uint8_t cv_stack_len;
  // The stack size is MAX_DEPTH + 1 because we do lazy merging. For example,
  // with 7 chunks, we have 3 entries in the stack. Adding an 8th chunk
  // requires a 4th entry, rather than merging everything down to 1, because we
  // don't know whether more input is coming. This is different from how the
  // reference implementation does things.
  uint8_t cv_stack[(BLAKE3_MAX_DEPTH + 1) * BLAKE3_OUT_LEN];
} fdcxhash_blake3_hasher;

const char *fdcxhash_blake3_version(void);
void fdcxhash_blake3_hasher_init(fdcxhash_blake3_hasher *self);
void fdcxhash_blake3_hasher_init_keyed(fdcxhash_blake3_hasher *self,
                              const uint8_t key[BLAKE3_KEY_LEN]);
void fdcxhash_blake3_hasher_init_derive_key(fdcxhash_blake3_hasher *self, const char *context);
void fdcxhash_blake3_hasher_init_derive_key_raw(fdcxhash_blake3_hasher *self, const void *context,
                                       size_t context_len);
void fdcxhash_blake3_hasher_update(fdcxhash_blake3_hasher *self, const void *input,
                          size_t input_len);
void fdcxhash_blake3_hasher_finalize(const fdcxhash_blake3_hasher *self, uint8_t *out,
                            size_t out_len);
void fdcxhash_blake3_hasher_finalize_seek(const fdcxhash_blake3_hasher *self, uint64_t seek,
                                 uint8_t *out, size_t out_len);
void fdcxhash_blake3_hasher_reset(fdcxhash_blake3_hasher *self);

#ifdef __cplusplus
}
#endif

#endif /* BLAKE3_H */
