<?php

namespace Plugins\Reports\Livewire;

use App\Core\Plugins\PluginAccess;
use App\Core\Plugins\PluginManifest;
use App\Core\Plugins\PluginSettings;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\Team;
use App\Support\TeamContext;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Plugins\Reports\ReportData;

#[Layout('layouts.app')]
#[Title('گزارش‌ساز')]
class ReportDashboard extends Component
{
    #[Locked]
    public Team $team;

    #[Locked]
    public ?string $editing = null;

    /** @var array<string, mixed> */
    public array $form = [];

    /** @var array<string, mixed>|null */
    #[Locked]
    public ?array $preview = null;

    public function mount(): void
    {
        $team = TeamContext::resolve();
        abort_unless($team, 403);
        $this->team = $team;
        $this->newReport();
        $uuid = request()->query('project');
        if ($uuid !== null) {
            $this->form['project'] = $this->project($uuid)->uuid;
        }
    }

    public function newReport(): void
    {
        $activation = $this->activation();
        $fields = $activation->plugin->manifest['settings']['saved']['fields'];
        $this->form = PluginSettings::defaults($fields) + ['name' => 'گزارش جدید', 'project' => ''];
        $this->preview = null;
        $this->editing = null;
        $this->resetValidation();
    }

    public function updatedForm(): void
    {
        $this->preview = null;
    }

    public function open(string $id): void
    {
        $activation = $this->activation();
        $report = $this->find($activation, $id);
        $this->project($report['project']);
        $this->editing = $id;
        unset($report['id']);
        $this->form = $report;
        $this->build();
    }

    public function build(): void
    {
        $activation = $this->activation();
        $report = $this->validatedReport($activation);
        $project = $this->project($report['project']);
        $this->preview = app(ReportData::class)->chart($activation, $project, $report, auth()->user());
    }

    public function save(): void
    {
        $this->editing = DB::transaction(function (): string {
            $activation = $this->activation(true);
            $report = $this->validatedReport($activation);
            $this->project($report['project'], true);
            if ($this->editing) {
                $this->project($this->find($activation, $this->editing)['project'], true);
            }
            $saved = collect($activation->settings['saved'] ?? [])->keyBy('id');
            $saved->put($report['id'], $report);
            $this->persist($activation, $saved->values()->all());

            return $report['id'];
        });
        $this->build();
        Flux::toast(variant: 'success', text: 'گزارش ذخیره شد.');
    }

    public function delete(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $activation = $this->activation(true);
            $this->project($this->find($activation, $id)['project'], true);
            $saved = collect($activation->settings['saved'])->reject(fn (array $row): bool => $row['id'] === $id);
            $this->persist($activation, $saved->values()->all());
        });
        $this->newReport();
        Flux::toast(variant: 'success', text: 'گزارش حذف شد.');
    }

    public function render(): View
    {
        $activation = $this->activation();
        $service = app(ReportData::class);
        $projects = $service->projects($activation, auth()->user());
        $project = is_string($this->form['project'] ?? null) ? $projects->get($this->form['project']) : null;
        $mayManage = in_array('reports.manage', $activation->permissions ?? [], true) && $project && auth()->user()->can('update', $project);

        return view('kada-reports::builder', [
            'projects' => $projects, 'project' => $project, 'mayManage' => $mayManage,
            'saved' => $service->visible($activation, $projects),
            'fields' => $activation->plugin->manifest['settings']['saved']['fields'],
        ]);
    }

    private function activation(bool $write = false): PluginActivation
    {
        $permissions = $write ? ['records.read', 'reports.manage'] : ['records.read'];
        $activation = app(PluginAccess::class)->forTeam('reports', $this->team, auth()->user(), $permissions);
        abort_unless($activation, 403);
        if ($write) {
            $activation = PluginActivation::query()->lockForUpdate()->findOrFail($activation->id);
            abort_unless($activation->enabled && ! array_diff($permissions, $activation->permissions ?? []), 403);
        }

        return $activation;
    }

    private function project(mixed $uuid, bool $write = false): Project
    {
        abort_unless(is_string($uuid), 404);
        $project = $this->team->projects()->where('uuid', $uuid)->firstOrFail();
        abort_unless(auth()->user()->can('view', $project), 404);
        abort_if($write && ! auth()->user()->can('update', $project), 403);

        return $project;
    }

    /** @return array<string, mixed> */
    private function find(PluginActivation $activation, string $id): array
    {
        $report = collect($activation->settings['saved'] ?? [])->firstWhere('id', '===', $id);
        abort_unless($report, 404);

        return $report;
    }

    /** @return array<string, mixed> */
    private function validatedReport(PluginActivation $activation): array
    {
        $this->resetValidation();
        $report = ['id' => $this->editing ?? (string) Str::uuid()] + $this->form;
        $settings = app(PluginSettings::class)->validate(PluginManifest::fromArray($activation->plugin->manifest), $activation, ['saved' => [$report]]);

        return $settings['saved'][0];
    }

    /** @param list<array<string, mixed>> $saved */
    private function persist(PluginActivation $activation, array $saved): void
    {
        $manifest = PluginManifest::fromArray($activation->plugin->manifest);
        $settings = array_replace($activation->settings, ['saved' => $saved]);
        $activation->update(['settings' => app(PluginSettings::class)->validate($manifest, $activation, $settings)]);
    }
}
