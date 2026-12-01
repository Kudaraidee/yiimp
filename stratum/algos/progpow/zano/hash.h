// Meraki (Telestai Progpow) light-verifier integration for Yiimp stratum.

#ifndef YAAMP_ZANO_HASH_H
#define YAAMP_ZANO_HASH_H

#include "algos/progpow/zano/lib/zano/zano.hpp"

#include <vector>

// Telestai's Meraki epoch is fixed at 27500 blocks; ZANO_EPOCH_LENGTH is
// provided by zano/lib/zano/zano.h included above.

struct zano_coin_context {
    int id;
    int height;
    zano::epoch_context_ptr context{nullptr, nullptr};
};

extern std::vector<zano_coin_context*> zano_contexts;

int zano_epoch_for_height(int height);
uint256 zano_epoch_seed(int height);
// Telestai uses Diff1 = 00000000ff00... (Ravencoin scale, not Firo scale).
uint256 zano_diff_to_target(double difficulty);
double zano_target_to_diff(uint256& target);
void zano_update_epoch(const int coinid, int& height);
zano_coin_context* zano_get_coin_context(const int coinid);
uint256 zano_fullhash(uint256& header_hash, uint64_t& header_nonce,
    uint256& mix_hash, int& coinid, int height);
uint256 zano_hash(const std::string& header_hash, const std::string& header_nonce,
    std::string& mix_real, int& coinid, int height);

#endif // YAAMP_ZANO_HASH_H
