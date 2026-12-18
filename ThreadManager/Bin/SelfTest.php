<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

require(__DIR__ . '/_base.php');

require(BASE_PATH . 'vendor/autoload.php');
require(BASE_PATH . 'kernel/Helper.php');

use App\Plugin\ThreadManager\Runtime\Bootstrap;
use App\Plugin\ThreadManager\Runtime\Db;
use App\Plugin\ThreadManager\Runtime\StateReset;
use App\Plugin\ThreadManager\Service\Log;
use App\Plugin\ThreadManager\Service\Paths;

$pass = 0; $fail = 0;
function sec(string $t): void { echo "\n\033[1m== {$t}\033[0m\n"; }
function ok(string $m): void  { global $pass; $pass++; echo "  \033[32m✔\033[0m {$m}\n"; }
function bad(string $m): void { global $fail; $fail++; echo "  \033[31mx\033[0m {$m}\n"; }
function inf(string $m): void { echo "    {$m}\n"; }

Log::configure(Log::DEBUG, 'selftest', false);

sec('1. Bootstrap 到 full 级');

$t0 = microtime(true);
try {
    Bootstrap::boot(Bootstrap::LEVEL_FULL, 'selftest');
    ok(sprintf('boot(full) 完成，耗时 %.0fms，级别=%s', (microtime(true) - $t0) * 1000, Bootstrap::level()));
} catch (\Throwable $e) {
    bad('boot 失败: ' . get_class($e) . ': ' . $e->getMessage());
    echo $e->getTraceAsString() . "\n";
    goto done;
}

Bootstrap::level() === Bootstrap::LEVEL_FULL
    ? ok('达到 full 级（商店层可用）')
    : bad('只到了 ' . Bootstrap::level() . ' 级');

sec('2. 框架能力');

try {
    $n = \App\Model\Commodity::query()->count();
    ok("Eloquent 查询可用（commodity {$n} 条）");
} catch (\Throwable $e) {
    bad('Eloquent 失败: ' . $e->getMessage());
}

try {

    $shop = \Kernel\Container\Di::inst()->make(\App\Service\Shop::class);
    is_object($shop)
        ? ok('#[Bind]/#[Inject] 服务解析可用（' . get_class($shop) . '）')
        : bad('服务解析返回了非对象');
} catch (\Throwable $e) {
    bad('服务解析失败: ' . $e->getMessage());
}

try {
    $cfg = \App\Util\Plugin::getConfig('ThreadManager', false);
    isset($cfg['STATUS'])
        ? ok('Plugin::getConfig() 可用（本插件 STATUS=' . $cfg['STATUS'] . '）')
        : bad('读不到插件配置');
} catch (\Throwable $e) {
    bad('Plugin::getConfig 失败: ' . $e->getMessage());
}

try {
    $v = \App\Model\Config::get('shop_name');
    ok('App\Model\Config::get() 可用（shop_name=' . var_export($v, true) . '）');
} catch (\Throwable $e) {
    bad('Config::get 失败: ' . $e->getMessage());
}

sec('3. 钩子裁剪（守护进程里绝不能跑视图钩子）');

$container = \Kernel\Util\Plugin::$container['hook'] ?? [];
inf('剩余钩子点: ' . implode(' ', array_map(fn($p) => '0x' . dechex((int)$p), array_keys($container))));

$mustBeGone = [
    'ADMIN_VIEW_MENU' => \App\Consts\Hook::ADMIN_VIEW_MENU,
    'KERNEL_INIT' => \App\Consts\Hook::KERNEL_INIT,
    'HTTP_ROUTE_RESPONSE' => \App\Consts\Hook::HTTP_ROUTE_RESPONSE,
];
foreach ($mustBeGone as $name => $point) {
    isset($container[(int)$point])
        ? bad("{$name} 仍在钩子表里 —— 会污染 stdout 或触发 exit")
        : ok("{$name} 已裁掉");
}

ob_start();
hook(\App\Consts\Hook::ADMIN_VIEW_MENU);
$leak = (string)ob_get_clean();
$leak === ''
    ? ok('派发已裁剪的视图钩子无任何 stdout 输出')
    : bad('仍有 ' . strlen($leak) . ' 字节泄漏到 stdout');

