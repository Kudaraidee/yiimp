// MercaHash V2 hash function for Yiimp stratum share verification.
//
// Ported from Mercatura Core v1.0.4 src/crypto/mercahash_v2.cpp (frozen
// consensus algorithm). Uses sph_sha3 (SHA3-512 / SHA3-256) bundled with
// Yiimp instead of Mercatura's internal SHA3 implementation.
//
// Test vectors (V2, header pattern -> expected HexStr(output)):
//   all 0x00  -> eb53364febf3cbe079be98c554f125ee3b78cc64d162fb831f4364f0f8b26dd8
//   header[i]=i -> 98c21c199742ff142100cc795857156909d73ac8fa81012a2803158dc0927b63
//   all 0xff  -> 306b4fd4000c5605e57f48395daf1e176c8cc92fd72a14440a9d028f4de93d62
//   i*37+11   -> 1328a9db2db6212d474953c5c5a5e20d91a04179d77c60c460ede9b61015243c
//   nonce=1   -> 2c3584c45afe5c1d9da5960519512a72fa8c2b12e2fef818ee4a11d9ce1b212d
//   nonce=2   -> 61660fe9341245f077278ebbf6ccd9f590848fc7ccd0d542fb546dc4944f575e
//   nonce=3   -> 921ed70fbd12e3cd51f03e34bfed923cc96e874ad22b05379c6ae14c610c8ede

#include "mercahash.h"

#include <cstring>
#include <mutex>
#include <array>
#include <cstdint>
#include <stdexcept>
#include <vector>

#include <third_party/sph/sph_sha3.h>

