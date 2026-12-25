<?php

namespace Plugins\Automation;

use App\Core\Plugins\PluginAccess;
use App\Enums\TeamRole;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordValue;

final class AutomationTable
{
    /** @var array<string, array<int, string>|null> */
    private array $columns = [];

    /** @var array<string, string> */
    private array $actions = [];

    public function __construct(private readonly PluginAccess $access) {}

    /** @param array{project?: Project, records?: iterable<Record>} $context */
    public function header(array $context): string
    {
        $project = $context['project'] ?? null;
        if (! $project instanceof Project) {
            return '';
        }
        $key = auth()->id().':'.$project->id;
        $activation = $this->access->forProject('automation', $project, auth()->user(), ['records.read']);
        $this->actions[$key] = $activation ? $this->link($project) : '';
        if (! ($activation?->settings['show_column'] ?? false)) {
            $this->columns[$key] = null;

            return '';
        }

        $ids = [];
        foreach ($context['records'] ?? [] as $record) {
            $ids[] = $record->id;
        }
        $this->columns[$key] = RecordValue::query()->forPlugin('automation')
            ->whereIn('record_id', isset($context['records']) ? $ids : $project->records()->withTrashed()->select('records.id')->getQuery())
            ->where('key', 'last_rule:'.$project->id)->pluck('value_string', 'record_id')->all();

        return '<th class="px-3 py-2 text-start text-xs font-medium">آخرین خودکارسازی</th>';
    }

    /** @param array{project?: Project} $context */
    public function action(array $context): string
    {
        $project = $context['project'] ?? null;
        if (! $project instanceof Project) {
            return '';
        }
        $key = auth()->id().':'.$project->id;

        return $this->actions[$key] ??= $this->access->forProject('automation', $project, auth()->user(), ['records.read']) ? $this->link($project) : '';
    }

    private function link(Project $project): string
    {
        if (! auth()->user()->teamRole($project->team)?->isAtLeast(TeamRole::Admin)) {
            return '';
        }
        $url = route('plugins.manager', ['current_team' => $project->team, 'settings' => 'automation']);

        return '<a class="text-sm underline" wire:navigate href="'.e($url).'#plugin-automation">قوانین خودکارسازی</a>';
    }

    /** @param array{project?: Project, record?: Record} $context */
    public function cell(array $context): string
    {
        $project = $context['project'] ?? null;
        $record = $context['record'] ?? null;
        if (! $project instanceof Project || ! $record instanceof Record) {
            return '';
        }
        $key = auth()->id().':'.$project->id;
        if (! array_key_exists($key, $this->columns)) {
            $this->header($context + ['records' => [$record]]);
        }

        return isset($this->columns[$key])
            ? '<td class="px-3 py-2 text-xs">'.e($this->columns[$key][$record->id] ?? '—').'</td>' : '';
    }
}
