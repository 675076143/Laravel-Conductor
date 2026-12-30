# 🎛️ Laravel Conductor

[![Packagist](https://img.shields.io/packagist/v/robin6750/laravel-conductor?include_prereleases&color=6756cf&logo=packagist)](https://packagist.org/packages/robin6750/laravel-conductor)
![PHP](https://img.shields.io/badge/PHP-%5E8.1-5865a5?logo=php&logoColor=white)
![Laravel](https://img.shields.io/badge/Laravel-%5E8.83.29-ff4438?logo=laravel&logoColor=white)
![Redis](https://img.shields.io/badge/Redis-PhpRedis-bb3244?logo=redis&logoColor=white)

[English](README.md) · **简体中文**

**让不同业务共享消费者，让同一业务对象的更新保持顺序。**

Laravel Conductor 根据任务画像选择 Redis 队列，并在一个面板里展示所有 Pod 的负载。<br>
继续使用 Laravel 原生的 `queue:work`，无需安装 Horizon。

![Conductor 将任务按画像或指定队列分发给多组消费者](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/dispatch.png)

**快速开始**　[Why not Horizon?](#why-not-horizon) · [安装](#installation) · [投递任务](#dispatching) · [监控面板](#dashboard)<br>
**工作原理**　[通用队列](#queues) · [任务画像](#profiles) · [有序任务](#ordered) · [协程如何提速](docs/coroutine-jobs.zh-CN.md)<br>
**生产运维**　[集群扩缩容](#scaling) · [CPU 排查](#cpu) · [失败与重试](#failures) · [从 Horizon 迁移](#migration) · [路线图](ROADMAP.zh-CN.md)

---

## 💡 简介

假设你的应用需要发送通知、生成缩略图和导出报表。起初，一个队列就够了。后来，一份耗时几分钟的报表让后面的通知也等了几分钟。

你可以给报表单独开一条队列。但随着功能增加，如果每种任务都需要自己的消费者，大量进程就会在等待下一条消息时一直占用内存。

使用 Conductor，你可以让执行特征相近的任务共用消费者。对于已知的长任务，也可以在投递时直接指定队列。

```php
use Robin6750\LaravelConductor\Conductor;

Conductor::dispatch(new SendReceipt($order));
Conductor::dispatch(new ExportReport($report), 'long-running');
```

当你增加消费者时，多个订单可以同时处理。如果同一订单的更新必须按顺序执行，使用订单 ID 作为 [排序键](#ordered) 即可。你不必为了一个订单限制整条队列的并发数。

## Why not Horizon?

如果你希望在一个面板里查看吞吐量、执行耗时和失败任务，并让 Laravel 根据队列负载调整消费者数量，[Horizon](https://laravel.com/docs/12.x/horizon) 是很好的起点。它支持多台服务器，也可以让多个任务类共用一条队列。

我们开发 Conductor 的契机，是在 Kubernetes 上扩容一个大型 Laravel 应用时遇到的两个问题。

### 为什么只增加了报表任务，通知消费者也跟着增加？

Horizon 的 `auto` 策略会在每个 Supervisor 内重新分配进程。假设同一 Pod 中的报表和通知队列都至少保留一个消费者，HPA 将 Deployment 从 3 个副本扩到 8 个时，即使没有新通知，通知消费者的下限也会从 3 个增加到 8 个。

用 Horizon 也可以合并队列或拆分 Deployment。难点在于，随着任务种类增加，团队需要持续判断哪些任务适合放在一起，以及何时应该重新分组。

Conductor 把这个选择放在投递时。它根据[任务画像](#profiles)将新任务送入共享队列，记录实际分发路径，再按消费组提供[副本数建议](#scaling)。你可以独立部署负载较高的队列，由 Kubernetes 负责调整副本数。

### 为什么限制为一个消费者，同一订单仍可能被并发更新？

假设每个 Pod 都为订单队列启动一个进程。扩到 3 个 Pod 后，就有 3 个进程可以同时领取订单更新。把整个集群限制为一个进程又会让无关订单互相等待。

使用 [`dispatchOrdered`](#ordered) 时，Redis 只放行每个业务键的队头。同一订单的更新依次执行，其他订单仍可利用新增的消费者。

> **如何选择**<br>
> 如果现有队列划分稳定，且希望由 Laravel 管理进程，继续使用 Horizon 即可。<br>
> 如果你已经由 Kubernetes 管理副本，希望按画像分流或跨 Pod 保持同键顺序，可以考虑 Conductor。可以让 `conductor:work` 管理每个 Pod 内的消费者，副本数仍由 Kubernetes 控制。

<a id="queues"></a>

## 🧩 从专用队列到通用队列

假设你为订单、商品和库存分别创建了 `order-export`、`product-export` 和 `inventory-export` 三条队列，每条队列由两个进程消费。

如果此刻只有订单需要导出，即使另外四个进程都空闲，订单也只能由两个进程处理。

如果三种导出的内存需求、执行时间和下游限制相近，可以把它们都投递到 `long-running`。保留原来的六个进程时，任意一个空闲进程都能领取下一份导出。

低峰时，你也可以根据三种导出的合计负载减少进程数。

**任务类描述要做什么，队列决定哪些消费者可以处理它。** 合并队列后，你仍然可以在面板中分别查看每种导出的吞吐量、耗时和失败情况。

### 预设队列

Conductor 提供六条通用队列。前四条可由画像自动选择，所有队列都可以在投递时显式指定。

| 队列 | 适合的任务 | 自动选择条件，按匹配顺序排列 |
| --- | --- | --- |
| 🚨 `critical` | 对等待时间敏感的告警 | 任务标识包含 `critical_patterns` 中的关键字 |
| 🧠 `high-memory` | 解码大图、生成大型工作簿 | 加权内存峰值超过 300 MiB |
| ⏳ `long-running` | 批量导出、生成报表 | 加权执行时间超过 20 秒 |
| ⚡ `smart-default` | 常规短任务、尚无画像的任务 | 无可用画像，或以上条件均未命中 |
| ⚙️ `high-cpu` | 视频转码、计算密集型转换 | 仅显式指定 |
| 🌐 `io` | 调用外部 API、传输文件 | 仅显式指定 |

`conductor:work` 使用 `nice -n 10` 降低 `high-cpu` 进程的调度优先级。它不会设置 CPU 配额。

例如，要让告警不受报表积压影响，请为 `critical` 保留独立消费者。要限制大图处理的内存占用，可以减少每个 Pod 中消费 `high-memory` 的进程数。

如果某个租户需要独占容量，可以使用 Laravel 原生投递方式保留专用队列。仅要求同一业务对象按序更新时，可以使用[有序任务](#ordered)。

<a id="installation"></a>

## 📦 安装

Conductor 支持 PHP 8.1 及以上的 PHP 8 版本、Laravel 8.83.29 及之后的 8.x 版本和 PhpRedis。

请准备关系数据库、名为 `redis` 的队列连接和同名缓存存储。每个应用和环境应使用独立前缀。

> [!IMPORTANT]
> Laravel 8 已结束安全支持。
>
> 当前版本在 PHP 8.3、Laravel 8.83.29、Redis 7 和 SQLite 下验证。请使用单实例或单主从组 Redis。有序任务使用跨键 Lua 脚本，不支持 Redis Cluster 跨槽操作。

通过 [Packagist](https://packagist.org/packages/robin6750/laravel-conductor) 安装 1.x 版本并发布配置文件。请将 `composer.lock` 提交到版本库，以便各节点安装同一版本。

```bash
composer require robin6750/laravel-conductor:^1.0
php artisan vendor:publish --tag=conductor-config
```

### 启用队列驱动

在生产者、消费者、调度器和 Web 应用中设置以下环境变量。Conductor 默认关闭。启用后，它会注册 Laravel 的 Redis 队列连接器。如果应用正在使用 Horizon，请先阅读[迁移说明](#migration)。

```dotenv
CONDUCTOR_ENABLED=true
```

刷新配置并创建任务画像表。部署后，请重启所有常驻消费者。

```bash
php artisan config:clear
php artisan migrate
```

### 启动消费者

在本地，你可以用一个进程监听所有队列。

```bash
php artisan queue:work redis --queue=critical,smart-default,io,high-cpu,high-memory,long-running
```

这个进程一次只执行一个任务。在生产环境中，请为需要隔离的队列分别启动消费者。将 Redis 连接的 `retry_after` 设为大于任务的实际超时时间，并为进程退出预留足够时间，以免同一任务被重复领取。

### 配置面板

在应用的 `AuthServiceProvider` 中定义 `viewConductor` 和 `retryConductor` 两个 Gate。默认情况下，访问面板需要登录并具有查看权限。仅向可信的运维人员授予重试权限。

使用 `conductor:work` 时，在所有管理进程上设置 `CONDUCTOR_MANAGED_SNAPSHOTS=true`，移除下方定时采集。共享 Redis 缓存和面板前缀的管理进程每分钟竞争一次，获胜者在每分钟前 15 秒内启动独立的 Artisan 子进程。采集超过 40 秒会终止，失败后下一分钟再试。至少保留一个管理进程。已有项目默认沿用定时调度。

使用定时调度时，在 `App\Console\Kernel` 的 `schedule` 方法中注册快照命令。多节点调度需要共享支持原子锁的缓存，确保整个集群每分钟只采集一次。

```php
$schedule->command('conductor:snapshot')
    ->everyMinute()
    ->onOneServer()
    ->withoutOverlapping(5);
```

你也可以运行 `php artisan conductor:snapshot` 立即采样，然后访问 `/conductor`。

<a id="dispatching"></a>

## 🚀 投递任务

任务实现 Laravel 的 `ShouldQueue` 并使用 `Illuminate\Bus\Queueable`。示例中的 Job 为应用自定义类。

```php
use Robin6750\LaravelConductor\Conductor;

Conductor::dispatch(new IndexDocument($id));
Conductor::dispatch(new ExportReport($id), 'long-running')->delay(now()->addMinute());
Conductor::dispatch(new RenderPreview($id), 'high-memory')->afterCommit();
```

显式指定队列会跳过本次自动选择，但仍会采集画像。例如，已知某个任务在第一次执行时就需要大量内存，可以直接将它投递到 `high-memory`。Conductor 只接受[预设队列](#queues)中的名称。

<a id="profiles"></a>

## 📊 任务画像

当你调用 `Conductor::dispatch` 时，Conductor 会为任务添加 `ProfileJob` 中间件。

每次执行结束后，中间件将耗时、内存峰值、成功和失败次数写入 `conductor_job_profiles` 表。主动释放回队的尝试不计入画像。共享该表的 Pod 可以利用其他 Pod 已采集的样本。

### 画像如何影响下一次投递

假设 `ExportReport` 从未执行过，也没有显式指定队列。

1. 首次投递时没有可用画像，任务进入 `smart-default`。
2. 第一次执行成功，用时 18 秒。第二次执行成功，用时 30 秒。新的加权耗时为 `18 × 0.7 + 30 × 0.3 = 21.6` 秒。
3. 路由缓存过期后，如果任务未命中关键字且加权内存峰值不超过 300 MiB，下一次投递会进入 `long-running`。已经入队的报表仍由原队列处理。

第一条样本直接作为初始值。此后，耗时和内存峰值都按历史值 70%、最新样本 30% 更新。失败样本也参与加权，但画像必须启用且至少有一次成功记录才会用于路由。画像中的耗时仅覆盖执行阶段，与面板的端到端 P99 含义不同。

> [!NOTE]
> 内存样本来自 PHP 的 `memory_get_peak_usage(true)`。常驻进程可能保留此前任务的峰值。这个值适合辅助分流，不能直接当作单个任务新增的内存或容器用量。画像没有测量 CPU 时间或 I/O 等待，因此不会自动选择 `high-cpu` 和 `io`。

### 任务标识与路由缓存

普通任务默认按完整类名共享画像。监听器使用监听器类名，通知使用显示名称。实现 `Robin6750\LaravelConductor\CommandLabel` 的命令包装任务按命令名区分，例如 `artisan:reports:export`，忽略空格后的参数。

如果同一个类同时处理小文件和大文件，可以实现 `getProfileIdentifier()`，让这两类负载分别积累样本。

```php
public function getProfileIdentifier(): string
{
    return self::class.($this->large ? ':large' : ':small');
}
```

请使用数量有限、稳定的标识，避免包含用户数据、令牌或请求 ID。

默认关键字为 `Critical`、`Urgent`、`Emergency`、`Alert` 和 `RealTime`，匹配区分大小写。可以在 `config/conductor.php` 中调整 `critical_patterns`。

自动路由按任务标识缓存 10 分钟，包括首次选择的 `smart-default`。

在 `/conductor/profiles` 查看当前画像推算的队列和缓存值，在 `/conductor/routing` 核对实际投递路径。

<a id="ordered"></a>

## 🔗 有序任务

假设一份文档必须先解析、再建立索引，最后才能发布。将这三个任务作为一组投递，并让后续的预览刷新使用同一个键。

```php
use Robin6750\LaravelConductor\Conductor;

$key = 'document:'.$id;
Conductor::dispatchOrdered([
    new ParseDocument($id),
    new BuildIndex($id),
    new PublishIndex($id),
], key: $key);
Conductor::dispatchOrdered(new RefreshPreview($id), key: $key);
```

Redis 按原子入队的先后顺序放行同一键的任务。即使有多个 Pod，也只有队头可被领取。等待重试或重新入队时，同键的后续任务会继续等待。其他消费者仍能处理不同文档和普通任务。

### 组内失败

如果 `BuildIndex` 用尽重试次数，Conductor 会跳过同组的 `PublishIndex`。单独投递的 `RefreshPreview` 仍会执行。**键决定哪些任务需要串行，数组决定失败时跳过哪些任务。**

在面板中手动重试会将失败步骤和同组未完成的后续步骤追加到当前队尾。已成功的步骤不会重跑。恢复记录与失败记录共用 `conductor.failed_minutes` 保留期。

`dispatchOrdered` 接受单个任务或非空列表，不支持延迟、唯一任务、自定义 `queue` 方法或已有的任务链。请确保任务幂等，并在卸载驱动前排空有序任务。直接清空 Redis 队列可能遗留等待项。

### 并行批处理

如果任务之间没有顺序依赖，可以使用 `Conductor::batch($jobs)->allowFailures()->dispatch()`。批处理使用 Laravel 的 `Batchable` 和 `job_batches` 表，整个批次共享一个目标队列。

<a id="scaling"></a>

## ☸️ 在 Kubernetes 中扩缩容

[Horizon 的自动平衡策略](https://laravel.com/docs/12.x/horizon#balancing-strategies) 可以根据队列负载调整一个 Supervisor 管理的进程分配。

Kubernetes 的 HPA 则调整整个 Deployment 的副本数。如果每个 Pod 都运行同一套消费者，增加副本时，空闲队列的最低进程数也会一起增加。

### 一次报表导出高峰

假设应用有 20 种任务。报表导出需要从 3 个消费者增加到 8 个，另外 19 种短任务合计只需 3 个消费者。为了便于比较，下面每个 Pod 为它监听的每条队列运行一个进程。

| 部署方式 | 高峰前 | 高峰时 | 新增进程 |
| --- | ---: | ---: | ---: |
| 20 条专用队列部署在一起 | 3 × 20 = 60 | 8 × 20 = 160 | 100 |
| 短任务共用一条队列，与导出部署在一起 | 3 × 2 = 6 | 8 × 2 = 16 | 10 |
| 短任务与导出分别部署 | 3 + 3 = 6 | 3 + 8 = 11 | 5 |

第一种部署中，新增的 100 个进程只有 5 个处理报表。其余 95 个进程也要在启动时加载 Laravel 应用，并在空闲时保留内存。对于依赖较多的单体应用，多个 Pod 同时启动还可能造成明显的 CPU 峰值。

**共享队列减少了每个 Pod 需要常驻的进程数。独立部署则让你只扩容繁忙的队列。** 两者可以分别采用。上表只计算示例中的消费者，不代表默认配置或实际节省的内存。

例如，在两个 Deployment 中分别运行以下命令，便可以独立调整短任务与导出的副本数。

```bash
php artisan queue:work redis --queue=smart-default
php artisan queue:work redis --queue=long-running
```

示例仅展示两条队列。启用自动路由时，请同时为其他可能命中的队列配置消费者。迁移已有应用时，先切换投递，再等旧队列的就绪、延迟和已领取任务全部排空，最后移除旧消费者。

### 如何估算副本数

Conductor 通过消费者心跳汇总各 Pod 的进程数，并使用最近 15 分钟的入队量、执行耗时 P90 和当前积压估算所需并发。以每分钟收到 60 个任务、每个任务执行耗时 P90 为 3 秒的队列为例。

- 新任务每分钟需要约 180 秒的处理时间。
- 如果还有 100 个待处理任务，并希望在 10 分钟内消化，每分钟还需处理 10 个任务，共需约 210 秒。
- 按每个进程每分钟使用 45 秒计算，向上取整需要 5 个进程。若每个 Pod 有 2 个进程，则需要 3 个 Pod。

同一消费组的多条队列随 Pod 一起扩容，因此面板采用最大的副本缺口。弹性 smart-worker 缩容参考近 15 分钟有效峰值，固定进程池参考近 60 分钟。单次待消费或到期未转入只保护弹性池当前采样，持续积压仍然会阻止缩容。出现失败、回队或领取超时等情况时会暂缓缩容。每次最多建议减少一个 Pod，至少保留两个。

默认消费组为 `smart-worker`。

独立部署时，为每个 Deployment 设置不同的 `CONDUCTOR_POOL`，并在采集端的 `config/conductor.php` 中声明对应的 `pools`。例如，将导出 Deployment 的环境变量设为 `CONDUCTOR_POOL=exports`。

以下配置描述每个 Pod 运行一个导出进程的情况，`maxProcesses` 表示每个 Pod 的进程上限。配置本身不会启动进程。

```php
'pools' => [
    'exports' => [
        ['connection' => 'redis', 'queue' => ['long-running'], 'maxProcesses' => 1],
    ],
],
```

### 接入 Prometheus

为 `metrics_middleware` 配置抓取身份校验，并用 `CONDUCTOR_SCOPE` 区分观测范围。Prometheus 可以从 `/conductor/metrics` 获取以下指标。

| 指标 | 含义 |
| --- | --- |
| `conductor_queue_length` | 就绪数加已到期未转入数，不含未来的延迟任务、已领取任务和有序等待项 |
| `conductor_queue_snapshot_timestamp_seconds` | 快照时间，单位为 Unix 秒 |
| `conductor_queue_recommended_pods` | 每个消费组生效的副本总数，包含临时下限 |

例如，当前有 3 个 Pod，建议值为 5 时，只需新增 2 个。多个 Web 副本可能返回同一份快照。按集群和环境筛选后，用 `max` 去重，避免重复累加。

快照缺失、不完整或超过 90 秒时，端点停止报告队列长度。采样中断时，最近一次有效副本建议最多保留 10 分钟。如果队列采样仍然新鲜完整，但滚动发布或低流量导致暂时算不出新值，保留原建议最多 45 分钟。抓取指标和临时扩容不会刷新原建议的时间。滚动发布中检测到同一 Deployment 的两版 Pod 心跳时，暂停按重叠数量估算，仍允许负载驱动的扩容。没有有效快照、历史建议或临时下限时返回 HTTP 503。

#### 临时增加消费能力

为值班人员定义 Laravel Gate `scaleConductor`，并保留默认的 Web 会话、CSRF 和 `viewConductor` 权限校验。打开面板的扩缩容建议，选择消费组和目标副本数。可选时长为 10、15、30 或 60 分钟，默认上限为 30 个 Pod，可通过 `conductor.manual_pod_max` 调整。

例如，自动建议为 4 时设置 15 分钟的 8 Pod 下限，指标变为 8。如果自动建议升到 10，指标随之升到 10。到期或提前取消后恢复自动建议。Conductor 只提供指标和建议。若要自动扩缩容，需要自行配置指标适配器和 HPA，或使用其他扩缩容控制器。

### 运行动态进程池

在采集器和消费者上同时开启 `CONDUCTOR_ELASTIC=true`，启用面板采样，在托管采集和定时调度中选择一种。同一集群共享 Redis 缓存和队列前缀。每个 Pod 使用唯一的主机名和 `smart-worker` 容器名。先停用原有的六组消费者，再运行以下命令。

```shell
php artisan conductor:work
```

需要 Linux CLI、pcntl、proc_open、nice 和本地可写的 storage/framework。每个容器运行一个主进程。主进程根据 process_preview 的六组上下限启动独立的 Laravel 消费者。默认从 7 个进程起步，最多 24 个。每 3 秒最多新增两个进程。队列突发积压按同一份 Pod 名单分摊余数。快照过期、发布重叠或 Redis 不可用时保留已有目标，新容器从下限启动。CPU 达到配额的 85% 或内存达到 75% 时暂停额外扩容，内存达到 85% 时逐个退回下限。

遇到突发积压时，主进程用实时已领取数和执行 P90 估算目标等待时间内所需的并发。可用 `target_wait_seconds` 调整估算预算，默认 smart-default 为 15 秒、long-running 为 120 秒、high-memory 为 60 秒。样本不足时保留逐条补位。调整进程数不会重置同一组 Pod 的低负载观察期。

缩容和停止时向子进程发送 SIGTERM，由 Laravel 完成当前任务后退出。请按最长任务配置容器退出宽限期。固定容量回退可运行 `php artisan conductor:work --fixed`，仍会分批启动。若继续使用 Supervisor，只守护一个主进程，设置 `autorestart=true` 和足够长的 `stopwaitsecs`，避免同时再启动旧的消费者组。

### 每个 Pod 会启动多少进程？

默认弹性模式从 7 个消费者起步，最多 24 个，另有一个管理进程。`--fixed` 分批启动到上限，默认是 24 个消费者。发布前请按副本数和滚动发布时可能重叠的 Pod 数估算内存。

| 队列 | 每 Pod 进程数 | 空闲休眠（秒） | 尝试次数 | 超时（秒） | 内存阈值（MiB） |
| --- | ---: | ---: | ---: | ---: | ---: |
| `smart-default` | 2–15 | 1 | 2 | 120 | 128* |
| `long-running` | 1–4 | 1 | 1 | 900 | 1024 |
| `high-memory` | 1–2 | 1 | 2 | 600 | 4096 |
| `critical` | 1 | 3 | 3 | 60 | 512 |
| `high-cpu` | 1 | 1 | 2 | 300 | 512 |
| `io` | 1 | 1 | 3 | 180 | 256 |

\* 表中是 `conductor:work` 传给 Laravel 的默认参数。`smart-default` 的 `--memory` 取 `recycle_mb` 并限制在 128 到 512 MiB 之间。这是进程退出检查阈值，任务执行时仍可能超过它。对于默认的 900 秒长任务超时，请将 Redis 连接的 `retry_after` 设为大于 900 秒，并检查 Job 自定义超时。

[查看进程参数](src/Services/WorkerPlan.php) · [查看进程管理逻辑](src/Console/Work.php)

### 可选的资源调度和 I/O 并发

以下选项默认关闭。升级后将新增配置合入已发布的 `config/conductor.php`，刷新配置并重启常驻进程。建议先只开启采样，再在测试环境逐项启用。

| 环境变量 | 作用 |
| --- | --- |
| `CONDUCTOR_RESOURCE_PROFILES=true` | 画像页展示一小时内的单次样本。每个进程对同一标识每分钟最多写一次 Redis。需要 `getrusage`。CPU 含同步子调用，非 CPU 时间包含等待与调度，内存为 PHP 堆净变化。 |
| `CONDUCTOR_RESOURCE_BUDGET=true` | 弹性管理器启动错开 0–2 秒。在 CPU 配额 85% 和内存上限 75% 以内，按每个新进程 0.1 核、128 MiB 预留估算可新增数量。保留下限，正常缩容前额外保温 30 秒。 |
| `CONDUCTOR_ISOLATE_HIGH_MEMORY=true` | 管理器给 `high-memory` 增加 `--max-jobs=1`。降低跨任务内存残留，但会增加启动开销。 |
| `CONDUCTOR_IO_CONCURRENCY=4` | 仅针对 `io` 上的 `CoroutineIoJob`。每个任务最多并行 4 个独立操作，硬上限 32。 |
| `CONDUCTOR_COROUTINE_BUDGET=true` | 未配置时沿用进程预算开关。两种协程模式在 CPU 85%、内存 75% 以内，每个额外并发位预留 0.01 核、16 MiB，可调整 `CONDUCTOR_COROUTINE_RESERVE_CORES` 和 `CONDUCTOR_COROUTINE_RESERVE_MB`。有配额但缺用量时串行。独立 Job 的面板分别显示 CPU、内存余量不足或采样缺失。 |

`worker_reserve_cores`、`worker_reserve_mb` 和 `shrink_grace_seconds` 可手动调整。缺少配额时跳过对应维度。预算只控制新增进程，无法保证不发生 OOM。嵌入模式自有中间件可用 `JobResources::start()` 和 `JobResources::finish($start, $identifier)` 包围业务执行。

#### 一个任务内并发 I/O

继承 `Robin6750\LaravelConductor\CoroutineIoJob`，实现 `protected function operations(): array` 返回运行时创建的闭包列表，`protected function complete(array $results): void` 按输入顺序接收结果。`Conductor::dispatch` 默认选择 `io`，显式队列优先。

该实验模式使用 Swoole 协程调度器，未安装扩展、已在协程内或并发数为 1 时串行执行。每个操作都要支持串行回退，并使用独立、带超时、可协程让出的客户端。不要共享事务、连接或请求状态。不会自动把阻塞调用转换为异步。任意操作失败后停止领取新操作，等待已启动操作结束并抛出异常。Laravel 重试整个任务，所有副作用必须幂等。普通 Laravel 任务仍然逐条执行。

#### 独立 Job 协程消费

[Eloquent 与 Redis 连接池](docs/coroutine-jobs.zh-CN.md#连接池) 允许经过审核的 Job 在等待 MySQL 时让出执行权，并在 HTTP 请求前归还空闲连接。

[复杂 Job 为什么可以保留原有 `handle()`？](docs/coroutine-jobs.zh-CN.md#为什么复杂-job-不改-handle-也能提速) 查看查库、HTTP 请求和写回数据库如何在两个任务间交错执行。

A 等待 HTTP 响应时，同一个 PHP 进程可以发出 B、C、D 的请求。忽略本地开销，四次各 200 毫秒的等待可以从累计 800 毫秒缩短到约 200 毫秒。另一次[12 条任务的实测](docs/coroutine-jobs.zh-CN.md#实测速率)中，4 个槽位让吞吐量从 **7.3 条/秒提高到 19.2 条/秒**。

![一个 PHP 进程内的四次 HTTP 等待可以重叠](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/coroutine-timeline.svg)

如果每个 HTTP 请求需要独立重试，可以每次投递一个 Job，让适合并发的类实现 `Robin6750\LaravelConductor\CoroutineSafe`，保留原有同步 `handle()`。每条消息都有独立的 UUID、领取记录和重试次数。

启用 Conductor 后，[常驻消费者](docs/coroutine-jobs.zh-CN.md) 默认允许每个 `io` 进程同时执行最多 4 条同类标记任务。用 `CONDUCTOR_COROUTINE_SLOTS` 调整上限。使用 `Robin6750\LaravelConductor\Services\QueueSmartDispatch` 可统一处理画像路由、链式投递、批量投递和错峰派发。

### 模拟调整进程数

默认关闭动态调度。在面板「进程调度模拟」中，可以查看每条通用队列的在线进程数、估算忙碌率和集群目标。以 3 个 Pod 为例，把 `redis / smart-default` 的 `process_preview` 范围设为 `[2, 15]`，表示每个 Pod 保留 2 到 15 个进程，整组目标在 6 到 45 之间。请按实际部署修改范围，设为 `[]` 可关闭模拟。

每分钟采样一次。模拟按近 15 分钟入队速率、执行 P90 和 10 分钟消化积压的目标估算需求，同时为已领取任务预留容量。连续 3 分钟低负载后才显示可回收数量。心跳缺失、共享进程、采样中断或任务异常可能使建议暂停。Redis 已领取数只能近似反映忙碌进程，长任务可能超过心跳有效期。

模拟只写入短期观测缓存，不会启停消费者或修改 HPA 指标。

<a id="dashboard"></a>

## 📈 监控面板

侧栏把监控分成运行总览、任务分析、资源与扩缩容。切换到任务管理后，路由、画像、顺序队列和失败重试在面板内打开。滚动到底不会自动翻页，填写扩容或重试表单时也不会被父页面自动刷新打断。

容量表按所选时间窗口显示每分钟入队量和成功量。采样缺失时显示 —，扩缩容仍使用固定 15 分钟负载。

### 集群调度

从 v1.7.3 开始，水位矩阵按行展示队列、按列展示 Pod。格内数字为「在线进程数 / 配置上限」，水位高度表示两者的比例，虚线为分配到该 Pod 的目标参考值。橙色斜纹表示缺少心跳。点击水位可查看容器内存。

水位满格时，进程也可能全部空闲。请结合估算忙碌率和待处理数判断是否需要扩容。

![五个 Pod 的队列水位矩阵（模拟数据）](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/cluster.png)

图中 `high-cpu` 的五格都显示 `1/1`，只有一个任务已领取，估算忙碌率为 20%。`long-running` 的 14 个进程全部忙碌，还有 26 个任务待处理。五个 Pod 最多可运行 20 个长任务进程，所以可以先从 14 增至 18，Pod 目标仍为 5。

<a id="cpu"></a>

### 如何排查 CPU 突增

1. **对齐时间。** 将容器 CPU 曲线、Pod 创建时间、镜像版本和进程数放在同一时区比较。新 Pod 同时启动且几乎没有任务时，检查 Laravel 启动开销。已有 Pod 内增加子进程也会产生启动开销。
2. **按队列核对负载。** 对照入队量、已领取数、执行 P90 和端到端 P99。短任务可能在两次快照之间结束。按 10 秒统计应用日志中的任务开始数和活跃进程数，结合 Pod 名和 PID 去重。
3. **区分同步调用和 Redis 投递。** 一个 Redis 批任务用 `dispatchSync` 处理 100 个明细，只占用一个消费者。把同步调用单独统计，避免把它们当成新增积压或重复计算父子耗时。
4. **验证瓶颈。** 对照 CPU 配额、限流和进程采样。执行耗时包含数据库和网络等待。若确认是批量计算导致的峰值，先在测试环境限制该类任务并发，再比较 CPU、积压消化时间和其他队列的端到端 P99。

### 队列总览

以下三张截图来自早期版本，使用模拟任务和负载数据。

先看待处理趋势，再对照入队和完成速率、端到端 P99 以及消费组的扩缩容建议。

![Conductor 1.4 运行总览（隔离测试数据）](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/panel.png)

### 分发路由

查看每种 Job 实际进入的队列，区分自动选择与显式指定。

![任务到资源池的分发路径](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/routing.png)

### 📊 任务画像

将加权耗时、内存峰值与缓存路由放在一起，判断任务为什么进入某个资源池。

![任务画像与缓存路由](https://raw.githubusercontent.com/675076143/Laravel-Conductor/main/docs/screenshots/profiles.png)

| 路径 | 内容 |
| --- | --- |
| /conductor | 积压、吞吐、执行和端到端分位数、内存排行、容器及扩缩容建议 |
| /conductor/routing | 自动和显式分发路径 |
| /conductor/profiles | 任务画像、推算队列和命中缓存 |
| /conductor/failed | Redis 失败记录、异常类型和手工重试 |
| /conductor/ordered | 按业务键查看队头状态、等待数和阻塞时间。默认显示摘要，确认业务键不含敏感信息后可启用 `ordered_labels`，标签保存 7 天 |
| /conductor/metrics | Prometheus 文本指标 |

历史图表只统计已结束的分钟，可选 5、15、30、60 分钟。执行时间从开始消费计时，端到端耗时从首次入队计时，包含等待、延迟及自动重试。分位数由直方图估算。

容器 CPU 和内存读取 Linux cgroup，缺失时不能视作零。长时间运行的任务可能暂时无法发送 worker 心跳。

<a id="failures"></a>

## 🔄 失败与重试

Conductor 监听 Laravel 的 JobFailed 事件，只收集名为 `redis` 的队列连接上有 UUID 的 Redis Job。关闭面板指标采样仍保留失败记录。

记录和有序组恢复数据放在队列 Redis，默认保留 10080 分钟（7 天）。失败量大或载荷较大时请评估 Redis 容量。失败载荷包含业务数据，须限制 Redis 访问。列表只读取摘要，不向浏览器发送异常正文、堆栈或序列化任务。

有重试权限的用户可以点击失败任务名称，按需查看该条消息的投递参数。面板只解析保存的字段，不加载 Job 类或查询模型。常见密码、令牌等字段会被隐藏，业务自定义字段仍可能含敏感信息，请限制重试权限。加密、超过 512 KiB 或格式不支持的消息不会展开。Conductor 确认重试成功后删除原始消息，建议先查看参数再重试。

手动重试使用新 UUID，尝试次数从头计算，保留原有的绝对 retryUntil 截止时间。

已过期的任务不能重试。

每条记录只能通过面板领取一次重试资格。若推送结果不确定，状态显示“待核实”，请用新 UUID 检查执行情况。

Laravel 自身的 failed_jobs 机制仍独立运行。避免再用 queue:retry 重放同一任务，这两个入口不共享去重记录。

<a id="migration"></a>

## 🔌 接入已有 Redis 队列

从 1.1 起，如果你的应用已经有自己的 Redis 驱动、监控事件和失败重试入口，可以使用嵌入模式。以下配置适用于已经使用同一有序协议和画像表结构的应用。

```php
// config/conductor.php
return [
    'enabled' => true,
    'embedded' => true,
    'ordered_prefix' => 'smart_ordered',
    'profile_table' => 'job_profiles',
    'decision_prefix' => 'job_queue_decision',
    'panel_prefix' => 'queue-panel',
    'metrics_connection' => 'queue-panel',
    'route_name' => 'smart-queue',
];
```

嵌入模式仅注册配置和视图。应用负责路由、鉴权、采样、失败存储与队列事件。保留原有的失败仓库及重试入口，避免同一任务可从两个系统重放。自定义画像表由应用管理。

自定义 Redis 驱动需要实现 `OrderedQueue`，引入 `InteractsWithOrderedQueue` 并在有序重试时调用 `retryOrdered`。这些接口沿用原始任务 UUID、分组和领取凭据。只改前缀无法转换其他格式的队列。

滚动升级前，在隔离 Redis 验证旧版本投递、新版本确认以及反向流程。保持连接、Redis 前缀、队列名、业务键摘要和序列化类一致。若未验证协议兼容，请先排空旧任务。

## 从 1.2 升级

更新 Composer 依赖、刷新配置与视图缓存并重启常驻消费者。无需新增数据库迁移。已发布配置文件的应用可按需补充以下设置。

### 滚动发布与停用队列

从 1.4.1 起，面板在新旧 Pod 心跳重叠时显示「发布中」。例如上次有效目标为 6，发布期间暂时看见 9 个 Pod，面板仍显示目标 6，并标明上次计算时间。若有新的扩容缺口，优先计算扩容。弹性池缩容要求同一批 Pod 连续稳定 5 分钟，成功耗时样本不足 30 时需要 10 分钟。固定进程池分别为 15 和 30 分钟。面板显示距离重新评估的预计时间，最终是否缩容仍取决于负载与历史峰值。

停用专用消费者后，从监听配置移除旧队列，并按连接将旧名称加入观测清单。

```php
'retired_queues' => ['redis' => ['old-import']],
```

旧队列仍参与 Redis 快照采集，默认折叠。发现延迟任务、未确认任务、顺序等待或采样异常时自动展开。该设置不会迁移或删除消息。

### 扩缩容与主动回队

如果某类任务主动等待上游数据，增加消费者不会让等待提前结束。可以在 config/conductor.php 登记这类任务。

```php
'deferred_jobs' => [App\Jobs\WaitForReport::class],
```

默认列表为空。只有匹配完整类名的主动回队才从容量计算中扣除，面板仍显示全部回队。异常重试、最终失败、领取超时和实际积压继续生效。明细不全时保留保护。不要将所有重试任务加入列表。

从 1.4 起，可以按队列的启动次数放宽回队保护。以下示例适合使用主动释放等待外部条件的应用。

```php
'ignore_explicit_releases' => true,
'retry_tolerance_percent' => 1,
```

默认值分别为 `false` 和 `0`。开启后，主动释放不再单独阻止缩容。队列窗口内至少启动 30 次，且异常重试占启动次数的比例严格低于配置值时，容量计算才会忽略这些重试。1 次重试、100 次启动仍受保护，101 次启动则通过比例检查。未分类回队、明细缺失、最终失败和积压仍保留保护。事件计数与吞吐统计保持原值。

面板、手动下限和 Prometheus 共用生效建议。手动下限只会提高目标。滚动发布时面板显示沿用建议的采样时间，读取指标不会延长历史值的有效期。

Prometheus 新增 `conductor_queue_recommendation_timestamp_seconds` 以区分新建议和保留值，另有 `conductor_queue_pending_jobs` 统计待消费、延迟及已领取总量。评估可扩容积压仍使用 `conductor_queue_length`。

### 容器与进程内存

```dotenv
CONDUCTOR_MEMORY_DETAILS=true
CONDUCTOR_RECYCLE_MB=512
```

两项默认分别为 false 和 0。Linux 容器可按需启用明细，点击容器用量查看最近一小时内的分钟趋势、工作集、OOM Kill 次数以及 RSS 最高的 10 个进程。需要可读的 cgroup、/proc 和可写的 /dev/shm 才能关联最近任务。RSS 包含进程历史开销，不能归因于单个 Job。

回收阈值按单个 PHP 进程的已分配内存计算，单位 MiB。消费者在任务结束、下一次领取前回收循环引用及分配器缓存。若仍达到阈值，则退出并由进程管理器重启。仅在已配置自动重启的常驻消费者启用。需要临时提高 PHP 内存上限时可使用 `Robin6750\LaravelConductor\Services\QueueMemoryLimit::run(1024, $callback)`。

嵌入模式默认保留宿主布局。设置 `embedded_panel => true` 后可复用完整侧栏、容量和内存详情。宿主继续注册路由、中间件和事件监听，用 `panel_title` 指定名称，并将 `scale_ability`、`retry_ability` 对应到宿主权限。按钮可见性不能替代 POST 路由的授权和限流。

任务可实现 `CommandLabel` 标识命令，或实现 `ObservationMetadata` 提供 `probe_run_id`。迁移前的失败记录由 `legacy_failure_prefix` 启用，`legacy_queue_map` 指向新的消费队列，`legacy_retry_defaults` 按旧队列补齐缺失的 `maxTries` 和 `timeout`。有序任务不可跨队列重试。

宿主可以通过 `redis_observer` 指定自己的观测类，实现 `redis(string $connection, string $queue, string $raw, bool $released): void`，避免重复记录投递和释放事件。

## 从 1.1 升级

运行 `composer update robin6750/laravel-conductor` 并重启常驻消费者。无需迁移已有表或更改 Redis 前缀。MySQL 画像采样改用唯一键原子更新，请保留 `job_class` 唯一索引。其他数据库沿用原有事务。

嵌入模式继续由宿主注册路由和权限。宿主可用 `conductor.capacity_pools` 显式指定允许设置下限的消费组，默认使用已配置的消费组和 `smart-worker`。

## 🧭 从依赖 Horizon 的版本升级

- 先确保目标队列都有原生 worker 接管。包仍会注册 Redis 连接器，不能与另一个接管同一连接器的包同时使用。
- 默认不读取旧失败记录。若旧 Horizon 5 使用相同 Redis 库，在 config/conductor.php 中将 `legacy_failure_prefix` 设为原完整前缀。失败页会出现迁移前记录入口，按原时间读取最近 7 天的数据，不批量搬运任务。
- 只允许重试原 redis 连接上的共享队列任务。退役队列需显式配置 `'legacy_queue_map' => ['default' => 'smart-default']`。有序任务不跨队列重映射。重试会在旧记录写入新 UUID，请先关闭旧重试入口，核实业务幂等性和任务超时策略。旧记录过期后移除前缀配置。
- 保持 Redis 库和前缀不变。在切换期间暂停有序投递并排空在途任务，生产者和消费者使用相同版本。升级后重启常驻进程并刷新配置与路由缓存。无需新增数据库迁移。

## 🧪 集成测试

在包根目录安装依赖，准备 PHP SQLite 扩展和独立 Redis 7 实例。以下示例使用本地 Unix socket 和随机键前缀。不要连接生产 Redis。

```bash
composer install
dir=$(mktemp -d)
touch "$dir/isolated-test"
redis-server --port 0 --unixsocket "$dir/redis.sock" --dir "$dir" --daemonize yes
CONDUCTOR_TEST_SOCKET="$dir/redis.sock" composer test
redis-cli -s "$dir/redis.sock" shutdown nosave
```
