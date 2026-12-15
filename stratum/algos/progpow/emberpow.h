#pragma once

#include <memory>

#include <algos/progpow/include/ethash/ethash.hpp>

namespace emberpow
{
ethash::hash256 seed(int height) noexcept;
std::shared_ptr<const ethash::epoch_context> context_for_height(int height);
ethash::result hash(const ethash::epoch_context& context, int height,
    const ethash::hash256& header, uint64_t nonce) noexcept;
}
