-- Enable automatic sell routing for SafeTrade/NonKYC USDT coins.
--
-- Prerequisites checked before applying:
--   - coin enabled, auto_exchange enabled
--   - selected market exists (safetrade/nonkyc USDT), not disabled/deleted
--   - deposit_address configured on selected market
--
-- This enables actual automatic selling (dontsell=0) and pins coin.market to
-- the selected exchange market name used by getBestMarket().
-- sellthreshold left unchanged as a safety guard.
--
-- Applied on 2026-12-08.
UPDATE `coins`
SET `market` = 'nonkyc USDT', `dontsell` = 0
WHERE `symbol` IN ('LRS', 'SCASH', 'EVR', 'LAX', 'ZANO')
  AND `enable` = 1;

-- After applying, monitor the next sell cycle/logs. No stratum rebuild needed.
