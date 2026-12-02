// Zano (progpowz) light-verifier integration for Yiimp stratum.
// The vendored C++ implementation lives in zano/lib/ and is derived from
// Miningcore's Native/libprogpowz. Its symbols are renamed so it can coexist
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

// Zano difficulty scale: target = max256 / difficulty over the full 256-bit
// range (Zano's difficulty_to_boundary_long / check_hash semantics), NOT the
// ethash 2^224 scale and NOT the Firo/Ravencoin scale.
uint256 zano_diff_to_target(double difficulty)
{
    if (!(difficulty > 0.0) || !std::isfinite(difficulty))
        return uint256{};

    arith_uint256 max256;
    max256.SetHex("ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff");
    if (difficulty <= 1.0)
        return ArithToUint256(max256);

    // Preserve fractional vardiff without rounding the divisor down to an
    // integer. Represent the double exactly as mantissa * 2^exponent.
    int exponent;
    const uint64_t mantissa = std::ldexp(std::frexp(difficulty, &exponent), 53);
    exponent -= 53;
    const arith_uint256 divisor(mantissa);
    const arith_uint256 quotient = max256 / divisor;
    if (exponent >= 0)
        return exponent >= 256 ? uint256{} : ArithToUint256(quotient >> exponent);

    const int shift = -exponent;
    const arith_uint256 remainder = max256 - quotient * divisor;
    return ArithToUint256((quotient << shift) + ((remainder << shift) / divisor));
}

double zano_target_to_diff(uint256& target)
{
    if (target.IsNull()) return 0;

    arith_uint256 base_hash;
    base_hash.SetHex("ffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffffff");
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
    // Epoch refresh replaces the cached unique_ptr on the job thread.
    // Keep its light cache alive until this verification has finished.
    CommonLock(&g_context_mutex);
    zano_coin_context* context = zano_get_coin_context(coinid);
    if (!context) {
        CommonUnlock(&g_context_mutex);
        return badhash;
    }

    const auto hash = to_zano_hash256(header_hash.ToString());

    // ProgPoWZ folds block_number/50 into the mix seed, so verifying a late
    // share against the node's newest height breaks work mined on an older
    // job. Always use the height of the job the share was submitted for.
    const int epoch_number = zano_epoch_for_height(height);
    const zano::epoch_context* epoch_context = context->context.get();
    zano::epoch_context_ptr old_epoch{nullptr, &::zano_destroy_epoch_context};
    if (!epoch_context || epoch_context->epoch_number != epoch_number) {
        old_epoch = zano::create_epoch_context(epoch_number);
        epoch_context = old_epoch.get();
    }
    if (!epoch_context) {
        CommonUnlock(&g_context_mutex);
        return badhash;
    }

    const auto result = zano_progpow::zano_progpow_hash(
        *epoch_context, height, hash, header_nonce);
    mix_hash = uint256S(zano_to_hex(result.mix_hash));

    const uint256 final_hash = uint256S(zano_to_hex(result.final_hash));
    CommonUnlock(&g_context_mutex);
    return final_hash;
}

uint256 zano_hash(const std::string& header_hash, const std::string& header_nonce,
    std::string& mix_real, int& coinid, int height)
{
    uint256 mix_hash;
    uint256 header = uint256S(header_hash);

    // The stratum wire nonce is the big-endian numeric value of the 64-bit
    // nonce; the block blob stores it little-endian at offset 1.
    uint64_t nonce = strtoull(header_nonce.c_str(), NULL, 16);
    uint256 result_hash = zano_fullhash(header, nonce, mix_hash, coinid, height);

    mix_real = mix_hash.ToString();
    return result_hash;
}
