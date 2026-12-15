-- Nember (NEMB) coin icon: https://miningcrypto.online/images/coins/nemb.png
-- Store the original PNG locally for both frontends.
UPDATE `coins`
SET `image` = '/images/coin-NEMB.png'
WHERE `symbol` = 'NEMB';

-- After applying, expire yaamp_coin_list and api_status (raw + md5 keys).
