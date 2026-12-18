-- Mercatura (MCA) — MercaHash V2 PoW. Mainnet launched 2026-12-01.
-- Difficulty reported on the Bitcoin scale; 100-block maturity.
-- Expire the algo and coin list caches after applying this migration.
INSERT INTO `algos` (`name`, `color`, `speedfactor`, `port`, `visible`, `powlimit_bits`)
SELECT 'mercahash', '#5b2cbf', 1, 3655, 1, 32
WHERE NOT EXISTS (SELECT 1 FROM `algos` WHERE `name` = 'mercahash');

-- Configure the node's RPC credentials and pool wallet before enabling mining.
INSERT INTO `coins`
  (`name`, `symbol`, `algo`, `rpcencoding`, `reward`, `price`, `enable`,
   `visible`, `auto_exchange`, `installed`, `auto_ready`, `rpchost`, `rpcport`,
   `rpccurl`, `hasgetinfo`, `hassubmitblock`, `usesegwit`, `auxpow`, `block_time`,
   `mature_blocks`, `powlimit_bits`, `link_site`, `link_github`, `link_explorer`)
SELECT 'Mercatura', 'MCA', 'mercahash', 'POW', 0, 0, 0,
   0, 0, 0, 0, '127.0.0.1', 27776,
   1, 1, 1, 1, 0, 150,
   100, 32, 'https://mercaturacore.com/', 'https://github.com/Mercatura-Core/Mercatura-Core',
   'https://explorer.mercaturacore.com/'
WHERE NOT EXISTS (SELECT 1 FROM `coins` WHERE `symbol` = 'MCA');
