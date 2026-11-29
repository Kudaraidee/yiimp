#ifndef ODO_H
#define ODO_H

#include <stdint.h>

#ifdef __cplusplus
extern "C" {
#endif

// DigiByte mainnet shapechange interval: the cipher key is
// nTime - nTime % ODO_SHAPECHANGE_INTERVAL
#define ODO_SHAPECHANGE_INTERVAL 864000u

void odo_hash(const char *input, char *output, uint32_t len);

#ifdef __cplusplus
}
#endif

#endif
