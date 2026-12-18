<?php

namespace Robin6750\LaravelConductor\Services;

final class QueueRoutingMap
{
    /** Apply both filters before calculating node totals and percentages. */
    public static function build(array $routes, string $job, string $queue): array
    {
        $sources = $targets = $edges = [];
        foreach ($routes as $name => $paths) {
            if ($job !== '' && $name !== $job) {
                continue;
            }
            $artisan = str_starts_with($name, 'ArtisanCommandJob · ');
            $label = $artisan ? substr($name, strlen('ArtisanCommandJob · ')) : class_basename($name);
            foreach ($paths as $scope => $path) {
                if ($queue !== '' && $queue !== $scope) {
                    continue;
                }
                $count = $path['auto'] + $path['explicit'];
                if ($count <= 0) {
                    continue;
                }
                $sources[$name] ??= compact('label', 'artisan') + ['count' => 0];
                $sources[$name]['count'] += $count;
                $targets[$scope] ??= ['count' => 0, 'auto' => 0, 'explicit' => 0, 'minute' => 0];
                $targets[$scope]['count'] += $count;
                $targets[$scope]['auto'] += $path['auto'];
                $targets[$scope]['explicit'] += $path['explicit'];
                $targets[$scope]['minute'] = max($path['minute'], $targets[$scope]['minute']);
                $edges[] = compact('name', 'label', 'artisan', 'scope', 'count') + $path;
            }
        }
        $byCount = static fn ($a, $b) => $b['count'] <=> $a['count'];
        uasort($sources, $byCount);
        uasort($targets, $byCount);
        usort($edges, $byCount);
        $total = array_sum(array_column($sources, 'count'));
        $auto = array_sum(array_column($targets, 'auto'));

        return compact('sources', 'targets', 'edges', 'total', 'auto', 'job', 'queue');
    }
}
