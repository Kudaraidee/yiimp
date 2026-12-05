<?php
namespace app\services;

use Yii;

/** Native USDT snapshots, independent of trading and BTC-equivalent balances. */
class ExchangeBalanceService
{
    public static function normalise(mixed $available, mixed $locked, bool $includesLocked = false): ?array
    {
        $values = [];
        foreach ([$available,$locked] as $value) {
            if (is_float($value) && is_finite($value)) $value = number_format($value,18,'.','');
            if (!is_string($value) && !is_int($value)) return null;
            $value = trim((string)$value);
            if (!preg_match('/^\d{1,30}(?:\.\d{1,18})?$/D',$value)) return null;
            $values[] = bcadd($value,'0',18);
        }
        [$available,$locked] = $values;
        if ($includesLocked) {
            if (bccomp($available,$locked,18) < 0) return null;
            $available = bcsub($available,$locked,18);
        }
        return ['available'=>$available,'locked'=>$locked,'total'=>bcadd($available,$locked,18)];
    }

    public function storeUsdt(string $exchange, array $balance): bool
    {
        if (!preg_match('/^[a-z0-9_-]{1,40}$/D',$exchange)) return false;
        $normal = self::normalise($balance['available'] ?? null,$balance['locked'] ?? null,(bool)($balance['includes_locked'] ?? false));
        if ($normal === null) return false; // Do not overwrite the last good snapshot with missing/invalid data.
        $normal['updated_at'] = time();
        Yii::$app->settings->set($exchange.'-usdt_balance_snapshot',json_encode($normal,JSON_THROW_ON_ERROR));
        return true;
    }

    public function usdtForExchanges(array $names): array
    {
        $result = [];
        foreach ($names as $name) {
            $result[$name] = null;
            $raw = Yii::$app->settings->get($name.'-usdt_balance_snapshot');
            if (!is_string($raw)) continue;
            $snapshot = json_decode($raw,true);
            if (!is_array($snapshot) || !is_int($snapshot['updated_at'] ?? null) ||
                $snapshot['updated_at'] <= 0 || $snapshot['updated_at'] > time()+300) continue;
            $balance = self::normalise($snapshot['available'] ?? null,$snapshot['locked'] ?? null);
            if ($balance === null) continue;
            $result[$name] = $balance + ['updated_at'=>$snapshot['updated_at'],'stale'=>time()-$snapshot['updated_at'] > 900];
        }
        return $result;
    }
}
