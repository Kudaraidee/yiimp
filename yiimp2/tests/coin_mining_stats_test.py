#!/usr/bin/env python3
"""Exercise the production stats SQL offline, independent of wallet/RPC access."""
import json
import pathlib
import sqlite3
import subprocess

helper = pathlib.Path(__file__).resolve().parents[1] / "components/CoinMiningStats.php"
php = "require " + json.dumps(str(helper)) + ";"
sql = subprocess.check_output(
    ["php", "-r", php + "echo app\\components\\CoinMiningStats::query();"], text=True
)
db = sqlite3.connect(":memory:")
db.row_factory = sqlite3.Row
db.executescript("""
CREATE TABLE coins(id INTEGER PRIMARY KEY, symbol TEXT, algo TEXT, enable INT, visible INT, auto_ready INT);
CREATE TABLE workers(id INTEGER PRIMARY KEY, userid INT, algo TEXT, pid INT, password TEXT);
CREATE TABLE stratums(pid INTEGER PRIMARY KEY, algo TEXT, symbol TEXT);
CREATE TABLE shares(id INTEGER PRIMARY KEY, workerid INT, coinid INT, algo TEXT, valid INT, time INT);
CREATE TABLE accounts(id INTEGER PRIMARY KEY, coinid INT);
INSERT INTO coins VALUES
(10,'SCASH','randomscash',1,1,1), (16,'ZANO','progpowz',1,1,1),
(31,'A','scrypt',1,1,1), (32,'B','scrypt',1,1,1),
(99,'HIDDEN','randomscash',1,0,1), (98,'DISABLED','randomscash',0,1,1);
INSERT INTO stratums VALUES (100,'randomscash','SCASH'),(200,'progpowz','ZANO'),
(300,'scrypt',NULL),(301,'scrypt','A');
INSERT INTO accounts VALUES(18,9),(25,10),(26,9);
INSERT INTO workers VALUES
(1,18,'randomscash',100,'c=USDT'), (2,18,'randomscash',100,NULL),
(3,18,'progpowz',200,'c=USDT,m=solo'), (4,25,'randomscash',100,'c=SCASH'),
(10,18,'scrypt',300,'c=USDT'), (11,25,'scrypt',300,'c=USDT,m=solo'),
(12,18,'scrypt',300,'c=USDT'), (13,18,'scrypt',300,'c=USDT'),
(14,18,'scrypt',301,'c=USDT'), (15,18,'sha256',301,'c=USDT'),
(16,26,'randomscash',0,'c=USDT');
INSERT INTO shares VALUES
(1,10,32,'scrypt',1,950), (2,10,31,'scrypt',1,980), (3,10,32,'scrypt',0,990),
(4,11,32,'scrypt',1,980), (5,11,31,'scrypt',1,960),
(6,13,31,'scrypt',1,800), (7,14,32,'scrypt',1,990),
(8,99,31,'scrypt',1,995), (9,15,31,'scrypt',1,995);
""")
checks = 0


def check(ok, message):
    global checks
    assert ok, message
    checks += 1


def stats():
    return {r["coinid"]: dict(r) for r in db.execute(sql, {"since": 900})}


rows = stats()
check(rows[10]["miners"] == 3 and rows[10]["workers"] == 4,
      "USDT and native payout users count toward the coin they mine")
check(rows[16]["miners"] == 1 and rows[16]["workers"] == 1,
      "One account mining two algorithms is counted on each actual coin")
check(rows[10]["workers_shared"] == 4 and rows[10]["workers_solo"] == 0,
      "Null password workers remain part of shared mining")
check(rows[16]["workers_solo"] == 1 and rows[16]["workers_shared"] == 0,
      "Solo and shared counts are independent of payout currency")
check(rows[31]["workers"] == 2 and rows[32]["workers"] == 1,
      "Multi-coin algorithms use the latest valid share or current bound Stratum")
check(rows[31]["miners"] == 1 and rows[32]["miners"] == 1,
      "Repeated workers and shares do not duplicate miners")
check(15 not in rows and set(rows) == {10, 16, 31, 32},
      "Missing, old, invalid and wrong-algorithm evidence does not invent activity")
check(sum(r["workers"] for r in rows.values()) == 8,
      "Ambiguous workers are excluded and disconnected workers are not resurrected")
db.execute("UPDATE accounts SET coinid=16 WHERE id=18")
check(stats() == rows, "Changing payout coin must not move mining statistics")
for r in rows.values():
    check(r["workers_shared"] + r["workers_solo"] == r["workers"],
          "Shared plus solo equals total workers")
normalized = subprocess.check_output(
    ["php", "-r", php + "echo json_encode(app\\components\\CoinMiningStats::index(json_decode(stream_get_contents(STDIN),true)));"],
    input=json.dumps([{k: str(v) for k, v in r.items()} for r in rows.values()]), text=True
)
check(all(type(v) is int for r in json.loads(normalized).values() for v in r.values()),
      "API count fields remain JSON integers")
db.execute("DELETE FROM workers")
check(stats() == {}, "No active workers yields no coin activity")
print(f"OK: {checks} coin mining statistics checks")
