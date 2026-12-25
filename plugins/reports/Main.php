<?php

namespace Plugins\Reports;

use App\Core\Plugins\PluginAccess;
use App\Core\Plugins\PluginHooks;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\Team;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;

final class Main
{
    public function __construct(private readonly PluginAccess $access, private readonly ReportData $reports) {}

    public function register(PluginHooks $hooks): void
    {
        $hooks->register('settings.validate.reports', $this->validate(...));
        $hooks->add('dashboard.sections', $this->dashboard(...));
        $hooks->add('records.filters', function (array $context): string {
            $project = $context['project'] ?? null;
            if (! $project instanceof Project || ! $this->access->forProject('reports', $project, auth()->user(), ['records.read'])) {
                return '';
            }
            $url = route('reports.dashboard', ['current_team' => $project->team, 'project' => $project->uuid]);

            return '<a wire:navigate class="text-sm underline" href="'.e($url).'">ساخت گزارش از پروژه</a>';
        });
    }

    /** @param array<string, mixed> $settings */
    private function validate(array $settings): void
    {
        foreach ($settings['saved'] ?? [] as $index => $report) {
            $prefix = 'settings.saved.'.$index.'.';
            if ($report['aggregate'] !== 'count' && blank($report['metric'] ?? null)) {
                throw ValidationException::withMessages([$prefix.'metric' => 'کلید مقدار عددی را وارد کنید.']);
            }
            if ($report['operator'] !== 'always' && blank($report['filter'] ?? null)) {
                throw ValidationException::withMessages([$prefix.'filter' => 'کلید فیلتر را بنویسید.']);
            }
            if (! in_array($report['operator'], ['always', 'empty'], true) && blank($report['expected'] ?? null)) {
                throw ValidationException::withMessages([$prefix.'expected' => 'مقدار فیلتر را بنویسید.']);
            }
            if (in_array($report['operator'], ['gt', 'lt'], true) && ! is_numeric($report['expected'])) {
                throw ValidationException::withMessages([$prefix.'expected' => 'مقدار فیلتر باید عدد باشد.']);
            }
        }
    }

    /** @param array{team?: ?Team} $context */
    private function dashboard(array $context): ?View
    {
        $user = auth()->user();
        if (! $user) {
            return null;
        }
        $team = $context['team'] ?? null;
        if (! $team) {
            $ids = PluginActivation::query()->whereHas('plugin', fn ($query) => $query->where('slug', 'reports'))
                ->whereIn('scope_id', $user->teams()->select('teams.id')->getQuery())
                ->where('enabled', true)->where('scope_type', 'team')->get()
                ->filter(fn (PluginActivation $row): bool => ($row->settings['dashboard'] ?? false) && in_array('records.read', $row->permissions ?? [], true))
                ->pluck('scope_id');
            $teams = $user->teams()->whereIn('teams.id', $ids)->orderBy('teams.name')->get();

            return $teams->isEmpty() ? null : view('kada-reports::links', compact('teams'));
        }

        $activation = $this->access->forTeam('reports', $team, $user, ['records.read']);
        if (! ($activation?->settings['dashboard'] ?? false)) {
            return null;
        }

        $projects = $this->reports->projects($activation, $user);
        $charts = [];
        foreach (array_slice($this->reports->visible($activation, $projects), 0, 3) as $report) {
            $charts[] = $this->reports->chart($activation, $projects->get($report['project']), $report, $user);
        }

        return view('kada-reports::summary', compact('team', 'charts'));
    }
}
