-- Zano uses native JSON-RPC and 12 decimal atomic amounts, with raw PoW difficulty.
-- Apply after deploying the shared ZanoRPC adapter to both web applications.
INSERT INTO algos (name, color, speedfactor, port, visible, powlimit_bits)
SELECT 'progpowz', '#2879c4', 1, 3648, 1, 0
WHERE NOT EXISTS (SELECT 1 FROM algos WHERE name='progpowz');
UPDATE algos SET powlimit_bits=0 WHERE name='progpowz';
UPDATE coins SET installed=1, rpcencoding='ZANO', hasgetinfo=1,
    hassubmitblock=1, auxpow=0, usememorypool=0, block_time=120,
    mature_blocks=COALESCE(NULLIF(mature_blocks,0),60), powlimit_bits=0,
    reward_mul=COALESCE(NULLIF(reward_mul,0),1), auto_ready=0
WHERE symbol='ZANO' AND algo='progpowz';
