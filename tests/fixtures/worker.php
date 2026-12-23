<?php
// Disposable process fixture. Never connect to application queues.
$dir = getenv('CONDUCTOR_WORK_TEST');
if (!$dir || !is_file($dir.'/isolated-test')) {
    exit(1);
}
if (($argv[1] ?? null) === 'queue:work') {
    $pid = getmypid();
    $queue = substr($argv[3], 8);
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, static function () use ($dir, $pid) {
        usleep(500000);
        file_put_contents("$dir/finished-$pid", 'done');
        exit(0);
    });
    file_put_contents("$dir/live-$pid", $queue);
    if ($queue === 'smart-default' && count(glob("$dir/recycle-*")) < 4) {
        touch("$dir/recycle-$pid");
        exit(12);
    }
    while (true) {
        sleep(1);
    }
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = new Illuminate\Foundation\Application($dir);
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->instance('config', new Illuminate\Config\Repository([
    'conductor' => ['elastic_workers' => true, 'pod_name' => 'a', 'container_name' => 'smart-worker',
        'panel_prefix' => 'test', 'scope' => 'isolated'] + require dirname(__DIR__, 2).'/config/conductor.php',
    'cache' => ['default' => 'redis', 'stores' => ['redis' => ['driver' => 'redis', 'connection' => 'default']]],
    'database' => ['redis' => ['client' => 'phpredis', 'options' => ['prefix' => 'fixture:'],
        'default' => ['host' => "$dir/redis.sock", 'port' => 0, 'database' => 0]]],
]));
$app->register(Illuminate\Redis\RedisServiceProvider::class);
$app->register(Illuminate\Cache\CacheServiceProvider::class);
$label = 'redis / smart-default';
$snapshot = ['time' => time(), 'fleet' => ['containers' => 1, 'instances' => [
    'a/smart-worker' => ['role' => 'smart-worker', 'queues' => [$label => 2]],
], 'process_preview' => [$label => ['target' => 2, 'busy' => 0]]]];
cache()->store('redis')->put('test:v1', $snapshot, 90);
$command = new Robin6750\LaravelConductor\Console\Work();
$command->setLaravel($app);
exit((new Symfony\Component\Console\Tester\CommandTester($command))->execute([]));
