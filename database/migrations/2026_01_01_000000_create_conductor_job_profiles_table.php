<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create conductor_job_profiles table migration
 *
 * 用于存储 Job 性能画像数据，支持智能队列调度系统
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up(): void
    {
        Schema::create('conductor_job_profiles', function (Blueprint $table) {
            $table->id();

            // Job 类名，作为唯一标识
            $table->string('job_class')->unique();

            // 平均性能指标
            $table->float('avg_duration')->default(0)->comment('平均执行时长（秒）');
            $table->unsignedBigInteger('avg_memory_peak')->default(0)->comment('平均峰值内存（字节）');

            // 最近一次执行的指标
            $table->float('last_duration')->default(0)->comment('最近执行时长（秒）');
            $table->unsignedBigInteger('last_memory_peak')->default(0)->comment('最近峰值内存（字节）');

            // 执行统计
            $table->unsignedBigInteger('total_executions')->default(0)->comment('总执行次数');
            $table->unsignedBigInteger('success_count')->default(0)->comment('成功次数');
            $table->unsignedBigInteger('failure_count')->default(0)->comment('失败次数');

            // 状态标记
            $table->boolean('is_active')->default(true)->comment('是否激活使用');

            // 时间戳
            $table->timestamps();

            // 索引优化
            $table->index(['is_active', 'success_count'], 'active_success_index');
            $table->index('avg_duration', 'duration_index');
            $table->index('avg_memory_peak', 'memory_index');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down(): void
    {
        Schema::dropIfExists('conductor_job_profiles');
    }
};
