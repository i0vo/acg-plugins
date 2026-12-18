<?php

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
ini_set('display_errors', '0');

require(__DIR__ . '/_base.php');

require(BASE_PATH . 'vendor/autoload.php');
require(BASE_PATH . 'kernel/Helper.php');

use App\Plugin\ThreadManager\Runtime\Runner;
use App\Plugin\ThreadManager\Runtime\WorkerEntry;
use App\Plugin\ThreadManager\Service\Log;

date_default_timezone_set('Asia/Shanghai');

$args = array_slice($GLOBALS['argv'] ?? [], 1);
$mode = (string)($args[0] ?? 'task');

if ($mode === 'registry') {
    try {
        $payload = WorkerEntry::runRegistry(true);
        echo json_encode([
            'tasks' => count($payload['tasks']),
            'errors' => $payload['errors'],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        exit(0);
    } catch (\Throwable $e) {
        Log::exception($e, '[registry]');
        fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
        exit(1);
    }
}

$specJson = (string)($args[1] ?? '');

if (str_starts_with($specJson, '@')) {
    $f = substr($specJson, 1);
    if (!is_file($f)) {
        fwrite(STDERR, "描述符文件不存在: {$f}\n");
        exit(2);
    }
    $specJson = (string)file_get_contents($f);
}

if (trim($specJson) === '') {
    fwrite(STDERR, "用法: Worker.php task '<描述符JSON>'|@文件 [副本号] [代数] [最大轮数]\n"
        . "      Worker.php registry\n");
    exit(2);
}

try {
    $reason = WorkerEntry::runTask(
        $specJson,
        (int)($args[2] ?? 0),
        (int)($args[3] ?? 1),
        null,
        (int)($args[4] ?? 0),
        true
    );
    exit($reason === Runner::EXIT_ERROR ? 1 : 0);
} catch (\Throwable $e) {
    fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n");
    exit(2);
}
