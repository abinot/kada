<?php

namespace Plugins\Framework;

use App\Core\Plugins\PluginHooks;
use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use Illuminate\Contracts\View\View;

class Main
{
    public function register(PluginHooks $hooks): void
    {
        $hooks->add('records.show.sections', function (array $context): ?View {
            $record = $context['record'] ?? null;
            $project = $context['project'] ?? null;
            if (! $record instanceof Record || ! $project instanceof Project || ! auth()->user()?->can('view', $project)
                || ! $project->activeRecords()->whereKey($record->id)->exists()) {
                return null;
            }

            $data = app(PluginRecordData::class)->all($record, FrameworkService::PLUGIN);
            if (! isset($data[FrameworkService::KEY_APPLIED_TEMPLATE])
                || ! app(PluginManager::class)->allows(FrameworkService::PLUGIN, 'frameworks.read', PluginScope::Team, $project->team_id)) {
                return null;
            }

            $template = app(FrameworkService::class)->appliedTemplate($record, PluginScope::Team, $project->team_id);
            if (! $template) {
                return null;
            }

            $status = $data[FrameworkService::KEY_STATUS] ?? null;
            $deadlines = array_filter(
                json_decode($data[FrameworkReminders::SCHEDULES] ?? '[]', true, flags: JSON_THROW_ON_ERROR),
                fn (array $item): bool => $item['project_id'] === $project->id,
            );

            return view()->file(__DIR__.'/resources/views/record-summary.blade.php', compact('template', 'status', 'deadlines'));
        });
    }

    public function path(): string
    {
        return __DIR__;
    }
}
