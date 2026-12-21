<?php

namespace Robin6750\LaravelConductor\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Job Profile Model
 *
 * 记录各种 Job 的性能画像数据
 * 用于智能队列调度系统决定 Job 应该分配到哪个队列
 */
class JobProfile extends Model
{
    public function getTable()
    {
        return $this->table ?? config('conductor.profile_table', 'conductor_job_profiles');
    }

    public static function recordSample(string $jobClass, float $duration, int $memoryPeak, bool $success): void
    {
        $model = new static();
        $db = $model->getConnection();
        if ($db->getDriverName() !== 'mysql') {
            static::updateProfile($jobClass, $duration, $memoryPeak, $success);
            return;
        }

        $table = $db->getQueryGrammar()->wrapTable($model->getTable());
        $weight = (float) config('conductor.initial_sample_weight', 1.0);
        $now = $model->freshTimestampString();
        // MySQL 按从左到右求值，先根据旧执行次数计算均值，再增加计数。
        $db->statement("INSERT INTO {$table}
            (job_class, avg_duration, avg_memory_peak, last_duration, last_memory_peak,
             total_executions, success_count, failure_count, is_active, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 1, ?, ?, 1, ?, ?)
            ON DUPLICATE KEY UPDATE
                avg_duration = IF(total_executions = 0, ?, avg_duration * 0.7 + ? * 0.3),
                avg_memory_peak = IF(total_executions = 0, ?, avg_memory_peak * 0.7 + ? * 0.3),
                last_duration = ?, last_memory_peak = ?, total_executions = total_executions + 1,
                success_count = success_count + ?, failure_count = failure_count + ?,
                is_active = 1, updated_at = ?", [
            $jobClass, $duration * $weight, $memoryPeak * $weight, $duration, $memoryPeak,
            (int) $success, (int) !$success, $now, $now,
            $duration * $weight, $duration, $memoryPeak * $weight, $memoryPeak,
            $duration, $memoryPeak, (int) $success, (int) !$success, $now,
        ]);
    }

    protected $fillable = [
        'job_class',
        'avg_duration',
        'avg_memory_peak',
        'last_duration',
        'last_memory_peak',
        'total_executions',
        'success_count',
        'failure_count',
        'is_active'
    ];

    protected $casts = [
        'avg_duration' => 'float',
        'avg_memory_peak' => 'integer',
        'last_duration' => 'float',
        'last_memory_peak' => 'integer',
        'total_executions' => 'integer',
        'success_count' => 'integer',
        'failure_count' => 'integer',
        'is_active' => 'boolean'
    ];

    /**
     * 获取或创建 Job 画像
     *
     * @param string $jobClass
     * @return JobProfile
     */
    public static function getOrCreate(string $jobClass): self
    {
        return static::firstOrCreate(
            ['job_class' => $jobClass],
            [
                'avg_duration' => 0,
                'avg_memory_peak' => 0,
                'last_duration' => 0,
                'last_memory_peak' => 0,
                'total_executions' => 0,
                'success_count' => 0,
                'failure_count' => 0,
                'is_active' => true
            ]
        );
    }

    /**
     * 更新 Job 画像数据
     *
     * @param string $jobClass
     * @param float $duration
     * @param int $memoryPeak
     * @param bool $success
     * @return JobProfile
     */
    public static function updateProfile(
        string $jobClass,
        float $duration,
        int $memoryPeak,
        bool $success = true
    ): self {
        if ((new static())->getConnection()->getDriverName() === 'mysql') {
            static::recordSample($jobClass, $duration, $memoryPeak, $success);
            return static::where('job_class', $jobClass)->firstOrFail();
        }

        // 使用数据库事务确保数据一致性
        return DB::transaction(function () use ($jobClass, $duration, $memoryPeak, $success) {
            static::query()->insertOrIgnore([
                'job_class' => $jobClass, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $profile = static::where('job_class', $jobClass)->lockForUpdate()->firstOrFail();

            // 计算新的平均值
            $totalExecutions = $profile->total_executions + 1;
            $successCount = $profile->success_count + ($success ? 1 : 0);
            $failureCount = $profile->failure_count + ($success ? 0 : 1);

            // 使用加权移动平均，避免历史数据过度影响当前判断
            $alpha = $profile->total_executions ? 0.3 : (float) config('conductor.initial_sample_weight', 1.0); // 权重因子，越大越重视最新数据
            $newAvgDuration = $profile->avg_duration * (1 - $alpha) + $duration * $alpha;
            $newAvgMemoryPeak = $profile->avg_memory_peak * (1 - $alpha) + $memoryPeak * $alpha;

            $profile->update([
                'avg_duration' => $newAvgDuration,
                'avg_memory_peak' => $newAvgMemoryPeak,
                'last_duration' => $duration,
                'last_memory_peak' => $memoryPeak,
                'total_executions' => $totalExecutions,
                'success_count' => $successCount,
                'failure_count' => $failureCount,
                'is_active' => true
            ]);

            return $profile;
        });
    }

    /**
     * 获取成功执行的画像数据（排除失败的任务）
     *
     * @param string $jobClass
     * @return JobProfile|null
     */
    public static function getSuccessProfile(string $jobClass): ?self
    {
        return static::where('job_class', $jobClass)
            ->where('is_active', true)
            ->where('success_count', '>', 0)
            ->first();
    }

    /**
     * 清理旧的画像数据
     *
     * @param int $daysOld 清理多少天前的数据
     * @return int 删除的记录数
     */
    public static function cleanupOldProfiles(int $daysOld = 30): int
    {
        return static::where('updated_at', '<', now()->subDays($daysOld))
            ->where('total_executions', '<', 5) // 只清理执行次数少的记录
            ->delete();
    }

    /**
     * 获取所有活跃的 Job 画像
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public static function getActiveProfiles()
    {
        return static::where('is_active', true)
            ->where('success_count', '>', 0)
            ->orderBy('avg_duration', 'desc')
            ->get();
    }

    /**
     * 格式化内存大小为可读格式
     *
     * @param int $bytes
     * @return string
     */
    public static function formatMemory(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= pow(1024, $pow);

        return round($bytes, 2) . ' ' . $units[$pow];
    }

    /**
     * 获取成功率
     *
     * @return float
     */
    public function getSuccessRateAttribute(): float
    {
        if ($this->total_executions === 0) {
            return 0;
        }

        return round(($this->success_count / $this->total_executions) * 100, 2);
    }
}