<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

require(__DIR__ . '/_base.php');

require(BASE_PATH . 'vendor/autoload.php');
require(BASE_PATH . 'kernel/Helper.php');

use App\Model\Commodity;
use App\Plugin\ThreadManager\Runtime\Bootstrap;
use App\Plugin\ThreadManager\Runtime\Database\Pool;
use App\Plugin\ThreadManager\Runtime\Database\PoolTimeoutException;
use App\Plugin\ThreadManager\Service\Log;
use Illuminate\Database\Capsule\Manager as DB;
use Swoole\Coroutine;

$pass = 0; $fail = 0;
function sec(string $t): void { echo "\n\033[1m== {$t}\033[0m\n"; }
function ok(string $m): void  { global $pass; $pass++; echo "  \033[32m✔\033[0m {$m}\n"; }
function bad(string $m): void { global $fail; $fail++; echo "  \033[31mx\033[0m {$m}\n"; }
function inf(string $m): void { echo "    {$m}\n"; }

Log::configure(Log::WARN, 'pooltest', false);

Swoole\Runtime::enableCoroutine(
    SWOOLE_HOOK_TCP | SWOOLE_HOOK_UNIX | SWOOLE_HOOK_SSL | SWOOLE_HOOK_TLS
    | SWOOLE_HOOK_SLEEP | SWOOLE_HOOK_STREAM_FUNCTION | SWOOLE_HOOK_STREAM_SELECT
    | SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_SOCKETS
);

sec('1. 安装');

Bootstrap::boot(Bootstrap::LEVEL_DB, 'pooltest');
Pool::install(['min' => 2, 'max' => 6, 'acquire_timeout' => 2.0, 'heartbeat' => 30.0]);
Pool::installed() ? ok('连接池已安装') : bad('安装失败');

inf('预算：' . Pool::checkBudget(4)['msg']);

