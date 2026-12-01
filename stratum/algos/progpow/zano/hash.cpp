// Meraki (Telestai Progpow) light-verifier integration for Yiimp stratum.
// The vendored C++ implementation lives in zano/lib/ and is derived from
// Miningcore's Native/libzano. Its symbols are renamed so it can coexist
// with the existing Ethash/Kawpow/Firo objects in the same binary.

#include "stratum.h"
#include "hash.h"
#include "helpers.hpp"
#include "algos/progpow/zano/lib/zano/progpow.hpp"

#include <cmath>

std::vector<zano_coin_context*> zano_contexts;

int zano_epoch_for_height(int height)
{
    return height > 0 ? height / ZANO_EPOCH_LENGTH : 0;
}

uint256 zano_epoch_seed(int height)
{
    const auto seed = zano::calculate_epoch_seed(zano_epoch_for_height(height));
    return uint256S(zano_to_hex(seed));
}

uint256 zano_diff_to_target(double difficulty)
{
    if (!(difficulty > 0.0) || !std::isfinite(difficulty))
        return uint256{};

    uint256 firo_target;
    diff_to_target(firo_target, difficulty);

    // Telestai Diff1 is 00000000ff00..., while diff_to_target() uses the
    // Firo-scale 0000ffff0000...: Firo Diff1 = Telestai Diff1 * 257/256.
    // Clamp rather than wrap when the Firo target is already near 2^256.
    const arith_uint256 max_target = ~arith_uint256(0);
    arith_uint256 target = UintToArith256(firo_target);
    if (target > (max_target >> 8))
        return ArithToUint256(max_target);

    return ArithToUint256((target << 8) / arith_uint256(257));
}

double zano_target_to_diff(uint256& target)
{
    if (target.IsNull()) return 0;

    arith_uint256 base_hash;
    base_hash.SetHex("00000000ff0000000000000000000000000000000000000000000000000000");
    return base_hash.getdouble() / UintToArith256(target).getdouble();
}

void zano_update_epoch(const int coinid, int& height)
{
    CommonLock(&g_context_mutex);

    for (auto& item : zano_contexts) {
        if (item->id == coinid) {
            if (item->height == height) {
                CommonUnlock(&g_context_mutex);
                return;
            }

            const auto epoch_number = zano_epoch_for_height(height);
            if (item->context->epoch_number != epoch_number)
                item->context = zano::create_epoch_context(epoch_number);

            item->height = height;
            CommonUnlock(&g_context_mutex);
            return;
        }
    }

    const auto epoch_number = zano_epoch_for_height(height);
    auto* item = new zano_coin_context {
        coinid, height, zano::create_epoch_context(epoch_number)
    };
    zano_contexts.push_back(item);

    CommonUnlock(&g_context_mutex);
}

zano_coin_context* zano_get_coin_context(const int coinid)
{
    for (auto& item : zano_contexts) {
        if (item->id == coinid)
            return item;
    }

    return nullptr;
}

uint256 zano_fullhash(uint256& header_hash, uint64_t& header_nonce,
    uint256& mix_hash, int& coinid, int height)
{
    zano_coin_context* context = zano_get_coin_context(coinid);
    if (!context)
        return badhash;

    const auto hash = to_zano_hash256(header_hash.ToString());

    // ProgPoW folds block_number/3 into the mix seed, so verifying a late
    // share against the node's newest height breaks work mined on an older
    // job. Always use the height of the job the share was submitted for.
    const int epoch_number = zano_epoch_for_height(height);
    const zano::epoch_context* epoch_context = context->context.get();
    zano::epoch_context_ptr old_epoch{nullptr, &::zano_destroy_epoch_context};
    if (!epoch_context || epoch_context->epoch_number != epoch_number) {
        old_epoch = zano::create_epoch_context(epoch_number);
        epoch_context = old_epoch.get();
    }

    const auto result = zano_progpow::zano_progpow_hash(
        *epoch_context, height, hash, header_nonce);
    mix_hash = uint256S(zano_to_hex(result.mix_hash));

    return uint256S(zano_to_hex(result.final_hash));
}

uint256 zano_hash(const std::string& header_hash, const std::string& header_nonce,
    std::string& mix_real, int& coinid, int height)
{
    uint256 mix_hash;
    uint256 header = uint256S(header_hash);

    // Zano's submitWork nonce is big-endian on the wire; reverse it.
    std::string native_nonce = header_nonce;
    if (native_nonce.size() == 16) {
        std::string reversed;
        for (int i = 7; i >= 0; i--)
            reversed += native_nonce.substr(i * 2, 2);
        native_nonce = reversed;
    }
    uint64_t nonce = strtoull(native_nonce.c_str(), NULL, 16);
    uint256 result_hash = zano_fullhash(header, nonce, mix_hash, coinid, height);

    mix_real = mix_hash.ToString();
    return result_hash;
}
