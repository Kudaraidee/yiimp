# fdcx-hash

FDCX's proof-of-work hash. Vendored from Iron Fish's FishHash and modified here.

- Upstream: https://github.com/iron-fish/fish-hash
- License: MPL-2.0, as FishHash is in the main Iron Fish codebase (https://github.com/iron-fish/ironfish) and the
  `fish_hash` crate; modifications to these files remain MPL-2.0. Full text in [LICENSE](LICENSE).
- FDCX modifications: Copyright (c) 2026 FearDC Team.
- Bundles BLAKE3 and Keccak under `3rdParty/`.

Local changes:
- Renamed the `FishHash` namespace/API/files to `FDCXHash` / `fdcxhash.*`.
- Coin-specific light-cache seed.
- Build: `FDCXHash.cpp` compiles as C++, `3rdParty/*.c` as C (project enables both languages); `blake3.c` guards the `blake3_neon.c` include behind `BLAKE3_USE_NEON` to build on non-ARM.
- Symbol prefixes to avoid collisions inside the yiimp stratum binary: the
  vendored Keccak entry point is `fdcxhash_keccak` (cryptonight already owns
  `keccak`) and every BLAKE3 identifier is `fdcxhash_blake3_*` (the shared
  `third_party/blake3` copy used by XelisV2 already owns `blake3_*`).