Coroutine\run(function () use (&$pass, &$fail) {

    Pool::start(fn() => true);

    sec('2. 透明性：普通框架代码自动走池');

    $n = Commodity::query()->count();
    ok("Eloquent 模型查询正常（commodity {$n} 条）");

    $conn = DB::connection();
    get_class($conn) === \App\Plugin\ThreadManager\Runtime\Database\TaskConnection::class
        ? ok('DB::connection() 返回的是池化连接 TaskConnection')
        : bad('DB:: 门面没走池：' . get_class($conn));

    $mConn = (new Commodity())->getConnection();
    get_class($mConn) === \App\Plugin\ThreadManager\Runtime\Database\TaskConnection::class
        ? ok('Eloquent 模型拿到的也是池化连接')
        : bad('模型没走池：' . get_class($mConn));

    $a = spl_object_id(DB::connection());
    $b = spl_object_id((new Commodity())->getConnection());
    $a === $b
        ? ok('同一协程内 DB:: 门面与模型共用同一条连接')
        : bad("同协程内拿到两条不同连接（{$a} vs {$b}）");

    sec('3. 协程隔离与并发');

    $ids = [];
    $t0 = microtime(true);
    $wg = new Coroutine\WaitGroup();
    for ($i = 0; $i < 4; $i++) {
        $wg->add();
        go(function () use ($i, &$ids, $wg) {
            try {
                $ids[$i] = spl_object_id(DB::connection()->getPdo());
                DB::connection()->select('SELECT SLEEP(1)');
            } finally {
                $wg->done();
            }
        });
    }
    $wg->wait();
    $elapsed = microtime(true) - $t0;

    count(array_unique($ids)) === 4
        ? ok('4 个协程各自拿到独立的 PDO')
        : bad('PDO 没隔离：' . json_encode(array_values($ids)));

    inf(sprintf('4 协程各 SLEEP(1) 墙钟 %.2fs', $elapsed));
    $elapsed < 2.0
        ? ok('池化查询确实并发（不是串行队列）')
        : bad(sprintf('%.2fs ≈ 串行', $elapsed));

    Coroutine::sleep(0.1);
    $st = Pool::stats();
    inf('池状态：' . json_encode($st));
    $st['idle'] > 0 ? ok('协程结束后连接已归还（idle>0）') : bad('连接没归还，idle=0');

    sec('4. 事务');

    $before = Pool::stats()['tx_leaks'];

    $r = DB::transaction(function () {
        return Commodity::query()->count();
    });
    is_int($r) ? ok('DB::transaction() 正常提交') : bad('事务返回异常');

    DB::transaction(function () {
        DB::transaction(function () {
            Commodity::query()->count();
        });
    });
    ok('嵌套事务（savepoint）正常');

    try {
        DB::transaction(function () {
            Commodity::query()->count();
            throw new RuntimeException('故意失败');
        });
        bad('异常没有向外抛');
    } catch (RuntimeException $e) {
        DB::connection()->transactionLevel() === 0
            ? ok('异常后事务层级归零（vendor 自动回滚）')
            : bad('事务层级没归零：' . DB::connection()->transactionLevel());
    }

    go(function () {
        DB::beginTransaction();
        Commodity::query()->count();

    });
    Coroutine::sleep(0.2);
    $after = Pool::stats()['tx_leaks'];
    $after > $before
        ? ok("协程带着未提交事务结束时被检测并回滚（tx_leaks {$before} -> {$after}）")
        : bad('未提交事务没有被检测到');

    sec('5. 池耗尽的行为');

    $timeouts = 0;
    $peak = 0;
    $wg2 = new Coroutine\WaitGroup();
    for ($i = 0; $i < 10; $i++) {
        $wg2->add();
        go(function () use (&$timeouts, &$peak, $wg2) {
            try {
                DB::connection()->select('SELECT SLEEP(2.5)');

                $peak = max($peak, Pool::stats()['created']);
            } catch (PoolTimeoutException $e) {
                $timeouts++;
            } catch (\Throwable $e) {

            } finally {
                $wg2->done();
            }
        });
    }
    $wg2->wait();
    $timeouts > 0
        ? ok("池耗尽时抛出带诊断信息的 PoolTimeoutException（{$timeouts} 次），没有静默突破 max")
        : inf('（本轮没触发超时，说明连接周转足够快）');

    $st = Pool::stats();

    ($peak > 0 && $peak <= $st['max'])
        ? ok("并发建连期间峰值未突破上限（{$peak}/{$st['max']}）")
        : bad("并发建连突破了 max：峰值 {$peak}/{$st['max']}");
    $st['created'] <= $st['max']
        ? ok("已创建连接数未超过上限（{$st['created']}/{$st['max']}）")
        : bad("突破了 max：{$st['created']}/{$st['max']}");

    sec('6. 跨协程 / 归还后使用的绊线');

    $leaked = null;
    go(function () use (&$leaked) {
        $leaked = DB::connection();
    });
    Coroutine::sleep(0.1);

    try {
        $leaked->select('select 1');
        bad('归还后继续使用没有被拦住（会导致报文交错且被 illuminate 掩盖成"重连重试"）');
    } catch (\App\Plugin\ThreadManager\Runtime\Database\CrossCoroutineConnectionException $e) {
        ok('归还后继续使用被拦下并抛出明确异常');
    }

    $held = null;
    $ch = new Coroutine\Channel(1);
    go(function () use (&$held, $ch) {
        $held = DB::connection();
        $ch->push(1);
        Coroutine::sleep(1.0);
    });
    $ch->pop();

    $caught = false;
    go(function () use (&$held, &$caught) {
        try {
            $held->select('select 1');
        } catch (\App\Plugin\ThreadManager\Runtime\Database\CrossCoroutineConnectionException $e) {
            $caught = true;
        } catch (\Throwable $e) {
        }
    });
    Coroutine::sleep(0.2);
    $caught
        ? ok('持有期间被另一个协程使用，同样被拦下')
        : bad('跨协程并发使用没有被拦住');

    sec('7. 归还时的会话重置');

    go(function () {
        DB::connection()->getPdo()->exec('SET SESSION TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    });
    Coroutine::sleep(0.2);

    $iso = null;
    go(function () use (&$iso) {
        $row = DB::connection()->select('SELECT @@transaction_isolation AS v');
        $iso = $row[0]->v ?? null;
    });
    Coroutine::sleep(0.2);

    inf('复用连接上的隔离级别：' . var_export($iso, true));
    ($iso === 'REPEATABLE-READ')
        ? ok('归还时会话被重置，SERIALIZABLE 没有泄漏给下一个使用者')
        : bad('会话没被重置，隔离级别泄漏了：' . var_export($iso, true));

    Pool::shutdown();
});

sec('结论');
echo "  通过 {$pass} · 失败 {$fail}\n\n";
exit($fail > 0 ? 1 : 0);
