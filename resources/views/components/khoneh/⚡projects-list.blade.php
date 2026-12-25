<?php

use App\Models\Project;
use App\Models\Team;
use App\Support\TeamContext;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public ?Team $team = null;

    public function mount(?Team $team = null): void
    {
        $this->team = $team ?? TeamContext::resolve();
    }

    #[Computed]
    public function projects()
    {
        if (! $this->team) {
            return collect();
        }

        return Project::query()
            ->where('team_id', $this->team->id)
            ->orderByDesc('created_at')
            ->limit(12)
            ->get();
    }
};
?>

<div class="p-3 sm:p-5">
    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="min-w-0">
            <flux:heading size="lg">پروژه‌ها</flux:heading>
            <flux:subheading>{{ $this->projects->count() }} پروژه</flux:subheading>
        </div>

        @if ($team)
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

    @if ($this->projects->isEmpty())
        <div class="py-10 text-center">
            <flux:text>هنوز پروژه‌ای ساخته نشده است.</flux:text>
            @if ($team)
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
    @endif
</div>
