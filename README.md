# 异次元插件

Redis 缓存器和 ThreadManager 线程管理器，供异次元 3.5.0 使用。

| 插件 | 版本 | 用途 |
|---|---|---|
| [Redis](Redis/README.md) | 1.0.3 | 缓存部分公开商品接口 |
| [ThreadManager](ThreadManager/README.md) | 1.0.8 | 常驻任务调度、启停、日志及连接池管理 |

## 安装

从 Releases 下载单个插件包或合集包，把需要的插件目录解压到站点 `app/Plugin/` 下。目录名保持 `Redis`、`ThreadManager`。

两款插件默认关闭。先在后台配置，再启用。已有站点升级前请备份自己的配置，不要直接覆盖 `Config/Config.php`。

Redis 需要自行安装 Redis 服务和 PHP redis 扩展；线程管理器另需按其 README 安装 swoole-cli。这里不附带 Redis 服务、二进制、数据库、缓存数据、密码或线上连接配置。

Redis 初始地址为本机 `127.0.0.1:6379`，密码为空，缓存周期为 60 秒；请按自己的环境修改。线程管理器只在 Redis 插件启用且兼容时使用连接池，未安装或未启用时跳过。

仓库仅含这两个插件及使用文档，不含整站代码和订单、制作、托管业务任务。保留源码中的原有作者信息，由 [i0vo](https://github.com/i0vo) 维护此适配版本。
