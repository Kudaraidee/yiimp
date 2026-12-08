-- Enable auto-exchange accounting for enabled coins that have an active,
-- non-deleted USDT market on SafeTrade or NonKYC.
--
-- This updates accounting/coin-selection flags only (auto_exchange=1).
-- It does NOT change dontsell, sellthreshold, market routing, or start any
-- sell/payout worker. Review deposit addresses and sell policy before enabling
-- automatic selling.
--
-- Applied on 2026-12-08.
UPDATE `coins` c
SET c.`auto_exchange` = 1
WHERE c.`enable` = 1
  AND c.`auto_exchange` = 0
  AND EXISTS (
      SELECT 1 FROM `markets` m
      WHERE m.`coinid` = c.`id`
        AND m.`base_coin` = 'USDT'
        AND m.`price` > 0
        AND m.`disabled` = 0
        AND m.`deleted` = 0
        AND (m.`name` LIKE 'safetrade%' OR m.`name` LIKE 'nonkyc%')
  );

-- After applying, expire short-lived caches (api_status / coin/algo lists) or
-- wait for TTL. No stratum rebuild required (DB/web/config only).
