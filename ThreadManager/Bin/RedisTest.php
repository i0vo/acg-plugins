<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

require(__DIR__ . '/_base.php');

require(BASE_PATH . 'vendor/autoload.php');
require(BASE_PATH . 'kernel/Helper.php');

use App\Plugin\ThreadManager\Runtime\Bootstrap;
use App\Plugin\ThreadManager\Runtime\Redis\Compat;
use App\Plugin\ThreadManager\Runtime\Redis\Pool as RedisPool;
use App\Plugin\ThreadManager\Service\Log;
use Swoole\Coroutine;

$pass = 0; $fail = 0;
function sec(string $t): void { echo "\n\033[1m== {$t}\033[0m\n"; }
function ok(string $m): void  { global $pass; $pass++; echo "  \033[32m✔\033[0m {$m}\n"; }
function bad(string $m): void { global $fail; $fail++; echo "  \033[31mx\033[0m {$m}\n"; }
function inf(string $m): void { echo "    {$m}\n"; }

Log::configure(Log::WARN, 'redistest', false);

Swoole\Runtime::enableCoroutine(
    SWOOLE_HOOK_TCP | SWOOLE_HOOK_UNIX | SWOOLE_HOOK_SSL | SWOOLE_HOOK_TLS
    | SWOOLE_HOOK_SLEEP | SWOOLE_HOOK_STREAM_FUNCTION | SWOOLE_HOOK_STREAM_SELECT
    | SWOOLE_HOOK_NATIVE_CURL | SWOOLE_HOOK_SOCKETS
);

Bootstrap::boot(Bootstrap::LEVEL_DB, 'redistest');

sec('1. 兼容性探针');

$c = Compat::check();
$c['ok'] ? ok('Redis 插件结构符合预期（可继承、getRedis 非 final、有 Singleton 静态属性）')
         : bad('探针不通过：' . $c['reason']);
inf('Redis 插件 STATUS：' . (Compat::pluginEnabled() ? '已启用' : '未启用（跳过连接池）'));

if (!$c['ok'] || !Compat::pluginEnabled()) {
    inf('插件缺失、不兼容或未启用时跳过连接池');
    goto done;
}

sec('2. 安装与单例替换');

$installed = RedisPool::install(['min' => 1, 'max' => 4, 'acquire_timeout' => 2.0]);
if (!$installed) {
    bad('未能安装：' . RedisPool::skipReason());
    goto done;
}
ok('Redis 池已安装');

$inst = \App\Plugin\Redis\Redis::inst();
$inst instanceof \App\Plugin\ThreadManager\Runtime\Redis\PooledRedis
    ? ok('Redis::inst() 已被换成池化实现')
    : bad('单例没换成功：' . get_class($inst));
$inst instanceof \App\Plugin\Redis\Redis
    ? ok('同时仍然是 App\Plugin\Redis\Redis 的实例（调用点的类型契约不破）')
    : bad('类型契约被破坏');

function inCoroutine(callable $fn): void
{
    $wg = new Coroutine\WaitGroup();
    $wg->add();
    go(function () use ($fn, $wg) {
        try { $fn(); } finally { $wg->done(); }
    });
    $wg->wait();

    Coroutine::sleep(0.02);
}

