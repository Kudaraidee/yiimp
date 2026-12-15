-- Nember Core reports difficulty on the Bitcoin scale and has 100-block maturity.
-- Expire the algo and coin list caches after applying this migration.
INSERT INTO `algos` (`name`, `color`, `speedfactor`, `port`, `visible`, `powlimit_bits`)
SELECT 'emberpow', '#dc7952', 1, 3654, 1, 32
WHERE NOT EXISTS (SELECT 1 FROM `algos` WHERE `name` = 'emberpow');

-- Configure the node's RPC credentials and pool wallet before enabling mining.
INSERT INTO `coins`
  (`name`, `symbol`, `algo`, `rpcencoding`, `reward`, `price`, `enable`,
   `visible`, `auto_exchange`, `installed`, `auto_ready`, `rpchost`, `rpcport`,
   `rpccurl`, `hasgetinfo`, `hassubmitblock`, `usesegwit`, `auxpow`, `block_time`,
   `mature_blocks`, `powlimit_bits`, `link_site`, `link_github`, `link_explorer`)
SELECT 'Nember', 'NEMB', 'emberpow', 'POW', 0, 0, 0,
   0, 0, 0, 0, '127.0.0.1', 6361,
   1, 1, 1, 1, 0, 60,
   100, 32, 'https://nember.org/', 'https://github.com/nember-coin/nember',
   'https://explorer.nember.org/'
WHERE NOT EXISTS (SELECT 1 FROM `coins` WHERE `symbol` = 'NEMB');
