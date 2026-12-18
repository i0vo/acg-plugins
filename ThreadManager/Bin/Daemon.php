<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

require(__DIR__ . '/_base.php');

require(BASE_PATH . 'vendor/autoload.php');
require(BASE_PATH . 'kernel/Helper.php');

use App\Plugin\ThreadManager\Service\Log;
use App\Plugin\ThreadManager\Service\Paths;
use App\Plugin\ThreadManager\Supervisor\Shared\ProcessShared;
use App\Plugin\ThreadManager\Supervisor\Supervisor;

date_default_timezone_set('Asia/Shanghai');

if (!class_exists('Swoole\Process')) {
    fwrite(STDERR, "当前 PHP 没有 Swoole\\Process：请用插件自带的 swoole-cli 运行（./service.sh install 可自动下载安装）。\n");
    exit(3);
}
if (!function_exists('pcntl_signal')) {
    fwrite(STDERR, "当前 PHP 缺少 pcntl 扩展，无法做进程管理与优雅关闭。\n");
    exit(3);
}

$lockPath = Paths::daemonLock();
$lockFp = @fopen($lockPath, 'c');
if ($lockFp === false) {
    fwrite(STDERR, "无法打开锁文件：{$lockPath}\n");
    exit(4);
}
if (!@flock($lockFp, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "已经有一个守护进程在运行（锁：{$lockPath}）\n");
    exit(4);
}
@ftruncate($lockFp, 0);
@fwrite($lockFp, (string)getmypid());
@fflush($lockFp);

$cfg = [];
try {
    $cfg = \App\Util\Plugin::getConfig('ThreadManager', false);
} catch (\Throwable $e) {
}

Log::configure(
    Log::levelFromName((string)($cfg['log_level'] ?? 'info')),
    'daemon',

    (bool)(getenv('TM_FOREGROUND') ?: false)
);

$config = [
    'tick_ms' => (int)($cfg['tick_ms'] ?? 250),
    'stop_timeout' => (float)($cfg['stop_timeout'] ?? 20),
    'hung_action' => (string)($cfg['hung_action'] ?? 'log'),
];

$code = 0;
try {
    $shared = new ProcessShared();
    $supervisor = new Supervisor($shared, $config);
    $code = $supervisor->run();
} catch (\Throwable $e) {
    Log::exception($e, '[daemon]');
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n" . $e->getTraceAsString() . "\n");
    $code = 1;
} finally {
    @flock($lockFp, LOCK_UN);
    @fclose($lockFp);
    @unlink($lockPath);
}

exit($code);
