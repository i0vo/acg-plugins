<?php
declare(strict_types=1);

/**
 * 定位站点根目录并定义 BASE_PATH。
 *
 * 不能用 `dirname(__DIR__, 4)`：插件目录做成软链时（容器里把 app/Plugin 挂到数据卷
 * 就是这样），PHP 的 __DIR__ 是**解析过软链的真实路径**，往上数四层会跑到站点外面去。
 * 实测容器里会算出 "/"，然后 require "//vendor/autoload.php" 直接致命错误 ——
 * 而 Bin 入口都设了 display_errors=0，表现就是守护进程"一声不吭地起不来"。
 *
 * 改成：先用命令行里的调用路径（未解析软链）往上找，再退回 __DIR__，最后才用老算法。
 * 判据是同时存在 vendor/autoload.php 和 kernel/Helper.php。
 */
if (!defined('BASE_PATH')) {
    $__probe = static function (string $dir): ?string {
        for ($i = 0; $i < 8; $i++) {
            if (is_file($dir . '/vendor/autoload.php') && is_file($dir . '/kernel/Helper.php')) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                return null;
            }
            $dir = $parent;
        }
        return null;
    };

    $__root = null;

    //调用路径保留了软链形态（/var/www/html/app/Plugin/...），正是我们要的那条
    $__argv0 = (string)($_SERVER['argv'][0] ?? '');
    if ($__argv0 !== '') {
        if ($__argv0[0] !== '/') {
            $__argv0 = (getcwd() ?: '.') . '/' . $__argv0;
        }
        $__root = $__probe(dirname($__argv0));
    }

    if ($__root === null) {
        $__root = $__probe(__DIR__);
    }

    define('BASE_PATH', ($__root ?? dirname(__DIR__, 4)) . '/');
    unset($__probe, $__root, $__argv0);
}
