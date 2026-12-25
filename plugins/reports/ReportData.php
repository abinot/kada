<?php

namespace Plugins\Reports;

use App\Core\Plugins\PluginFields;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\User;
use App\Services\ProjectAccess;
use Illuminate\Support\Collection;

final class ReportData
{
    /** @return Collection<string, Project> */
    public function projects(PluginActivation $activation, User $actor): Collection
    {
        return app(ProjectAccess::class)->visibleProjects($actor)->where('team_id', $activation->scope_id)
            ->orderBy('name')->get()->keyBy('uuid');
    }

    /**
     * @param  Collection<string, Project>  $projects
     * @return list<array<string, mixed>>
     */
    public function visible(PluginActivation $activation, Collection $projects): array
    {
        return array_values(array_filter($activation->settings['saved'] ?? [],
            fn (array $report): bool => $projects->has($report['project'])));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array{title: string, project: string, chart: string, aggregate: string, total: int, groups: list<array<string, mixed>>}
     */
    public function chart(PluginActivation $activation, Project $project, array $report, User $actor): array
    {
        abort_unless($activation->scope_id === $project->team_id && $report['project'] === $project->uuid && $actor->can('view', $project), 403);
        $keys = array_map(PluginFields::key(...), array_filter([$report['group'], $report['metric'] ?? null, $report['filter'] ?? null], 'is_string'));
        $days = $report['days'] ?? 0;
        $records = $project->activeRecords()->select(['records.id', 'records.title', 'records.note', 'records.created_at'])
            ->when($days > 0, fn ($query) => $query->where('records.created_at', '>=', now()->startOfDay()->subDays($days - 1)))
            ->with(['values' => fn ($query) => $query->whereNull('parent_id')->whereIn('key', $keys)->where('value_type', '!=', 'attachment')])
            ->orderBy('records.id')->lazy(250);

        $limit = $activation->settings['limit'] ?? 10;
        $aggregate = $report['aggregate'];
        $total = 0;
        $groups = [];
        foreach ($records as $record) {
            if ($report['operator'] !== 'always' && ! PluginFields::matches(PluginFields::value($record, $report['filter']), $report['operator'], $report['expected'] ?? '')) {
                continue;
            }
            $number = $aggregate === 'count' ? 1 : PluginFields::value($record, $report['metric']);
            if (! is_numeric($number) || ! is_finite((float) $number)) {
                continue;
            }

            $group = PluginFields::value($record, $report['group']);
            $label = is_bool($group) ? ($group ? 'بله' : 'خیر') : (string) $group;
            $key = 'value:'.$label;
            if (! isset($groups[$key]) && count($groups) >= $limit) {
                $key = 'other';
                $label = 'سایر';
            }

            $groups[$key] ??= ['label' => $label === '' ? 'بدون مقدار' : mb_substr($label, 0, 100), 'count' => 0, 'value' => 0];
            $row = &$groups[$key];
            $row['value'] = match ($aggregate) {
                'min' => $row['count'] === 0 ? $number : min($number, $row['value']),
                'max' => $row['count'] === 0 ? $number : max($number, $row['value']),
                default => $row['value'] + $number,
            };
            $row['count']++;
            $total++;
            unset($row);
        }

        $scale = 0;
        foreach ($groups as &$row) {
            if ($aggregate === 'avg') {
                $row['value'] /= $row['count'];
            }
            $row['value'] = round((float) $row['value'], 6);
            $scale = max($scale, abs($row['value']));
        }
        unset($row);
        foreach ($groups as &$row) {
            $row['percent'] = $scale > 0 ? round(abs($row['value']) / $scale * 100, 2) : 0;
        }
        unset($row);

        return ['title' => $report['name'], 'project' => $project->name, 'chart' => $report['chart'],
            'aggregate' => $aggregate, 'total' => $total, 'groups' => array_values($groups)];
    }
}
