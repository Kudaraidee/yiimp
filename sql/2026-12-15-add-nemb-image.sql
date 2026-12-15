-- Nember (NEMB) coin icon: https://miningpoolstats.stream/ico/nember.webp
-- Keep the WebP file extension so the web server serves the correct media type.
UPDATE `coins`
SET `image` = '/images/coin-NEMB.webp'
WHERE `symbol` = 'NEMB';

-- After applying, expire yaamp_coin_list and api_status (raw + md5 keys).
