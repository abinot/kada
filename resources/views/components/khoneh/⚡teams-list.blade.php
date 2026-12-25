<?php

use App\Enums\TeamRole;
use App\Services\ProjectAccess;
use App\Models\Team;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function teams(): Collection
    {
        $projects = app(ProjectAccess::class)->visibleProjects(Auth::user())->select('projects.id');

        return Auth::user()->teams()
            ->withCount(['projects' => fn ($query) => $query->whereIn('projects.id', $projects)])
            ->orderBy('name')
            ->get()
            ->map(function (Team $team): array {
                $role = TeamRole::from($team->pivot->role);

                return [
                    'id' => $team->id,
                    'uuid' => $team->uuid,
                    'name' => $team->name,
                    'isPersonal' => (bool) $team->is_personal,
                    'role' => $role?->value,
                    'roleLabel' => $role?->label(),
                    'projectsCount' => (int) $team->projects_count,
                    'href' => route('khoneh', ['current_team' => $team->uuid]),
                ];
            })
            ->values();
    }

    public function openWorkspace(string $uuid): void
    {
        $user = Auth::user();
        $team = Team::query()->where('uuid', $uuid)->firstOrFail();

        abort_unless($user->belongsToTeam($team), 403);

        $this->dispatch('open-workspace', url: route('khoneh', ['current_team' => $team->uuid]));
    }
};
?>

<div class="p-3 sm:p-5">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
        <div class="min-w-0">
            <flux:heading size="lg">میزکارهای من</flux:heading>
            <flux:subheading class="leading-6">{{ $this->teams->count() }} میزکار — با ورود به هر میزکار، آن را در زبانه‌ی جدید باز کن و هم‌زمان چند میزکار را کنار هم داشته باش.</flux:subheading>
        </div>

        <flux:button
            :href="route('teams.index')"
            variant="outline"
            icon="cog-6-tooth"
            size="sm"
            wire:navigate
            class="shrink-0"
        >
            مدیریت میزکارها
        </flux:button>
    </div>

    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        @forelse ($this->teams as $item)
            <a
                href="{{ $item['href'] }}"
                target="_blank"
                rel="noopener noreferrer"
                wire:key="workspace-card-{{ $item['uuid'] }}"
                aria-label="ورود به میزکار {{ $item['name'] }}"
                data-test="workspace-card"
                class="group flex items-center justify-between gap-3 rounded-xl border border-zinc-200 bg-white p-4 transition hover:border-zinc-300 hover:shadow-sm dark:border-zinc-700 dark:bg-zinc-900 dark:hover:border-zinc-500"
            >
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="truncate font-semibold text-zinc-800 dark:text-zinc-100">{{ $item['name'] }}</span>
                        @if ($item['isPersonal'])
                            <flux:badge size="sm" color="zinc">شخصی</flux:badge>
                        @endif
                    </div>
                    <div class="mt-1 flex flex-wrap items-center gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                        <span>{{ $item['roleLabel'] ?: $item['role'] }}</span>
                        <span>·</span>
                        <span>{{ $item['projectsCount'] }} پروژه</span>
                    </div>
                </div>

                <span class="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-zinc-900 px-3 py-2 text-sm font-medium text-white transition group-hover:bg-zinc-700 dark:bg-zinc-100 dark:text-zinc-900 dark:group-hover:bg-white">
                    <span>ورود</span>
                    <flux:icon name="arrow-left" class="size-4" />
                </span>
            </a>
        @empty
            <div class="col-span-full rounded-xl border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-700">
                هنوز میزکاری نداری. از بخش مدیریت میزکارها یک میزکار بساز.
            </div>
        @endforelse
    </div>
</div>
