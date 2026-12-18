# Laravel Conductor

为 Laravel Redis 队列提供任务画像、分发路由、按键有序消费和运维面板。基于 Laravel 原生 Redis 驱动，直接用 `queue:work` 消费，无需安装 Horizon。面板使用 Blade，无需构建前端。

## 兼容与安装

首版面向已有的 Laravel 8 应用。验证环境为 PHP 8.3、Laravel 8.83.29、PhpRedis、Redis 7 和 SQLite。Laravel 8 已结束安全支持。请按应用安全要求评估依赖，生产部署固定已审核的提交并提交 composer.lock。

通过 GitHub VCS 安装，无需 Packagist。

```bash
composer config repositories.conductor vcs https://github.com/675076143/Laravel-Conductor.git
composer require lf/laravel-conductor:dev-main
php artisan vendor:publish --tag=conductor-config
```

1. 配置 Laravel 名为 `redis` 的队列连接和缓存 store、可用的关系数据库。为每个应用和环境设置唯一的 Redis 和缓存前缀。使用单实例 Redis 或单主从组，跨队列 Lua 操作不支持 Redis Cluster 跨槽。
2. 在生产者、消费者、调度器和 Web 应用同时设置 `CONDUCTOR_ENABLED=true`。默认关闭。启用后会接管 Laravel 的 Redis 队列连接器，请先排除与其他自定义 Redis 驱动的冲突。所有消费有序消息的进程都必须加载这个包。
3. 根据应用权限系统定义 `viewConductor` 和 `retryConductor` 两个 Gate。默认路由要求登录。仅允许可信运维人员重试，重试还须通过查看权限、CSRF 和频率检查。不要把面板或指标直接暴露到公网。
4. 刷新配置、迁移画像表并重启常驻进程。集群中只需一个调度器每分钟执行一次快照。

```bash
php artisan config:clear
php artisan migrate
php artisan conductor:snapshot
```

在应用的 Console Kernel 中注册采样。多节点调度需要共享支持原子锁的缓存。

```php
$schedule->command('conductor:snapshot')->everyMinute()->onOneServer()->withoutOverlapping(5);
```

开发环境可以用单个 worker 验证。生产按资源池分别启动消费者，避免一个长任务阻塞其他队列。根据最长运行时间配置 Job timeout、worker timeout、进程停止宽限期和 Redis retry_after。**retry_after 必须大于实际超时时间**，否则同一条任务可能被再次领取。

```bash
php artisan queue:work redis --queue=critical,smart-default,io,high-cpu,high-memory,long-running
```

## 投递

任务实现 Laravel 的 `ShouldQueue` 并使用 `Illuminate\Bus\Queueable`。示例中的 Job 为应用自定义类。

```php
use Conductor\Conductor;

Conductor::dispatch(new IndexDocument($id));
Conductor::dispatch(new ExportReport($id), 'long-running')->delay(now()->addMinute());
Conductor::dispatch(new RenderPreview($id), 'high-memory')->afterCommit();
```

无成功画像时走 `smart-default`。有画像后，按关键字、加权内存峰值大于 300 MiB、加权耗时大于 20 秒的顺序判断，分别进入 `critical`、`high-memory`、`long-running`。路由缓存 10 分钟。`io` 和 `high-cpu` 需显式指定。命令包装任务可实现 `Conductor\CommandLabel`，返回无参数的稳定命令名。请勿将令牌、用户数据或请求 ID 放入标签。

```php
$key = 'document:'.$id;
Conductor::dispatchOrdered([
    new ParseDocument($id),
    new BuildIndex($id),
    new PublishIndex($id),
], key: $key);
Conductor::dispatchOrdered(new RefreshPreview($id), key: $key);
```

- 顺序以 Redis 原子入队顺序为准。同键只有队头可领取，其他键和普通任务可继续消费。自动重试或 release 期间后继等待。
- 若 BuildIndex 最终失败，跳过同组的 PublishIndex，下一次独立提交的 RefreshPreview 可以继续。通过失败面板重试会把失败步骤和未完成的同组后续步骤追加到当前队尾。有序组的恢复记录和面板失败记录共用 `conductor.failed_minutes` 保留期。
- 有序接口支持单个任务或非空列表，不支持延迟、唯一任务、自定义 queue 方法和已有 chain。任务仍须幂等。请勿直接清空 Redis 队列或在有序任务未排空时卸载驱动，否则可能遗留等待项。
- 并行批处理可用 `Conductor::batch($jobs)->allowFailures()->dispatch()`。沿用 Laravel Batchable 和 job_batches 表，整个批次共享一个目标队列。

