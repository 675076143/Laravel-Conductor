# 用 CoroutineSafe 并发消费独立任务

[English](coroutine-jobs.md) · **简体中文**

> [!IMPORTANT]
> 启用 Conductor 后，标记为 `CoroutineSafe` 的独立任务默认参与协程消费。先检查依赖和中间件是否共享可变状态。

## 为什么一个进程能更快清空队列？

假设队列里已有四家店的状态查询 A、B、C、D。每个任务发一次 HTTP 请求，等 200 毫秒后收到响应。先忽略本地计算和调度开销。

![一个槽位依次等待 800 毫秒，四个槽位重叠等待约 200 毫秒](coroutine-timeline.svg)

- **一个槽位**下，A 收到响应后，进程才开始 B。四次等待相加，约需 800 毫秒。
- **四个槽位**下，A 调用 `curl_exec()` 等待网络时，Swoole 暂停 A，让 B、C、D 依次发出请求。哪个响应先到，对应的协程就可以继续运行。四次等待大部分重叠，约需 200 毫秒。

每家店的接口仍然耗时 200 毫秒。D 提前了约 600 毫秒发出请求，这才是整批更快的原因。每个 `handle()` 内的执行顺序保持不变，不同任务的完成顺序可能变化。

## 实测速率

[集成测试](../tests/coroutine-jobs.php) 先将 12 条独立消息全部入队，再对消费过程计时。每条消息依次请求本地 HTTP 服务 4 次，服务端每次等待 30 毫秒。两组都只用一个 PHP 消费进程。

| 每批最多领取 | 消费 12 条的总耗时 | 吞吐量 |
| --- | ---: | ---: |
| 1 条 | 1,640.3 ms | 7.3 条/秒 |
| 4 条 | 625.5 ms | 19.2 条/秒 |

这次本地测试的吞吐量提高到 **2.62 倍**。计时不含投递过程，不能据此推算线上端到端 P99。若每 10 秒只投递 10 条，且一轮任务在下轮投递前已经处理完，增加并发也不会提高长期平均消费量。

### 什么情况下收益有限？

只有原生 cURL 网络等待会让出执行权。PHP 计算、同步 PDO 和 Redis 调用仍会占住进程。当前按批执行，假如 A、B、C 用了 100 毫秒，D 用了 2 秒，下一批也要等 D 完成。

用相同的待消费任务分别测试 1、2、4 个槽位。比较每秒成功任务数、队列等待时间和端到端 P99。成功吞吐量停止增长时，优先选择更小的并发数。

## 为什么复杂 Job 不改 handle() 也能提速？

**可以让 HTTP 等待和其他任务的工作重叠。当前能控制到传输方式，不能按 URL 或代码行选择。** [CoroutineSafe](../src/CoroutineSafe.php) 是一个空接口。它告诉消费者这个 Job 允许和其他 Job 交错执行。它不会分析或改写 PHP 代码。

假设一个 Job 先查店铺，再通过 Laravel HTTP 客户端查询状态，最后整理结果并写回数据库。示例使用下文的本地模拟服务，假设 `stores` 表包含 `id` 和 `status` 两列，每条消息处理不同的店铺。如果已有这样的 `handle()`，只需导入并实现接口即可参与调度。

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Robin6750\LaravelConductor\CoroutineSafe;

class CheckStatus implements ShouldQueue, CoroutineSafe
{
    public int $timeout = 30;

    use \Illuminate\Bus\Queueable;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        $store = DB::table('stores')->where('id', $this->id)->first();
        if (!$store) {
            return;
        }

        $response = Http::timeout(3)
            ->get('http://127.0.0.1:18771/status', ['store' => $store->id])
            ->throw();

