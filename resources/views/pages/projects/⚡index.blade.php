<?php

use App\Models\Team;
use App\Services\ProjectAccess;
use App\Support\TeamContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('پروژه‌ها')] class extends Component
{
    use WithPagination;

    public Team $team;

    public function mount(): void
    {
        $team = TeamContext::resolve();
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
            ->paginate(70);
    }
};
?>

<div class="p-3 sm:p-4 md:p-6 space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl">پروژه‌ها</flux:heading>
            <flux:subheading>پروژه‌های تیم «{{ $team->name }}»</flux:subheading>
        </div>

        @can('create', [\App\Models\Project::class, $team])
        <flux:button :href="route('projects.create', ['current_team' => $team->uuid])" icon="plus">
            پروژه جدید
        </flux:button>
        @endcan
    </div>

    @if ($this->projects->isEmpty())
        <flux:card class="text-center py-16">
            <flux:text>هنوز پروژه‌ای ساخته نشده است.</flux:text>
            @can('create', [\App\Models\Project::class, $team])
            <div class="mt-4">
                <flux:button
                    :href="route('projects.create', ['current_team' => $team->uuid])"
                    variant="filled"
                >
                    اولین پروژه را بساز
                </flux:button>
            </div>
            @endcan
        </flux:card>
    @else
        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
            @foreach ($this->projects as $project)
                <flux:card wire:key="project-{{ $project->id }}">
                    <flux:heading>
                        <a
                            href="{{ route('projects.show', ['current_team' => $team->uuid, 'project' => $project]) }}"
                            class="hover:underline"
                            wire:navigate
                        >
                            {{ $project->name }}
                        </a>
                    </flux:heading>
                    <flux:text>{{ $project->description ?? 'بدون توضیح' }}</flux:text>

                    <div class="flex gap-2 mt-4">
                        <flux:button
                            :href="route('projects.show', ['current_team' => $team->uuid, 'project' => $project])"
                            size="sm"
                            icon="eye"
                            wire:navigate
                        >
                            مشاهده
                        </flux:button>
                        @can('update', $project)
                        <flux:button
                            :href="route('projects.edit', ['current_team' => $team->uuid, 'project' => $project])"
                            size="sm"
                            variant="ghost"
                            icon="pencil"
                            wire:navigate
                        >
                            ویرایش
                        </flux:button>
                        @endcan
                    </div>
                </flux:card>
            @endforeach
        </div>

        <div class="mt-4">
            {{ $this->projects->links() }}
        </div>
    @endif
</div>