$kept = isset($container[(int)\App\Consts\Hook::LANG_MISS]) || count($container) > 0;
$kept ? ok('业务钩子点保留正常') : inf('（当前站点没有业务钩子订阅方）');

sec('4. 重入 1000 轮（这是本层的核心指标）');

$before = memory_get_usage(true);
$err = null;
$checkEvery = 200;

try {
    for ($i = 1; $i <= 1000; $i++) {
        Bootstrap::betweenIterations('selftest');

        \App\Model\Commodity::query()->count();

        if ($i % $checkEvery === 0) {

            if (\Kernel\Annotation\Interceptor::$run !== []) {
                $err = "第 {$i} 轮：Interceptor::\$run 未被清空";
                break;
            }

            if (!\Kernel\Util\Context::has(\Kernel\Context\Interface\Request::class)) {
                $err = "第 {$i} 轮：Request 未重建";
                break;
            }
            inf(sprintf('  第 %4d 轮 内存 %.1f MB', $i, memory_get_usage(true) / 1048576));
        }
    }
} catch (\Throwable $e) {
    $err = get_class($e) . ': ' . $e->getMessage();
}

if ($err !== null) {
    bad('重入失败：' . $err);
} else {
    $after = memory_get_usage(true);
    $growth = ($after - $before) / 1048576;
    ok('1000 轮重入无异常');
    inf(sprintf('内存 %.1f MB -> %.1f MB（增长 %.2f MB）', $before / 1048576, $after / 1048576, $growth));
    $growth < 8
        ? ok(sprintf('内存平坦（增长 %.2f MB < 8 MB）', $growth))
        : bad(sprintf('内存增长 %.2f MB，疑似泄漏', $growth));
}

sec('5. 管理员改了插件配置，任务能否看到');

$file = BASE_PATH . 'app/Plugin/ThreadManager/Config/Config.php';
$orig = (string)file_get_contents($file);
try {
    $probe = '_selftest_' . bin2hex(random_bytes(4));
    file_put_contents($file, "<?php\ndeclare (strict_types=1);\n\nreturn [\n    'top' => '0',\n    'STATUS' => '0',\n    'probe' => '{$probe}',\n];\n");
    \App\Util\Opcache::invalidate($file);

    StateReset::run();
    $seen = \App\Util\Plugin::getConfig('ThreadManager', false)['probe'] ?? null;
    $seen === $probe
        ? ok('清扫 App\Util\File::$cache 之后能读到新配置（热重载的前提）')
        : bad('仍是旧配置：' . var_export($seen, true));
} catch (\Throwable $e) {
    bad('配置可见性测试异常: ' . $e->getMessage());
} finally {
    file_put_contents($file, $orig);
    \App\Util\Opcache::invalidate($file);
}

sec('6. 数据库保活');

Db::healthy() ? ok('Db::healthy() 通过') : bad('Db::healthy() 失败');
inf('wait_timeout=' . var_export(Db::serverVar('wait_timeout'), true)
    . '  max_connections=' . var_export(Db::serverVar('max_connections'), true));

$cfg = Db::config();
($cfg['options'][\PDO::ATTR_PERSISTENT] ?? null) === false
    ? ok('PDO::ATTR_PERSISTENT = false（ZTS 下必须关）')
    : bad('PERSISTENT 没关 —— 会绕过池的重连与健康检查');

sec('7. 运行态路径');

inf('runtime : ' . Paths::runtime());
inf('log     : ' . Paths::log());
is_dir(Paths::runtime()) ? ok('运行态目录已创建') : bad('运行态目录缺失');
is_dir(Paths::commands()) ? ok('命令目录已创建') : bad('命令目录缺失');
is_writable(dirname(Paths::log())) ? ok('日志目录可写') : bad('日志目录不可写');

done:
sec('结论');
echo "  通过 {$pass} · 失败 {$fail}\n\n";
exit($fail > 0 ? 1 : 0);
