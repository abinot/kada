<?php

use App\Models\Team;
use App\Services\ProjectAccess;
use App\Support\TeamContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    public Team $team;

    public function mount(?Team $team = null): void
    {
        $team ??= TeamContext::resolve();
        abort_unless($team, 403);
        $this->team = $team;
    }

    #[Computed]
    public function projects(): LengthAwarePaginator
    {
        $this->authorize('view', $this->team);

        return app(ProjectAccess::class)->visibleProjects(auth()->user())
            ->where('team_id', $this->team->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(12, pageName: 'projectsPage');
    }
};
?>

<div id="workspace-projects" class="p-3 sm:p-5">
    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <flux:heading size="lg">پروژه‌ها</flux:heading>
            <flux:subheading>{{ $this->projects->total() }} پروژه</flux:subheading>
        </div>

        @if ($team && auth()->user()->can('create', [\App\Models\Project::class, $team]))
            <div class="flex flex-wrap gap-2">
                <flux:button
                    :href="route('projects.create', ['current_team' => $team])"
                    icon="plus"
                    size="sm"
                    wire:navigate
                >
                    پروژه جدید
                </flux:button>
            </div>
        @endif
    </div>

    @if ($this->projects->total() === 0)
        <div class="py-10 text-center">
            <flux:text>هنوز پروژه‌ای ساخته نشده است.</flux:text>
            @if ($team && auth()->user()->can('create', [\App\Models\Project::class, $team]))
                <div class="mt-4">
                    <flux:button
                        :href="route('projects.create', ['current_team' => $team])"
                        variant="filled"
                        wire:navigate
                    >
                        اولین پروژه را بساز
                    </flux:button>
                </div>
            @endif
        </div>
    @else
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($this->projects as $project)
                <a
                    wire:key="project-{{ $project->id }}"
                    href="{{ route('projects.show', ['current_team' => $team, 'project' => $project]) }}"
                    wire:navigate
                    class="block rounded-lg border border-zinc-200 p-4 transition hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800"
                >
                    <div class="flex items-start justify-between gap-2">
                        <flux:heading size="sm">{{ $project->name }}</flux:heading>
                        <flux:icon name="arrow-up-right" class="size-4 shrink-0 text-zinc-400" />
                    </div>
                    <flux:text class="mt-2 line-clamp-2 text-sm text-zinc-500">
                        {{ $project->description ?: 'بدون توضیح' }}
                    </flux:text>
                </a>
            @endforeach
        </div>
        @if ($this->projects->hasPages())
            <div class="mt-4">{{ $this->projects->links(data: ['scrollTo' => '#workspace-projects']) }}</div>
        @endif
    @endif
</div>
