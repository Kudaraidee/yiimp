// EmberPow consensus parameters from Nember Core's Ethash and ProgPoW.

#include "emberpow.h"

#include <algos/progpow/core.hpp>
#include <algos/progpow/include/ethash/keccak.hpp>
#include <algos/progpow/lib/ethash/ethash-internal.hpp>

#include <cstring>
#include <mutex>

namespace emberpow
{
namespace
{
constexpr int epoch_length = 7500;
constexpr int period_length = 3;
constexpr int light_cache_items = 655357;
constexpr int dataset_items = 20971507;
constexpr uint32_t signature[15] = {
    'N', 'E', 'M', 'B', 'E', 'R', '-', 'E', 'M', 'B', 'E', 'R', 'P', 'O', 'W',
};
using Params = progpow_core::params<32, 11, 18, 64>;
}

ethash::hash256 seed(int height) noexcept
{
    static constexpr uint8_t name[] = {'N', 'e', 'm', 'b', 'e', 'r'};
    auto result = ethash::keccak256(name, sizeof(name));
    for (int epoch = height / epoch_length; epoch > 0; --epoch)
        result = ethash::keccak256(result);
    return result;
}

std::shared_ptr<const ethash::epoch_context> context_for_height(int height)
{
    static std::mutex mutex;
    static std::shared_ptr<const ethash::epoch_context> current;
    const int epoch = height / epoch_length;

    std::lock_guard<std::mutex> lock(mutex);
    if (!current || current->epoch_number != epoch)
    {
        auto* context = ethash::generic::create_epoch_context(ethash::build_light_cache,
            epoch, false, light_cache_items, dataset_items, seed(height));
        if (!context)
            return {};
        current = std::shared_ptr<const ethash::epoch_context>(context, ethash_destroy_epoch_context);
    }
    return current;
}

ethash::result hash(const ethash::epoch_context& context, int height,
    const ethash::hash256& header, uint64_t nonce) noexcept
{
    const auto result = progpow_core::hash_kawpow_style<Params>(context, height / period_length,
        header.word32s, nonce, signature, ethash_keccakf800, ethash::calculate_dataset_item_2048);
    ethash::result out;
    std::memcpy(out.final_hash.bytes, result.final_hash.data(), sizeof(out.final_hash));
    std::memcpy(out.mix_hash.bytes, result.mix_hash.data(), sizeof(out.mix_hash));
    return out;
}
}
