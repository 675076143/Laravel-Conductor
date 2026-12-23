<?php

namespace Robin6750\LaravelConductor\Http;

use Robin6750\LaravelConductor\Models\JobProfile;
use Robin6750\LaravelConductor\Services\QueueFailures;
use Robin6750\LaravelConductor\Services\QueueRoutingMap;
use Robin6750\LaravelConductor\Services\QueuePanelMetrics;
use Robin6750\LaravelConductor\Services\OrderedQueueMonitor;
use Robin6750\LaravelConductor\Services\QueueCapacity;
use Robin6750\LaravelConductor\Services\QueuePodRecommendations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class QueuePanelController
{
    public function __invoke(Request $request): Response
    {
        try {
            $snapshot = cache()->store('redis')->get(config('conductor.panel_prefix').':v1');
        } catch (\Throwable) {
            $snapshot = null;
        }

        $minutes = (int) $request->query('minutes', 15);
        if (!in_array($minutes, QueuePanelMetrics::WINDOWS, true)) {
            $minutes = 15;
        }
        $end = $snapshot['metrics']['end'] ?? null;
        if ($end && $minutes !== 15) {
            try {
                $snapshot['metrics'] = cache()->store('redis')->get(config('conductor.panel_prefix').":v1:$end:$minutes");
            } catch (\Throwable) {
                $snapshot['metrics'] = null;
            }
        }

        if ($request->routeIs(config('conductor.route_name').'.routing')) {
            $map = QueueRoutingMap::build(
                $snapshot['metrics']['routes'] ?? [],
                (string) $request->query('job', ''),
                (string) $request->query('queue', '')
            );

            return response()->view('conductor::queue-routing', $map + compact('snapshot', 'minutes'))
                ->header('Cache-Control', 'private, no-store');
        }

        $memoryScope = $request->query('memory', 'all');
        $targets = [];
        $canScale = false;
        $capacityPools = [];
        if ((!config('conductor.embedded') || config('conductor.embedded_panel'))) {
            try {
                $now = time();
                $valid = QueuePodRecommendations::validRows($snapshot ?? [], $now);
                $targets = QueueCapacity::resolve(cache()->store('redis'), $valid ? $snapshot : [], $now);
                $capacityPools = $valid ? ($snapshot['fleet']['pools'] ?? []) : [];
                $canScale = $request->user()?->can(config('conductor.scale_ability', 'scaleConductor')) ?? false;
            } catch (\Throwable) {
                // Keep the read-only dashboard available during cache outages.
            }
        }
        $memoryDetail = null;
        if ((!config('conductor.embedded') || config('conductor.embedded_panel')) && config('conductor.memory_details') && is_string($memoryScope)
            && $memoryScope !== 'all' && isset($snapshot['fleet']['instances'][$memoryScope])) {
            $memoryDetail = \Robin6750\LaravelConductor\Services\QueueContainerMemory::report($memoryScope, $minutes);
        }
        return response()->view('conductor::queue-panel', compact('memoryDetail', 'snapshot', 'memoryScope', 'minutes', 'targets', 'canScale', 'capacityPools'))->header('Cache-Control', 'private, no-store');
    }

    public function ordered(Request $request): Response
    {
        $page = max(1, min(10000, (int) $request->query('page', 1)));
        try {
            $redis = app('redis')->connection(config('queue.connections.redis.connection'));
            $result = OrderedQueueMonitor::page($redis, $page);
        } catch (\Throwable) {
            $result = null;
        }
        return response()->view('conductor::queue-ordered', compact('page', 'result'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function capacity(Request $request, string $pool): RedirectResponse
    {
        abort_unless(in_array($pool, QueuePodRecommendations::pools(), true), 404);
        $data = $request->validate([
            'action' => ['required', 'in:set,clear'],
            'pods' => ['exclude_unless:action,set', 'required', 'integer', 'min:1', 'max:'.config('conductor.manual_pod_max')],
            'minutes' => ['exclude_unless:action,set', 'required', 'integer', 'in:'.implode(',', QueuePodRecommendations::MINUTES)],
        ]);
        $operator = (string) $request->user()->getAuthIdentifier();
        $store = cache()->store('redis');
        if ($data['action'] === 'set') {
            $snapshot = $store->get(config('conductor.panel_prefix').':v1') ?? [];
            $current = $snapshot['fleet']['pools'][$pool]['pods'] ?? null;
            if (!QueuePodRecommendations::validRows($snapshot, time()) || !is_int($current)
                || $current < 1 || (int) $data['pods'] < $current) {
                return back()->with('capacity_status', '当前采样无效或目标低于当前 Pod 数，请刷新后重试。');
            }
            QueuePodRecommendations::setFloor($store, $pool, (int) $data['pods'], (int) $data['minutes'], $operator);
            $message = "{$pool} 已设置临时下限 {$data['pods']} Pod，有效 {$data['minutes']} 分钟。";
        } else {
            QueuePodRecommendations::clearFloor($store, $pool);
            $message = "{$pool} 已恢复自动建议。";
        }
        logger()->info('conductor.capacity_changed', [
            'operator_id' => $operator, 'pool' => $pool,
        ] + $data);

        return back()->with('capacity_status', $message);
    }

    public function profiles(Request $request): Response
    {
        $search = trim(mb_substr((string) $request->query('q', ''), 0, 128));
        $sorts = ['updated_at' => '最近更新', 'avg_duration' => '加权耗时', 'avg_memory_peak' => '加权峰值',
            'total_executions' => '执行次数', 'failure_count' => '失败次数'];
        $sort = (string) $request->query('sort', '');
        $sort = isset($sorts[$sort]) ? $sort : 'updated_at';
        $profiles = JobProfile::query()
            ->when($search !== '', fn ($query) => $query->where('job_class', 'like', '%'.$search.'%'))
            ->orderByDesc($sort)->orderBy('id')->paginate(50)->appends(['q' => $search, 'sort' => $sort]);
        $keys = $profiles->pluck('job_class')->map(fn ($name) => \Robin6750\LaravelConductor\Services\QueueDecider::cacheKey($name))->all();
        try {
            $cached = $keys ? cache()->many($keys) : [];
        } catch (\Throwable) {
            $cached = null;
        }

        $resources = \Robin6750\LaravelConductor\Services\JobResources::recent($profiles->pluck('job_class')->all());
        return response()->view('conductor::queue-profiles', compact('resources', 'profiles', 'cached', 'search', 'sort', 'sorts'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function failed(Request $request, QueueFailures $failures): Response|\Illuminate\Http\JsonResponse
    {
        $page = max(1, min(10000, (int) $request->query('page', 1)));
        $id = $request->query('parameters');
        $headers = ['Cache-Control' => 'private, no-store'];
        if ($id !== null && !$request->user()?->can(config('conductor.retry_ability', 'retryConductor'))) {
            return response()->json(['notice' => '无权查看投递参数'], 403, $headers);
        }
        try {
            if ($request->boolean('legacy') && config('conductor.legacy_failure_prefix')) {
                $failures = app(\Robin6750\LaravelConductor\Services\LegacyQueueFailures::class);
            }
            if ($id !== null) {
                return response()->json($failures->parameters($id), 200, $headers, JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $result = $failures->recent($page);
        } catch (\Throwable) {
            if ($id !== null) {
                return response()->json(['notice' => '参数暂时无法读取'], 503, $headers);
            }
            $result = null;
        }
        return response()->view('conductor::queue-failed', compact('page', 'result'))->header('Cache-Control', 'private, no-store');
    }

    public function retry(Request $request, string $id, QueueFailures $failures): RedirectResponse
    {
        abort_if($request->boolean('legacy') && !config('conductor.legacy_failure_prefix'), 404);
        $request->validate(['confirm' => 'required|accepted']);
        $audit = ['operator_id' => $request->user()?->getAuthIdentifier(), 'failed_id' => $id];
        try {
            if ($request->boolean('legacy')) {
                $failures = app(\Robin6750\LaravelConductor\Services\LegacyQueueFailures::class);
            }
            $retryId = $failures->retry($id);
            $message = $retryId ? "已重新入队，新的 Job ID 为 $retryId。请关注执行结果。"
                : '未重复投递。记录可能已过期、不可重试或已提交重试。';
            logger()->info(config('conductor.route_name').'.retry', $audit + ['retry_id' => $retryId]);
        } catch (\Throwable $error) {
            logger()->warning('conductor.retry_unknown', $audit);
            $message = '无法确认重试结果，请核对 Conductor 重试记录，避免重复执行。';
        }
        return redirect()->route(config('conductor.route_name').'.failed', ['page' => max(1, (int) $request->input('page', 1)), 'legacy' => (int) $request->boolean('legacy')])
            ->with('queue_retry_status', $message);
    }
}
