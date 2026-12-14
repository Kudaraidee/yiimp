<?php
namespace app\components;

/** Mining activity belongs to the mined coin, independently of payout currency. */
final class CoinMiningStats
{
    public const SHARE_WINDOW = 300;

    public static function query(): string
    {
        // A single-coin Stratum binding is authoritative, including a worker
        // that has not submitted its first share. Multi-coin instances use the
        // latest valid share. Only fall back to the algorithm if it identifies
        // exactly one available coin; otherwise leave the worker unassigned.
        return <<<'SQL'
SELECT M.coinid, COUNT(DISTINCT M.userid) AS miners, COUNT(*) AS workers,
       SUM(CASE WHEN M.is_solo=0 THEN 1 ELSE 0 END) AS workers_shared,
       SUM(CASE WHEN M.is_solo=1 THEN 1 ELSE 0 END) AS workers_solo
FROM (
    SELECT W.userid,
           CASE WHEN COALESCE(W.password, '') LIKE '%m=solo%' THEN 1 ELSE 0 END AS is_solo,
           COALESCE(
               (SELECT MIN(C.id) FROM stratums T JOIN coins C ON C.algo=T.algo AND C.symbol=T.symbol
                WHERE T.pid=W.pid AND T.algo=W.algo HAVING COUNT(*)=1),
               (SELECT S.coinid FROM shares S
                WHERE S.workerid=W.id AND S.algo=W.algo AND S.valid=1 AND S.coinid>0 AND S.time>=:since
                ORDER BY S.time DESC, S.id DESC LIMIT 1),
               (SELECT MIN(C.id) FROM coins C
                WHERE C.algo=W.algo AND C.enable=1 AND C.visible=1 AND C.auto_ready=1
                HAVING COUNT(*)=1)
           ) AS coinid
    FROM workers W
) M
WHERE M.coinid IS NOT NULL
GROUP BY M.coinid
SQL;
    }

    public static function emptyCounts(): array
    {
        return ['miners' => 0, 'workers' => 0, 'workers_shared' => 0, 'workers_solo' => 0];
    }

    public static function index(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $counts = self::emptyCounts();
            foreach ($counts as $field => $_) $counts[$field] = (int) ($row[$field] ?? 0);
            $result[(int) $row['coinid']] = $counts;
        }
        return $result;
    }
}
