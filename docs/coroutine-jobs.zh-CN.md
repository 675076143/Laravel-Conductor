# 用 CoroutineSafe 并发消费独立任务

[English](coroutine-jobs.md) · **简体中文**

> [!IMPORTANT]
> 仅供隔离测试，默认关闭。需要包含 `CoroutineSafe` 的 Conductor 版本。生产环境的 `conductor:work` 不会启动实验消费者。

## 为什么一个进程能更快清空队列？

假设队列里已有四家店的状态查询 A、B、C、D。每个任务发一次 HTTP 请求，等 200 毫秒后收到响应。先忽略本地计算和调度开销。

![一个槽位依次等待 800 毫秒，四个槽位重叠等待约 200 毫秒](coroutine-timeline.svg)

- **一个槽位**下，A 收到响应后，进程才开始 B。四次等待相加，约需 800 毫秒。
- **四个槽位**下，A 调用 `curl_exec()` 等待网络时，Swoole 暂停 A，让 B、C、D 依次发出请求。哪个响应先到，对应的协程就可以继续运行。四次等待大部分重叠，约需 200 毫秒。

每家店的接口仍然耗时 200 毫秒。D 提前了约 600 毫秒发出请求，这才是整批更快的原因。每个 `handle()` 内的执行顺序保持不变，不同任务的完成顺序可能变化。

### 实测速率

[集成测试](../tests/coroutine-jobs.php) 先将 12 条独立消息全部入队，再对消费过程计时。每条消息依次请求本地 HTTP 服务 4 次，服务端每次等待 30 毫秒。两组都只用一个 PHP 消费进程。

| 每批最多领取 | 消费 12 条的总耗时 | 吞吐量 |
| --- | ---: | ---: |
| 1 条 | 1,640.3 ms | 7.3 条/秒 |
| 4 条 | 625.5 ms | 19.2 条/秒 |

这次本地测试的吞吐量提高到 **2.62 倍**。计时不含投递过程，不能据此推算线上端到端 P99。若每 10 秒只投递 10 条，且一轮任务在下轮投递前已经处理完，增加并发也不会提高长期平均消费量。

### 什么情况下收益有限？

只有原生 cURL 网络等待会让出执行权。PHP 计算、同步 PDO 和 Redis 调用仍会占住进程。当前按批执行，假如 A、B、C 用了 100 毫秒，D 用了 2 秒，下一批也要等 D 完成。

用相同的待消费任务分别测试 1、2、4 个槽位。比较每秒成功任务数、队列等待时间和端到端 P99。成功吞吐量停止增长时，优先选择更小的并发数。

## 如何选择并发方式？

| 业务需求 | 实现 | 失败后的行为 |
| --- | --- | --- |
| 每家店独立确认、独立重试 | 每家店投递一个实现 `CoroutineSafe` 的 Job | 仅失败消息按重试策略处理 |
| 同一任务内多个请求需要汇总结果 | 继承 `CoroutineIoJob` | Laravel 重试整个 Job |
| 同一个业务对象必须按入队顺序执行 | `Conductor::dispatchOrdered()` | 保留有序队列规则，不进入协程并发 |

## 运行一批任务

给现有 Job 增加标记接口。请先检查 `handle()`、中间件和所有依赖，确认任务挂起时没有共享的可变状态。

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Robin6750\LaravelConductor\CoroutineSafe;

class CheckStatus implements ShouldQueue, CoroutineSafe
{
    use \Illuminate\Bus\Queueable;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        // 保留现有同步 HTTP 调用，并显式设置超时。
    }
}
```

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

1. **路由**　只有在 `testing` 环境且开关开启时，自动路由才会把标记任务送入 `io`。显式指定队列时尊重调用方的选择。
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
