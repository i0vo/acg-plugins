# ThreadManager

异次元 3.5.0 线程管理插件。把插件里的常驻任务放到一起管理，查看状态、日志，控制任务启停和重载。

## 功能

- 支持间隔、Cron、常驻循环和单次任务。
- 支持并发副本、异常重启、退避和超时监管。
- 后台查看运行状态、耗时、内存和日志。
- 提供数据库连接池；Redis 插件存在、启用且兼容时接入连接池，未安装时跳过。
- 各站点的运行目录和守护进程独立，不监听额外端口。
- 面板使用中文，不依赖新版多语言常量。

## 安装

下载 Release 中的 `ThreadManager-v1.0.8.zip`，解压后把 `ThreadManager` 目录放到站点的 `app/Plugin/` 下。在后台插件管理中启用，然后在服务器执行：

```bash
cd /你的站点/app/Plugin/ThreadManager
chmod +x service.sh install.sh
./service.sh install
```

安装脚本下载并校验对应架构的 swoole-cli。发布包不包含二进制、运行日志或生产配置。支持 Linux x86_64 / ARM64；完整环境要求和容器部署方式见 [安装说明](Wiki/README.md)。

安装完成后，从后台侧栏进入“线程管理器”，或访问 `/plugin/ThreadManager/panel/index`。

## 接入任务

任务由业务插件通过 Hook 注册。本插件不附带某个站点的订单、发货、制作或店铺托管业务；没有注册任务时列表为空是正常的。

- [接入指南](Wiki/Develop.md)
- [任务示例](Wiki/Example.md)
- [使用限制](Wiki/Limits.md)
- [术语说明](Wiki/Terms.md)

## 常用命令

```bash
./service.sh status
./service.sh start
./service.sh stop
./service.sh restart
./service.sh log
```

运行日志位于插件目录下的 `runtime.log`；状态、注册表和控制命令位于站点 `runtime/plugin/ThreadManager/`。不要把这些运行文件提交到仓库。

升级前备份插件源码和运行配置，保留站点自己的任务注册代码。源码解压目录必须叫 `ThreadManager`。

## 说明

本仓库维护异次元 3.5.0 适配版本，保留源码内原有作者信息。提交与发布由 [i0vo](https://github.com/i0vo) 维护。