        $status = strtolower(trim($response->body()));
        DB::table('stores')->where('id', $store->id)->update(['status' => $status]);
    }
}
```

### 哪些步骤会让出执行权？

下面是一个 500 毫秒任务的假设耗时，用来估算等待占比。它与上面的基准测试分开计算。

| 步骤 | 耗时 | 同一进程能否在这段时间运行另一个 Job？ |
| --- | ---: | --- |
| Eloquent 或同步 PDO 查询 | 20 ms | 不能 |
| 兼容的原生 cURL 网络等待 | 450 ms | 能 |
| PHP 解析响应、计算结果 | 20 ms | 不能 |
| 同步写库 | 10 ms | 不能 |

四条任务串行约需 2 秒。假设四条同时就绪，每次查询后立即发出请求，依次在第 20、40、60、80 毫秒开始等待。首条响应在第 470 毫秒到达，随后每条任务需要 30 毫秒处理和写库。理想情况下约 590 毫秒完成整批。实际耗时还取决于网络、同步操作和调度开销。

```text
Http::get() / Http::post() / SDK
  → Guzzle CurlHandler
  → curl_exec()
  → SWOOLE_HOOK_NATIVE_CURL
  → 挂起当前 Job → 执行其他就绪 Job → 从原调用处恢复
```

直接使用原生 cURL 也可以走这条路径。使用 Guzzle 时要确认实际的 Handler。若 SDK 选择 PHP 流或自定义阻塞传输，这个 Hook 就无法接管它。

### 一次请求在哪里暂停？

[实验消费者](../src/Experimental/CoroutineWorker.php) 为每条符合条件的消息创建一个协程，整个 Job 都在该协程中执行。调度器只开启 `SWOOLE_HOOK_NATIVE_CURL`。当 `Http::get()` 经 Guzzle 使用受支持的原生 cURL 调用时，Swoole 可以在等待网络的地方保存当前协程的调用栈和局部变量，先执行其他就绪协程。响应到达后，原协程从暂停处继续，拿到自己的响应。业务代码仍按同步方式读取返回值，无需写 `await` 或回调。

| 执行阶段 | 店铺 A | 店铺 B |
| --- | --- | --- |
| 1 | 同步查库，发出 HTTP 请求并挂起 | 等待执行 |
| 2 | 等待响应 | 同步查库，发出 HTTP 请求并挂起 |
| 3 | 继续等待 | 假设 B 先收到响应，整理结果、写库并确认消息 |
| 4 | 收到响应，整理结果、写库并确认消息 | 已完成 |

这解释了为什么任务里有 SQL 也可能提速。A 等响应时，进程可以执行 B 的 SQL。**同步 SQL 本身仍会阻塞整个进程**。如果 B 的 SQL 正在执行，即使 A 的响应已经到达，A 也要等 PHP 能继续调度。

**如何验证实际发生了重叠？** 给本地模拟服务记录每个店铺请求的开始和结束时间。在一次单进程、4 槽位的 SQLite 测试中，四个独立的本地服务分别监听 18771 至 18774 端口，每家店访问对应端口。每次等待 150 毫秒，返回对应店铺的状态。第一条响应发出前，服务端已收到全部 4 条请求。4 条消息分别确认，4 行数据都写入了对应的结果。复测时单个 PHP 测试端口也出现过串行响应，建议用独立端口确认等待是否重叠。这项测试验证的是上面的混合任务示例，与前面的 12 条任务吞吐量测试分开进行。

### 能否只并发指定的 HTTP 调用？

- **跨 Job 重叠等待**　同一进程里要有多条可运行的消息。封装在 SDK 或中间件里的兼容 cURL 调用也可能挂起。自定义传输、PHP 流或其他阻塞客户端不能仅凭 `Http::` 这个调用形式判断，需用真实客户端验证。
- **同一个 Job 的两个请求**　先调用 `get(A)` 再调用 `get(B)`，B 仍要等 A 返回。若两者独立且需要一起汇总，使用 [CoroutineIoJob](../src/CoroutineIoJob.php) 显式列出并发操作。若必须单独重试，分成两条消息。
- **只允许某一段交错执行**　将这段工作拆成独立的 Job，或保持原 Job 串行。当前没有为单个请求设置开关的 API。不要在多个协程共享的进程中临时切换 Hook。

> [!WARNING]
> 不要在共享数据库连接上跨 HTTP 等待持有事务或行锁。若 A 设置了全局租户后挂起，B 可能改写它。局部变量能恢复，Facade、单例和静态状态仍然共享。请检查中间件和依赖，无法隔离时不要添加标记。

### 反例：持有行锁时发出 HTTP 请求

下面的代码不适合直接标记为 `CoroutineSafe`。

```php
DB::transaction(function () {
    $store = DB::table('stores')->where('id', $this->id)->lockForUpdate()->first();
    if (!$store) {
        return;
    }

    $response = Http::timeout(3)
        ->get('http://127.0.0.1:18771/status', ['store' => $store->id])
        ->throw();
    DB::table('stores')->where('id', $store->id)->update(['status' => $response->body()]);
});
```

请求挂起期间事务仍然打开，另一个 Job 可能复用这条连接。若业务允许，可先读取记录和版本号，在事务外完成 HTTP 请求，再以版本号为条件更新。版本已改变时重新读取并判断是否重试。若业务要求全程持锁，请保留串行处理。

## 如何选择并发方式？

| 业务需求 | 实现 | 失败后的行为 |
| --- | --- | --- |
| 每家店独立确认、独立重试 | 每家店投递一个实现 `CoroutineSafe` 的 Job | 仅失败消息按重试策略处理 |
| 同一任务内多个请求需要汇总结果 | 继承 `CoroutineIoJob` | Laravel 重试整个 Job |
| 同一个业务对象必须按入队顺序执行 | `Conductor::dispatchOrdered()` | 保留有序队列规则，不进入协程并发 |

## 常驻消费与并发数

使用 `conductor:work` 或 `php artisan queue:work redis --queue=io`。自动路由优先将标记任务投到 `io`，显式队列优先。使用 Conductor 的 Redis 连接器、Swoole 原生 cURL Hook 和 pcntl。缺少运行条件时由 Laravel 串行消费。设置 `CONDUCTOR_COROUTINE_JOBS=false` 并刷新配置、重启常驻进程可回退。

`CONDUCTOR_COROUTINE_SLOTS` 是单个进程的上限，默认 4，范围 1–32。开启 `CONDUCTOR_RESOURCE_BUDGET=true` 后，每批沿用 WorkerBudget 的 CPU 和内存预算。默认按 CPU 配额的 85%、内存上限的 75% 计算余量，每份预留 0.1 核和 128 MiB。两份及以上使用完整上限，一份减半，零份串行。已有配额但缺少用量样本时串行，无配额的维度不参与限制。多个进程会共享容器余量，这不是全局硬限额。

[IoWorker](../src/Queue/IoWorker.php) 只领取队首连续同类、相同显式超时（1–120 秒）的普通明文消息。遇到其他类型或有序任务立即停止配对，不等待凑批。每条消息独立确认、回队和重试。进程硬超时会终止同批仍在执行的任务，未确认消息在 180 秒预留期满后可重领。外部写入必须幂等。先从 4 开始，固定进程数，对比 1、2、4、8 下的成功吞吐、P99、重试和内存，再选择满足目标的最小值。

## 连接池

默认只开启 cURL Hook。需要在 Eloquent 查询期间切换任务时，在 `config/conductor.php` 中为已审核的 `CoroutineSafe` 类配置以下选项，设置 `CONDUCTOR_CONNECTION_POOLS=true`，刷新配置并重启消费者。先在隔离环境验证。仅支持 Conductor 的 `--queue=io` 常驻子进程、Laravel 8、mysqlnd、单地址 MySQL 和独立 PhpRedis。驱动或容器绑定不符合条件时不安装协程连接管理器。池内访问未列出的数据库、读写分离连接或 Redis Cluster 会抛出异常。

```php
'connection_pools' => [
    'enabled' => env('CONDUCTOR_CONNECTION_POOLS', false),
    'jobs' => [CheckStatus::class],
    'databases' => ['mysql'],
    'mysql' => 2,
    'redis' => 4,
    'wait_seconds' => 2,
    'idle_seconds' => 60,
],
```

每进程每个 MySQL 连接名最多 2 条连接，每个 Redis 名称的业务池和队列池各最多 4 条。并发数同时受 Redis 池上限和进程预算约束。估算实例连接数时，还应乘上最大进程数和滚动发布期间的 Pod 数，并加上非池化连接。等待超时会抛出异常，走 Laravel 原有重试策略。空闲连接在后续消费循环和借用时清理。

每条消息拥有独立的 Eloquent 连接对象、事务回调和 Redis 会话。Laravel HTTP 客户端触发 `RequestSending` 时归还当前任务空闲的 MySQL 连接，下一次查询再借。其他客户端可以在安全边界调用 `Robin6750\LaravelConductor\Pool\JobScope::releaseIdle()`。事务中不会提前归还。任务结束时清理未提交事务，丢弃状态不明的连接。队列确认不会复用业务 Redis 的事务连接。

仅选择使用固定配置、短事务和普通查询的任务。TCP Hook 会影响进程内其他 TCP 客户端。不要跨任务持有客户端、原生 PDO、语句、Redis 锁或游标，不要依赖会话变量、临时表、动态租户配置、存储过程或嵌套协程。列表是显式安全承诺，无法自动识别所有会话状态。

集群调度页在收到心跳后展示池统计。等待 P99 是每个进程最近 256 次成功借用的 P99 中的最大值。等待超时单独计数。回退时关闭连接池并刷新配置、重启消费者，保留原有 HTTP 协程。

## 隔离测试单批任务

下方使用前面的 `CheckStatus` 示例。

在独立的 Laravel 测试进程中配置专用 Redis，设置 `block_for` 为 `null`。确保没有其他消费者读取这个测试队列。

```php
use Robin6750\LaravelConductor\Conductor;
use Robin6750\LaravelConductor\Experimental\CoroutineWorker;

