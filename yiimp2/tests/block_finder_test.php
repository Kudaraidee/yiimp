<?php
// Standalone wallet-history import regression; no database, RPC or payments.
require dirname(__DIR__, 2) . '/web/yaamp/core/backend/blocks.php';

#[AllowDynamicProperties]
class db_blocks
{
    public $userid = null;
    public $workerid = null;
    public $solo = null;
    public function save() { $GLOBALS['saved'][] = clone $this; return true; }
}
#[AllowDynamicProperties]
class FinderCoin
{
    public function save() { return true; }
}
class WalletRPC
{
    public function __construct($coin) {}
    public function listsinceblock($hash) { return ['transactions' => [[
        'blockhash' => str_repeat('a', 64), 'time' => time() - 60,
        'category' => 'immature', 'amount' => 50, 'confirmations' => 1,
    ]]]; }
    public function getblock($hash) { return ['height' => 158181, 'difficulty' => 0.76, 'nonce' => 1]; }
}
function getdbolist($table, ...$args) { return $table === 'db_coins' ? [$GLOBALS['coin']] : []; }
function getdbosql($table, ...$args) { return $GLOBALS['existing']; }
function getdbo($table, $id) { return $GLOBALS['coin']; }
function getdbocount(...$args) { return 0; }
function dboscalar(...$args) { return 0; } // No reward distribution in this fixture.
function dbolist($sql, ...$args)
{
    ++$GLOBALS['guesses'];
    return [['userid' => 5, 'workerid' => 99]]; // Old, high assigned difficulty share.
}
function dborun(...$args) { throw new RuntimeException('Unexpected accounting write'); }
function hash_to_difficulty(...$args) { return 0.001; }
function arraySafeVal($array, $key, $default = null) { return $array[$key] ?? $default; }
function debuglog(...$args) {}
function screenlog(...$args) {}
function controller()
{
    return (object) ['memcache' => new class {
        public function add_monitoring_function(...$args) {}
    }];
}
function checkFinder($ok, $message)
{
    if (!$ok) throw new RuntimeException($message);
    ++$GLOBALS['checks'];
}

$coin = new FinderCoin;
foreach (['id'=>10,'symbol'=>'SCASH','algo'=>'randomscash','rpcencoding'=>'','lastblock'=>'','hasmasternodes'=>false,'name'=>'Satoshicash','difficulty'=>0.76,'auto_exchange'=>1,'price'=>0] as $key=>$value) $coin->$key=$value;
$saved=[]; $existing=null; $guesses=0; $checks=0;
BackendBlockFind2(10);
checkFinder(count($saved) === 1, 'Wallet-discovered reward must still be recorded');
checkFinder($saved[0]->userid === null && $saved[0]->workerid === null, 'Old shares must not invent a block finder');
checkFinder($guesses === 0, 'Finder must not be inferred from assigned or achieved share difficulty');
checkFinder($saved[0]->amount === 50 && $saved[0]->category === 'immature', 'Reward and status must be retained');

$existing=(object)['id'=>82,'userid'=>18,'workerid'=>3299];
$saved=[];
BackendBlockFind2(10);
checkFinder($saved === [], 'Wallet scan must not replace an existing Stratum block');
checkFinder($existing->userid === 18 && $existing->workerid === 3299, 'Known submitter must remain unchanged');
echo "OK: {$checks} block finder checks\n";
