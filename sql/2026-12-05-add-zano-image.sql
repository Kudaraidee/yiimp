-- Original Zano icon: https://miningpoolstats.stream/ico/zano.webp
-- Keep the WebP file extension so the web server serves the correct media type.
UPDATE `coins`
SET `image` = '/images/coin-ZANO.webp'
WHERE `symbol` = 'ZANO';

-- After applying, expire yaamp_coin_list and api_status (raw + md5 keys).