## 观测与扩缩容

| 路径 | 内容 |
| --- | --- |
| /conductor | 积压、吞吐、执行和端到端分位数、内存排行、容器及扩缩容建议 |
| /conductor/routing | 自动和显式分发路径 |
| /conductor/profiles | 任务画像、推算队列和命中缓存 |
| /conductor/failed | Redis 失败记录、异常类型和手工重试 |
| /conductor/metrics | Prometheus 文本指标 |

历史图表只统计已结束的分钟，可选 5、15、30、60 分钟。执行时间从开始消费计时，端到端耗时从首次入队计时，包含等待、延迟及自动重试。分位数由直方图估算。容器 CPU 和内存读取 Linux cgroup，缺失时不能视作零。长时间运行的任务可能暂时无法发送 worker 心跳。

默认消费组为 `smart-worker`。用 `CONDUCTOR_POOL` 指定容器的组名，额外消费组可通过 `config/conductor.php` 的 `pools` 配置，键为组名，值为该组的进程配置列表（每项包含 `connection`、`queue` 数组和 `maxProcesses`）。用 `CONDUCTOR_SCOPE` 区分指标范围。

为抓取器配置独立的 `metrics_middleware` 身份校验。快照缺失、不完整或超过 90 秒时指标端点返回 503。按环境和集群过滤，同一快照由多个 Web 副本提供时取 max 去重。

- `conductor_queue_length` 为就绪数加已到期未转入数，排除未到期、已领取和有序等待项。
- `conductor_queue_snapshot_timestamp_seconds` 为快照 Unix 秒数。
- `conductor_queue_recommended_pods` 为各消费组建议的目标副本总数，无法判断时省略。包不创建 HPA，也不会自动修改副本数。

## 失败与重试

Conductor 监听 Laravel 的 JobFailed 事件，只收集名为 `redis` 的队列连接上有 UUID 的 Redis Job。关闭面板指标采样仍保留失败记录。记录和有序组恢复数据放在队列 Redis，默认保留 10080 分钟（7 天）。失败量大或载荷较大时请评估 Redis 容量。失败载荷包含业务数据，须限制 Redis 访问。列表只读取摘要，不向浏览器发送异常正文、堆栈或序列化任务。

手动重试使用新 UUID，尝试次数从头计算，保留原有的绝对 retryUntil 截止时间。已过期的任务不能重试。每条记录只能通过面板领取一次重试资格。若推送结果不确定，状态显示“待核实”，请用新 UUID 检查执行情况。Laravel 自身的 failed_jobs 机制仍独立运行。避免再用 queue:retry 重放同一任务，这两个入口不共享去重记录。

### 从依赖 Horizon 的版本升级

- 先确保目标队列都有原生 worker 接管。包仍会注册 Redis 连接器，不能与另一个接管同一连接器的包同时使用。
- 旧 Horizon 的失败历史不会自动导入。升级前处理需要恢复的旧失败组，并确认没有其他服务依赖 Horizon。宿主应用直接引用的 Horizon 服务、路由鉴权和进程配置需要自行迁移。
- 保持 Redis 库和前缀不变。在切换期间暂停有序投递并排空在途任务，生产者和消费者使用相同版本。升级后重启常驻进程并刷新配置与路由缓存。无需新增数据库迁移。

## 集成测试

在包根目录安装依赖，准备 PHP SQLite 扩展和独立 Redis 7 实例。以下示例使用本地 Unix socket 和随机键前缀。不要连接生产 Redis。

```bash
composer install
dir=$(mktemp -d)
touch "$dir/isolated-test"
redis-server --port 0 --unixsocket "$dir/redis.sock" --dir "$dir" --daemonize yes
CONDUCTOR_TEST_SOCKET="$dir/redis.sock" composer test
redis-cli -s "$dir/redis.sock" shutdown nosave
```