config(['conductor.coroutine_jobs' => true]);

foreach (range(1, 4) as $id) {
    Conductor::dispatch(new CheckStatus($id));
}

$consumer = new CoroutineWorker(app('queue')->connection('redis'), app('queue.worker'));
$processed = $consumer->runOnce(4);
```

1. **路由**　开关开启时，自动路由才会把标记任务送入 `io`。显式指定队列时尊重调用方的选择。
2. **领取**　[实验消费者](../src/Experimental/CoroutineWorker.php) 逐条从 Redis 领取消息。`runOnce(4)` 本次最多领取 4 条，参数范围为 1 到 32。遇到第一条不符合条件的消息就停止领取，等已启动的协程结束，再串行处理该消息。
3. **执行**　每条消息单独调用 Laravel 的 `Worker::process()`，保留 UUID、领取和重试记录。若 B 失败，已确认的 A、C、D 不随 B 重试。进程在外部写入完成后、确认消息前崩溃，任务仍可能再次执行，因此写操作需要幂等。
4. **返回**　返回值是尝试处理的消息数，包含失败的尝试。下一批需要再次调用 `runOnce()`。`CONDUCTOR_IO_CONCURRENCY` 控制的是 `CoroutineIoJob` 内的并发操作。

## 复现实验

准备一次性 Linux 容器，只开放回环网络。安装项目依赖、SQLite、PhpRedis、具备原生 cURL Hook 的 Swoole 6、pcntl 和 POSIX。按[集成测试说明](../README.md#tests)启动独立 Redis，保留测试标记文件和套接字，实验结束后再关闭。不要连接业务 Redis。

先启动本地模拟服务。

```sh
PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:18771 tests/fixtures/store-http.php
```

在同一容器的另一个终端中，将 `dir` 设置为前面创建的 Redis 套接字目录，再运行以下命令。

```sh
CONDUCTOR_TEST_SOCKET="$dir/redis.sock" php tests/integration.php --coroutine-jobs
```

测试还会强制终止临时消费者，验证已确认的消息不会随未确认的消息一起恢复。

## 隔离边界

每条消息有独立的处理器解析容器，但全局辅助函数、Facade、事件监听器和 PHP 静态变量仍由整个进程共享。不要跨协程共享事务、认证信息、租户或请求状态。协程执行期间不将进程级 CPU 和堆内存变化归到单个 Job。

实验消费者尚未实现守护进程信号处理、独立硬超时、领取续期和按槽位回收内存。请显式设置 HTTP 超时，确保从领取到整批处理结束的时间小于 Redis 的 `retry_after`。

## 批量路由和实际并发

开启协程后，省略队列参数时，全部实现 `CoroutineSafe` 的非空平铺批次自动进入 `io`。混合批次和含链的批次保留默认队列，显式指定的队列始终优先。Laravel 继续管理批次完成和逐条重试。

集群调度按完整分钟统计符合条件的执行尝试，包含重试。命中表示进入 Swoole 调度器，重叠表示同一进程内同时有至少两个未完成的任务。槽位填充率用领取数除以各次调度的可用槽位总数，包含串行回退。提高并发前请先查看回退原因。进程在协程批次上报前退出会缺少该批次样本。
