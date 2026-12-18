<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');
require(__DIR__ . '/_base.php');
require(BASE_PATH . 'vendor/autoload.php');
require(BASE_PATH . 'kernel/Helper.php');

use Swoole\Process;

$pass = 0; $fail = 0;
function ok(string $m): void  { global $pass; $pass++; echo "  \033[32m✔\033[0m {$m}\n"; }
function bad(string $m): void { global $fail; $fail++; echo "  \033[31mx\033[0m {$m}\n"; }
function sec(string $t): void { echo "\n\033[1m== {$t}\033[0m\n"; }

sec('1. 卡死的任务能被强杀');

$hung = new Process(function () {

    if (function_exists('pcntl_signal')) { pcntl_signal(SIGTERM, SIG_IGN); }
    while (true) { usleep(50000); }
}, false, 0, false);
$pid = $hung->start();
usleep(400000);
Process::kill($pid, 0) ? ok("卡死进程已启动 pid={$pid}") : bad('起不来');

Process::kill($pid, SIGTERM);
usleep(500000);
Process::kill($pid, 0)
    ? ok('SIGTERM 被它忽略了（正是最坏情况）')
    : bad('它居然响应了 SIGTERM，这个用例没测到点子上');

Process::kill($pid, SIGKILL);
usleep(400000);
$st = Process::wait(true);
!Process::kill($pid, 0) ? ok('SIGKILL 之后进程确实没了') : bad('还活着');
(is_array($st) && (int)$st['signal'] === SIGKILL)
    ? ok('收尸拿到 signal=9，监管层能据此判定「非正常退出」')
    : bad('收尸信息不对：' . json_encode($st));

sec('2. 一个任务崩溃不影响其他任务');

$alive = new Process(function () { sleep(10); }, false, 0, false);
$alivePid = $alive->start();

$crash = new Process(function () { usleep(200000); Process::kill(getmypid(), SIGSEGV); }, false, 0, false);
$crashPid = $crash->start();

usleep(900000);
$st2 = Process::wait(false);
(is_array($st2) && (int)$st2['pid'] === $crashPid)
    ? ok('崩溃的那个被收掉了（signal=' . ($st2['signal'] ?? '?') . '）')
    : bad('没收到崩溃进程的退出状态：' . json_encode($st2));
Process::kill($alivePid, 0)
    ? ok('另一个任务安然无恙 —— 崩溃被隔离在单个进程内')
    : bad('另一个任务也没了，隔离失败');

Process::kill($alivePid, SIGKILL);
Process::wait(true);

sec('结论');
echo "  通过 {$pass} · 失败 {$fail}\n\n";
exit($fail > 0 ? 1 : 0);