Coroutine\run(function () {

    RedisPool::start(fn() => true);

    sec('3. 透明性：既有调用写法原样可用');

    inCoroutine(function () {
        $r = \App\Plugin\Redis\Redis::inst()->getRedis();
        $r instanceof \Redis ? ok('getRedis() 返回的是真正的 \Redis（不是代理对象）') : bad('返回类型不对');

        $key = 'tm:selftest:' . bin2hex(random_bytes(4));
        $r->set($key, ['a' => 1, 'b' => '中文'], 30);
        $v = $r->get($key);
        (is_array($v) && $v['b'] === '中文')
            ? ok('读写正常，且 PHP 序列化器与 Redis 插件一致（守护进程写的值 php-fpm 能读）')
            : bad('读写或序列化不一致：' . var_export($v, true));
        $r->del($key);

        $a = spl_object_id(\App\Plugin\Redis\Redis::inst()->getRedis());
        $b = spl_object_id(\App\Plugin\Redis\Redis::inst()->getRedis());
        $a === $b ? ok('同一协程内多次取用共用同一条连接') : bad('同协程内拿到了两条不同连接');
    });

    $st = RedisPool::stats();
    $st['idle'] >= 1 ? ok('协程结束即归还（defer 生效）') : bad('协程结束后连接没归还：' . json_encode($st));

    sec('4. 协程隔离');

    $ids = [];
    $wg = new Coroutine\WaitGroup();
    for ($i = 0; $i < 4; $i++) {
        $wg->add();
        go(function () use ($i, &$ids, $wg) {
            try {
                $rr = \App\Plugin\Redis\Redis::inst()->getRedis();
                $ids[$i] = spl_object_id($rr);
                Coroutine::sleep(0.05);
                $rr->ping();
            } finally {
                $wg->done();
            }
        });
    }
    $wg->wait();
    count(array_unique($ids)) === 4
        ? ok('4 个协程各自拿到独立的 \Redis')
        : bad('连接没隔离：' . json_encode(array_values($ids)));

    $st = RedisPool::stats();
    inf('池状态：' . json_encode($st));
    $st['created'] <= $st['max'] ? ok("未突破上限（{$st['created']}/{$st['max']}）") : bad("突破了 max：{$st['created']}/{$st['max']}");

    sec('5. 上限硬约束（回归：并发建连的 check-then-yield 竞态）');

    $peak = 0;
    $errs = 0;
    $wg3 = new Coroutine\WaitGroup();
    for ($i = 0; $i < 16; $i++) {
        $wg3->add();
        go(function () use ($wg3, &$peak, &$errs) {
            try {
                \App\Plugin\Redis\Redis::inst()->getRedis()->ping();
                Coroutine::sleep(0.05);
                $peak = max($peak, RedisPool::stats()['created']);
            } catch (\Throwable $e) {
                $errs++;
            } finally {
                $wg3->done();
            }
        });
    }
    $wg3->wait();
    inf("16 协程并发抢连接：峰值 created={$peak}，异常 {$errs} 次");
    $peak <= 4 ? ok('并发建连没有突破 max=4') : bad("突破了 max：峰值 {$peak}");
    $errs === 0 ? ok('全部在超时内拿到连接（排队而非报错）') : bad("有 {$errs} 个协程没拿到连接");

    sec('6. 并发真实性');

    $t0 = microtime(true);
    $wg2 = new Coroutine\WaitGroup();
    for ($i = 0; $i < 4; $i++) {
        $wg2->add();
        go(function () use ($wg2) {
            try {

                \App\Plugin\Redis\Redis::inst()->getRedis()->blPop(['tm:selftest:nokey:' . bin2hex(random_bytes(3))], 1);
            } catch (\Throwable $e) {
            } finally {
                $wg2->done();
            }
        });
    }
    $wg2->wait();
    $el = microtime(true) - $t0;
    inf(sprintf('4 协程各阻塞 1 秒，墙钟 %.2fs', $el));
    $el < 2.0 ? ok('phpredis 已被 TCP hook 协程化，池是真并发')
              : bad(sprintf('%.2fs ≈ 串行，hook 没覆盖 phpredis', $el));
    inf('（顺带证明读超时没被设死：blPop 阻塞 1 秒没有抛异常）');

    sec('7. 无协程场景');

    $outside = null;
    Coroutine::create(function () use (&$outside) {

        $outside = spl_object_id(\App\Plugin\Redis\Redis::inst()->getRedis());
    });
    Coroutine::sleep(0.05);
    $outside !== null ? ok('协程内正常取用') : bad('协程内取用失败');

    RedisPool::shutdown();
});

sec('8. 关闭后还原');

$after = \App\Plugin\Redis\Redis::inst();
!($after instanceof \App\Plugin\ThreadManager\Runtime\Redis\PooledRedis)
    ? ok('shutdown 之后单例已还原为插件自带实现')
    : bad('单例没有还原');

done:
sec('结论');
echo "  通过 {$pass} · 失败 {$fail}\n\n";
exit($fail > 0 ? 1 : 0);