namespace
{

// ---------------------------------------------------------------------------
// MercaHash V2 constants (frozen consensus, must match Mercatura Core)
// ---------------------------------------------------------------------------

constexpr std::size_t SCRATCHPAD_BYTES = 16ULL * 1024 * 1024; // 16 MiB
constexpr std::size_t LINE_BYTES = 64;
constexpr std::size_t LINE_WORDS = 8;
constexpr std::size_t LINE_COUNT = SCRATCHPAD_BYTES / LINE_BYTES; // 262144
constexpr std::uint64_t LINE_MASK = LINE_COUNT - 1;               // 0x3ffff
constexpr std::size_t BIND_BLOCK_BYTES = 4096;
constexpr std::size_t BIND_BLOCK_LINES = BIND_BLOCK_BYTES / LINE_BYTES; // 64
constexpr std::size_t BIND_BLOCK_COUNT = SCRATCHPAD_BYTES / BIND_BLOCK_BYTES; // 4096
constexpr std::uint32_t V2_MIX_STEPS = 16384;
constexpr std::uint32_t SECONDARY_INTERVAL = 16;
constexpr std::uint32_t CROSS_LANE_INTERVAL = 64;
constexpr std::uint32_t CHECKPOINT_INTERVAL = 1024;
constexpr std::uint32_t FINAL_READS = 256;
constexpr std::uint32_t BIND_ARX_INTERVAL = 16;

constexpr std::array<std::uint64_t, 8> CONSTANTS{
    0x9E3779B97F4A7C15ULL,
    0xBF58476D1CE4E5B9ULL,
    0x94D049BB133111EBULL,
    0xD6E8FEB86659FD93ULL,
    0xA0761D6478BD642FULL,
    0xE7037ED1A0B428DBULL,
    0x8EBC6AF09C88C6E3ULL,
    0x589965CC75374CC3ULL,
};

constexpr std::array<int, 8> ROTATION_1{
    13, 29, 43, 57, 17, 31, 47, 59,
};

constexpr std::array<int, 8> ROTATION_2{
    37, 53, 11, 23, 41, 7, 19, 61,
};

constexpr std::array<int, 8> CHECKPOINT_ROTATION{
    7, 19, 31, 43, 11, 23, 37, 53,
};

using State = std::array<std::uint64_t, 16>;
using Line = std::array<std::uint64_t, LINE_WORDS>;

// ---------------------------------------------------------------------------
// Endian helpers
// ---------------------------------------------------------------------------

inline std::uint64_t ReadLE64(const unsigned char *p)
{
    return (std::uint64_t)p[0] |
           ((std::uint64_t)p[1] << 8) |
           ((std::uint64_t)p[2] << 16) |
           ((std::uint64_t)p[3] << 24) |
           ((std::uint64_t)p[4] << 32) |
           ((std::uint64_t)p[5] << 40) |
           ((std::uint64_t)p[6] << 48) |
           ((std::uint64_t)p[7] << 56);
}

inline void WriteLE64(unsigned char *p, std::uint64_t v)
{
    p[0] = (unsigned char)(v & 0xff);
    p[1] = (unsigned char)((v >> 8) & 0xff);
    p[2] = (unsigned char)((v >> 16) & 0xff);
    p[3] = (unsigned char)((v >> 24) & 0xff);
    p[4] = (unsigned char)((v >> 32) & 0xff);
    p[5] = (unsigned char)((v >> 40) & 0xff);
    p[6] = (unsigned char)((v >> 48) & 0xff);
    p[7] = (unsigned char)((v >> 56) & 0xff);
}

inline std::uint64_t rotl64(std::uint64_t x, int n)
{
    return (x << n) | (x >> (64 - n));
}

// ---------------------------------------------------------------------------
// SHA3 wrappers (sph_sha3 from Yiimp third_party)
// ---------------------------------------------------------------------------

struct Sha3_512
{
    sph_sha3_512_context ctx;
    Sha3_512() { sph_sha3_512_init(&ctx); }
    void write(const void *data, size_t len) { sph_sha3_512(&ctx, data, len); }
    void finalize(unsigned char *out) { sph_sha3_512_close(&ctx, out); }
};

struct Sha3_256
{
    sph_sha3_256_context ctx;
    Sha3_256() { sph_sha3_256_init(&ctx); }
    void write(const void *data, size_t len) { sph_sha3_256(&ctx, data, len); }
    void finalize(unsigned char *out) { sph_sha3_256_close(&ctx, out); }
};

// ---------------------------------------------------------------------------
// ARX G function and rounds
// ---------------------------------------------------------------------------

inline void G(std::uint64_t &a, std::uint64_t &b, std::uint64_t &c, std::uint64_t &d)
{
    a += b;
    d = rotl64(d ^ a, 32);
    c += d;
    b = rotl64(b ^ c, 24);
    a += b;
    d = rotl64(d ^ a, 16);
    c += d;
    b = rotl64(b ^ c, 63);
}

inline void MercaARXColumns(State &state)
{
    G(state[0], state[4], state[8],  state[12]);
    G(state[1], state[5], state[9],  state[13]);
    G(state[2], state[6], state[10], state[14]);
    G(state[3], state[7], state[11], state[15]);
}

inline void MercaARXDiagonals(State &state)
{
    G(state[0], state[5], state[10], state[15]);
    G(state[1], state[6], state[11], state[12]);
    G(state[2], state[7], state[8],  state[13]);
    G(state[3], state[4], state[9],  state[14]);
}

inline void MercaARXRound(State &state)
{
    MercaARXColumns(state);
    MercaARXDiagonals(state);
}

// ---------------------------------------------------------------------------
// Scratchpad line read/write
// ---------------------------------------------------------------------------

inline void WriteLine(unsigned char *scratchpad, std::size_t line_index, const Line &line)
{
    const std::size_t offset = line_index * LINE_BYTES;
    for (std::size_t j = 0; j < LINE_WORDS; ++j)
        WriteLE64(scratchpad + offset + j * sizeof(std::uint64_t), line[j]);
}

inline Line ReadLine(const unsigned char *scratchpad, std::size_t line_index)
{
    const std::size_t offset = line_index * LINE_BYTES;
    Line line{};
    for (std::size_t j = 0; j < LINE_WORDS; ++j)
        line[j] = ReadLE64(scratchpad + offset + j * sizeof(std::uint64_t));
    return line;
}

// ---------------------------------------------------------------------------
// InitialState: SHA3-512(header) with two domain tags
// ---------------------------------------------------------------------------

State InitialState(const unsigned char *header)
{
    unsigned char digest0[64];
    unsigned char digest1[64];

    const char *domain0 = "MercaHash-v2/state/0";
    const char *domain1 = "MercaHash-v2/state/1";

    {
        Sha3_512 h;
        h.write(domain0, sizeof("MercaHash-v2/state/0") - 1);
        h.write(header, 80);
        h.finalize(digest0);
    }
    {
        Sha3_512 h;
        h.write(domain1, sizeof("MercaHash-v2/state/1") - 1);
        h.write(header, 80);
        h.finalize(digest1);
    }

    State state{};
    for (std::size_t i = 0; i < 8; ++i)
    {
        state[i] = ReadLE64(digest0 + i * 8);
        state[i + 8] = ReadLE64(digest1 + i * 8);
    }
    return state;
}

// ---------------------------------------------------------------------------
// FillScratchpad (ALTERNATING_HALF_ROUND)
// ---------------------------------------------------------------------------

void FillScratchpad(State &state, unsigned char *scratchpad)
{
    state[0] ^= 0x9E3779B97F4A7C15ULL;
    state[5] ^= 0xBF58476D1CE4E5B9ULL;
    state[10] ^= 0x94D049BB133111EBULL;
    state[15] ^= 0xD6E8FEB86659FD93ULL;

    for (std::size_t i = 0; i < LINE_COUNT; ++i)
    {
        const std::uint64_t x = static_cast<std::uint64_t>(i);

        state[0] += x;
        state[7] ^= rotl64(x, 17);
        state[8] += x ^ 0x9E3779B97F4A7C15ULL;
        state[15] ^= rotl64(x, 41);

        if ((i & 1) == 0)
            MercaARXColumns(state);
        else
            MercaARXDiagonals(state);

        Line line{};
        for (std::size_t j = 0; j < LINE_WORDS; ++j)
            line[j] = state[j] ^ state[j + 8];

        WriteLine(scratchpad, i, line);

        state[0]  += line[3];
        state[1]  ^= rotl64(line[4], 11);
        state[2]  += line[5];
        state[3]  ^= rotl64(line[6], 23);
        state[4]  += line[7];
        state[5]  ^= rotl64(line[0], 37);
        state[6]  += line[1];
        state[7]  ^= rotl64(line[2], 53);
        state[8]  ^= line[5];
        state[9]  += rotl64(line[6], 7);
        state[10] ^= line[7];
        state[11] += rotl64(line[0], 19);
        state[12] ^= line[1];
        state[13] += rotl64(line[2], 31);
        state[14] ^= line[3];
        state[15] += rotl64(line[4], 47);
    }
}

// ---------------------------------------------------------------------------
// BindScratchpad (1 pass)
// ---------------------------------------------------------------------------

void BindScratchpad(State &state, unsigned char *scratchpad)
{
    state[0] ^= 0 + CONSTANTS[4];
    state[8] += (0 + 1) * CONSTANTS[5];
    MercaARXRound(state);

    for (std::size_t block = 0; block < BIND_BLOCK_COUNT; ++block)
    {
        const std::size_t base_line = block * BIND_BLOCK_LINES;
        const Line head = ReadLine(scratchpad, base_line);
        const std::uint64_t block_u64 = static_cast<std::uint64_t>(block);

        const std::uint64_t reference_seed =
            state[0] ^
            rotl64(state[7], 19) ^
            state[13] ^
            head[0] ^
            rotl64(head[7], 31) ^
            (block_u64 * CONSTANTS[1]) ^
            (1 * CONSTANTS[6]);

        const std::size_t previous_block =
            block == 0 ? BIND_BLOCK_COUNT - 1 : block - 1;

        const std::size_t reference_block =
            block == 0 ? BIND_BLOCK_COUNT - 1
                       : static_cast<std::size_t>(reference_seed % block_u64);

        const std::size_t reference_rotation =
            static_cast<std::size_t>((reference_seed >> 17) & (BIND_BLOCK_LINES - 1));

        Line block_accumulator{};

        for (std::size_t line = 0; line < BIND_BLOCK_LINES; ++line)
        {
            const std::size_t current_line = base_line + line;
            const std::size_t previous_line =
                previous_block * BIND_BLOCK_LINES +
                ((line + BIND_BLOCK_LINES - 1) & (BIND_BLOCK_LINES - 1));
            const std::size_t reference_line =
                reference_block * BIND_BLOCK_LINES +
                ((line + reference_rotation) & (BIND_BLOCK_LINES - 1));

            const Line current = ReadLine(scratchpad, current_line);
            const Line previous = ReadLine(scratchpad, previous_line);
            const Line reference = ReadLine(scratchpad, reference_line);

            const std::uint64_t line_tag =
                block_u64 ^
                (static_cast<std::uint64_t>(line) * CONSTANTS[0]) ^
                (0 * CONSTANTS[3]);

            Line bound{};
            for (std::size_t j = 0; j < LINE_WORDS; ++j)
            {
                const std::uint64_t x = current[j] + previous[(j + 1) & 7];
                const std::uint64_t y = reference[(j + 3) & 7] + state[(j + line) & 15];
                bound[j] = x ^ rotl64(y, ROTATION_1[j]) ^ rotl64(line_tag, ROTATION_2[j]);
            }

            WriteLine(scratchpad, current_line, bound);

            for (std::size_t j = 0; j < LINE_WORDS; ++j)
                block_accumulator[j] ^= bound[j] + rotl64(bound[(j + 1) & 7], ROTATION_2[j]);
        }

        for (std::size_t j = 0; j < LINE_WORDS; ++j)
        {
            state[j] ^= block_accumulator[j] + reference_seed;
            state[j + 8] += rotl64(block_accumulator[(j + 3) & 7], ROTATION_1[j]) ^ block_u64;
        }

        if ((block + 1) % BIND_ARX_INTERVAL == 0)
            MercaARXRound(state);
    }

    MercaARXRound(state);
}

// ---------------------------------------------------------------------------
// PrimaryStep / SecondaryStep
// ---------------------------------------------------------------------------

struct PrimaryResult { std::size_t line_index; Line written; };

PrimaryResult PrimaryStep(State &state, unsigned char *scratchpad, std::uint64_t step)
{
    const std::uint64_t primary_seed =
        state[0] ^
        rotl64(state[5], 17) ^
        state[10] ^
        rotl64(state[15], 41) ^
        (step * CONSTANTS[0]);

    const std::size_t primary_index = static_cast<std::size_t>(primary_seed & LINE_MASK);
    const Line memory = ReadLine(scratchpad, primary_index);

    for (std::size_t j = 0; j < LINE_WORDS; ++j)
    {
        const std::uint64_t x =
            memory[j] ^
            rotl64(state[j + 8], ROTATION_1[j]) ^
            (step * CONSTANTS[j]);
        state[j] += x;
    }

    for (std::size_t j = 0; j < LINE_WORDS; ++j)
    {
        const std::uint64_t y =
            state[j] +
            memory[(j + 3) & 7] +
            rotl64(state[(j + 5) & 7], ROTATION_2[j]);
        state[j + 8] = rotl64(state[j + 8] ^ y, ROTATION_1[(j + 3) & 7]);
    }

    Line written{};
    for (std::size_t j = 0; j < LINE_WORDS; ++j)
    {
        written[j] =
            memory[j] ^
            state[j] ^
            rotl64(state[j + 8], ROTATION_2[j]) ^
            (step * CONSTANTS[(j + 1) & 7]);
    }

    WriteLine(scratchpad, primary_index, written);

    state[0]  ^= written[5];
    state[1]  += rotl64(written[6], 9);
    state[2]  ^= written[7];
    state[3]  += rotl64(written[0], 21);
    state[4]  ^= written[1];
    state[5]  += rotl64(written[2], 33);
    state[6]  ^= written[3];
    state[7]  += rotl64(written[4], 45);
    state[8]  += written[3];
    state[9]  ^= rotl64(written[4], 15);
    state[10] += written[5];
    state[11] ^= rotl64(written[6], 27);
    state[12] += written[7];
    state[13] ^= rotl64(written[0], 39);
    state[14] += written[1];
    state[15] ^= rotl64(written[2], 51);

    return {primary_index, written};
}

struct SecondaryResult { std::size_t line_index; Line written; bool forced_distinct; };

SecondaryResult SecondaryStep(State &state, unsigned char *scratchpad, std::uint64_t step,
                              const PrimaryResult &primary)
{
    const std::uint64_t secondary_seed =
        state[2] ^
        rotl64(state[7], 23) ^
        state[9] ^
        rotl64(state[14], 37) ^
        primary.written[step & 7] ^
        (step * CONSTANTS[3]);

    std::size_t secondary_index = static_cast<std::size_t>(secondary_seed & LINE_MASK);
    const bool forced_distinct = secondary_index == primary.line_index;
    if (forced_distinct)
        secondary_index ^= 1U;

    const Line memory = ReadLine(scratchpad, secondary_index);

    for (std::size_t j = 0; j < LINE_WORDS; ++j)
    {
        const std::uint64_t z =
            memory[j] +
            state[(j + 11) & 15] +
            (step ^ CONSTANTS[(j + 5) & 7]);
        state[j + 8] += rotl64(z, ROTATION_2[j]);
    }

    for (std::size_t j = 0; j < LINE_WORDS; ++j)
    {
        state[j] = rotl64(
            state[j] ^ memory[(j + 5) & 7] ^ state[j + 8],
            ROTATION_1[j]);
    }

    Line written{};
    for (std::size_t j = 0; j < LINE_WORDS; ++j)
    {
        written[j] =
            memory[j] +
            state[j] +
            rotl64(state[j + 8], ROTATION_1[(j + 2) & 7]) +
            (step * CONSTANTS[(j + 6) & 7]);
    }

    WriteLine(scratchpad, secondary_index, written);

    state[0]  += written[7];
    state[1]  ^= rotl64(written[0], 13);
    state[2]  += written[1];
    state[3]  ^= rotl64(written[2], 25);
    state[4]  += written[3];
    state[5]  ^= rotl64(written[4], 35);
    state[6]  += written[5];
    state[7]  ^= rotl64(written[6], 49);
    state[8]  ^= written[2];
    state[9]  += rotl64(written[3], 17);
    state[10] ^= written[4];
    state[11] += rotl64(written[5], 29);
    state[12] ^= written[6];
    state[13] += rotl64(written[7], 43);
    state[14] ^= written[0];
    state[15] += rotl64(written[1], 55);

    return {secondary_index, written, forced_distinct};
}

inline void CrossLaneMix(State &state, std::uint64_t step)
{
    state[0] ^= step;
    state[8] += step * CONSTANTS[2];
    MercaARXRound(state);
    MercaARXRound(state);
}

// ---------------------------------------------------------------------------
// Checkpoint (SHA3-512)
// ---------------------------------------------------------------------------

void Checkpoint(State &state, std::uint64_t step,
                const PrimaryResult &primary, const SecondaryResult &secondary)
{
    unsigned char digest[64];
    {
        Sha3_512 h;
        const char *domain = "MercaHash-v2/checkpoint";
        h.write(domain, sizeof("MercaHash-v2/checkpoint") - 1);
        unsigned char step_bytes[8];
        WriteLE64(step_bytes, step);
        h.write(step_bytes, 8);
        WriteLE64(step_bytes, primary.line_index);
        h.write(step_bytes, 8);
        WriteLE64(step_bytes, secondary.line_index);
        h.write(step_bytes, 8);
        for (const std::uint64_t value : state)
        {
            WriteLE64(step_bytes, value);
            h.write(step_bytes, 8);
        }
        for (const std::uint64_t value : primary.written)
        {
            WriteLE64(step_bytes, value);
            h.write(step_bytes, 8);
        }
        for (const std::uint64_t value : secondary.written)
        {
            WriteLE64(step_bytes, value);
            h.write(step_bytes, 8);
        }
        h.finalize(digest);
    }

    for (std::size_t j = 0; j < LINE_WORDS; ++j)
    {
        const std::uint64_t value = ReadLE64(digest + j * 8);
        state[j] ^= value;
        const std::uint64_t rotated =
            rotl64(ReadLE64(digest + ((j + 3) & 7) * 8), CHECKPOINT_ROTATION[j]);
        state[j + 8] += rotated;
    }

    MercaARXRound(state);
}

// ---------------------------------------------------------------------------
// MixScratchpad (16384 steps)
// ---------------------------------------------------------------------------

void MixScratchpad(State &state, unsigned char *scratchpad)
{
    for (std::uint64_t step = 1; step <= V2_MIX_STEPS; ++step)
    {
        const PrimaryResult primary = PrimaryStep(state, scratchpad, step);
        if (step % SECONDARY_INTERVAL == 0)
        {
            const SecondaryResult secondary = SecondaryStep(state, scratchpad, step, primary);
            if (step % CROSS_LANE_INTERVAL == 0)
                CrossLaneMix(state, step);
            if (step % CHECKPOINT_INTERVAL == 0)
                Checkpoint(state, step, primary, secondary);
        }
    }
}

// ---------------------------------------------------------------------------
// FinalSample (256 reads)
// ---------------------------------------------------------------------------

void FinalSample(State &state, const unsigned char *scratchpad)
{
    for (std::uint64_t sample = 0; sample < FINAL_READS; ++sample)
    {
        const std::uint64_t sample_seed =
            state[0] ^
            rotl64(state[5], 17) ^
            state[10] ^
            rotl64(state[15], 41) ^
            (sample * CONSTANTS[0]);

        const std::size_t sample_index = static_cast<std::size_t>(sample_seed & LINE_MASK);
        const Line memory = ReadLine(scratchpad, sample_index);

        for (std::size_t j = 0; j < LINE_WORDS; ++j)
        {
            const std::uint64_t x =
                memory[j] ^
                rotl64(state[j + 8], ROTATION_1[j]) ^
                (sample + CONSTANTS[j]);
            state[j] += x;
        }

        for (std::size_t j = 0; j < LINE_WORDS; ++j)
        {
            state[j + 8] = rotl64(
                state[j + 8] ^ state[j] ^ memory[(j + 3) & 7],
                ROTATION_2[j]);
        }

        state[0] ^= static_cast<std::uint64_t>(sample_index);
        state[8] += rotl64(static_cast<std::uint64_t>(sample_index), 29);

        if ((sample + 1) % 16 == 0)
            MercaARXRound(state);
    }
}

// ---------------------------------------------------------------------------
// FinalizeHash (SHA3-256)
// ---------------------------------------------------------------------------

void FinalizeHash(const State &state, const unsigned char *header, unsigned char *output)
{
    unsigned char digest[32];
    {
        Sha3_256 h;
        const char *domain = "MercaHash-v2/final";
        h.write(domain, sizeof("MercaHash-v2/final") - 1);
        h.write(header, 80);
        for (const std::uint64_t value : state)
        {
            unsigned char v[8];
            WriteLE64(v, value);
            h.write(v, 8);
        }
        h.finalize(digest);
    }
    std::memcpy(output, digest, 32);
}

// ---------------------------------------------------------------------------
// HashV2 entry point
// ---------------------------------------------------------------------------

void HashV2(const unsigned char *header, unsigned char *scratchpad,
            unsigned char *output)
{
    State state = InitialState(header);
    FillScratchpad(state, scratchpad);
    BindScratchpad(state, scratchpad);
    MixScratchpad(state, scratchpad);
    FinalSample(state, scratchpad);
    FinalizeHash(state, header, output);
}

// ---------------------------------------------------------------------------
// Stratum hash function entry point (thread-safe, static scratchpad)
// ---------------------------------------------------------------------------

static std::mutex g_scratchpad_mutex;
static unsigned char *g_scratchpad = nullptr;

extern "C" void mercahash_hash(const char *input, char *output, uint32_t len)
{
    if (len != 80)
        throw std::invalid_argument("mercahash: header must be 80 bytes");

    std::lock_guard<std::mutex> lock(g_scratchpad_mutex);
    if (!g_scratchpad)
    {
        g_scratchpad = new unsigned char[SCRATCHPAD_BYTES];
    }

    HashV2(reinterpret_cast<const unsigned char *>(input),
           g_scratchpad,
           reinterpret_cast<unsigned char *>(output));
}

} // namespace
