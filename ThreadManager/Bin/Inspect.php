<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');
require(__DIR__ . '/_base.php');
require(BASE_PATH . 'vendor/autoload.php');

use App\Plugin\ThreadManager\Supervisor\Status;

$d = Status::read();
if ($d === null) {
    fwrite(STDERR, "status.json 不存在 —— 守护进程没在跑\n");
    exit(1);
}

$age = microtime(true) - (float)$d['ts'];
$stale = $age > 3 * (($d['daemon']['tick_ms'] ?? 250) / 1000) + 2;

printf("守护进程 pid=%d  启动于 %s  已运行 %.1fs  %s\n",
    $d['pid'],
    date('Y-m-d H:i:s', (int)$d['boot_ts']),
    $d['uptime'],
    $stale ? sprintf('!! 状态陈旧 %.1fs', $age) : '状态新鲜');

$b = $d['daemon']['binary'] ?? [];
printf("运行时 PHP %s · Swoole %s · Process %s · IO 并发 %s\n",
    $b['php'] ?? '?', $b['swoole'] ?? '?',
    ($b['process'] ?? false) ? 'yes' : 'no',
    ($b['hooked_io_concurrent'] ?? false) ? 'yes' : 'no');
printf("工作进程 %d  已强杀 %d  代数 %d  常驻内存 %.1fMB\n\n",
    $d['daemon']['workers'] ?? 0, $d['daemon']['killed'] ?? 0, $d['daemon']['generation'] ?? 0,
    ($d['daemon']['rss'] ?? $d['daemon']['mem'] ?? 0) / 1048576);

printf("%-28s %-9s %-10s %-5s %-9s %-9s %s\n", '任务', '模式', '状态', '副本', '轮次', '重启', '最近异常');
printf("%s\n", str_repeat('-', 110));
foreach ($d['tasks'] as $t) {
    $r0 = $t['replicas'][0] ?? [];
    printf("%-28s %-9s %-10s %-5s %-9s %-9s %s\n",
        $t['id'],
        $t['mode'] . ($t['mode'] === 'interval' ? '/' . rtrim(rtrim(number_format((float)$t['interval'], 1), '0'), '.') . 's' : ''),
        $t['state'],
        $t['replicas_running'] . '/' . $t['concurrency'],
        (string)($r0['iter'] ?? '-'),
        (string)$t['restarts'],
        mb_substr((string)($t['last_error'] ?? ''), 0, 46));
}

if (!empty($d['errors'])) {
    printf("\n最近异常 %d 条：\n", count($d['errors']));
    foreach (array_slice($d['errors'], -5) as $e) {
        printf("  [%s] %s %s\n", date('H:i:s', (int)$e['ts']), $e['task'] ?: '-', mb_substr((string)$e['msg'], 0, 90));
    }
}
if (!empty($d['commands'])) {
    printf("\n最近命令：\n");
    foreach (array_slice($d['commands'], -5) as $c) {
        printf("  %s %s -> %s\n", $c['op'], $c['task'] ?: '-', $c['msg']);
    }
}
