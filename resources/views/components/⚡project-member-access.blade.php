<?php

use App\Models\Membership;
use App\Models\Project;
use App\Services\ProjectAccess;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    public Project $project;

    #[Locked]
    public ?int $editing = null;

    public array $rights = [];

    #[Computed]
    public function members(): Collection
    {
        $this->authorize('protectRecords', $this->project);

        return $this->project->team->memberships()->with('user:id,name')->where('role', 'member')->get();
    }

    #[Computed]
    public function memberRights(): array
    {
        $access = app(ProjectAccess::class);

        return $this->members->mapWithKeys(fn (Membership $member): array => [
            $member->id => $access->rightsFor($member, $this->project->id),
        ])->all();
    }

    public function edit(int $id): void
    {
        $this->rights = $this->memberRights[$id] ?? abort(404);
        $this->editing = $id;
        $this->resetValidation();
    }

    public function updatedRights(): void
    {
        if (! in_array('view', $this->rights, true)) {
            $this->rights = [];
        }
    }

    public function save(bool $inherit = false): void
    {
        $this->authorize('protectRecords', $this->project);
        $abilities = array_keys(ProjectAccess::ABILITIES);
        $this->validate(['rights' => ['array', 'list'], 'rights.*' => ['string', 'distinct', Rule::in($abilities)]]);
        DB::transaction(function () use ($abilities, $inherit): void {
            $team = $this->project->team;
            $member = $team->memberships()->lockForUpdate()->findOrFail($this->editing);
            $this->authorize('setProjectAccess', [$team, $member]);
            $access = $member->project_access ?? ['label' => '', 'create_projects' => true, 'default' => $abilities, 'projects' => []];
            if ($inherit) {
                unset($access['projects'][$this->project->id]);
            } else {
                $access['projects'][$this->project->id] = in_array('view', $this->rights, true) ? $this->rights : [];
            }
            $member->update(['project_access' => $access]);
        });
        $this->editing = null;
        unset($this->members, $this->memberRights);
        Flux::toast(variant: 'success', text: 'دسترسی عضو به این پروژه ذخیره شد.');
    }
};
?>

<div class="mt-5 space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
    <flux:heading>دسترسی اعضا به این پروژه</flux:heading>
    <flux:text>مدیران و مالک دسترسی کامل دارند. برای پنهان کردن پروژه از یک عضو، تیک «مشاهده» را بردار.</flux:text>
    @forelse ($this->members as $member)
        <div wire:key="membership-{{ $member->id }}" class="space-y-3 border-t border-zinc-200 pt-3 dark:border-zinc-700">
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <strong>{{ $member->user->name }}</strong>
                <span class="text-xs text-zinc-600 dark:text-zinc-400">{{ implode('، ', array_intersect_key(\App\Services\ProjectAccess::ABILITIES, array_flip($this->memberRights[$member->id]))) ?: 'بدون دسترسی' }}</span>
                <flux:button size="sm" wire:click="edit({{ $member->id }})">تغییر دسترسی</flux:button>
            </div>
            @if ($editing === $member->id)
                <form wire:submit="save" class="space-y-4">
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach (\App\Services\ProjectAccess::ABILITIES as $ability => $label)
                            <flux:checkbox wire:key="member-{{ $member->id }}-{{ $ability }}" wire:model.live="rights" :value="$ability" :label="$label" :disabled="$ability !== 'view' && ! in_array('view', $rights, true)" />
                        @endforeach
                    </div>
                    <flux:error name="rights.*" />
                    <div class="flex flex-wrap gap-2">
                        <flux:button size="sm" variant="primary" type="submit">ذخیره دسترسی</flux:button>
                        <flux:button size="sm" type="button" wire:click="save(true)">بازگشت به پیش‌فرض عضو</flux:button>
                    </div>
                </form>
            @endif
        </div>
    @empty
        <flux:text>در این میزکار هنوز عضو عادی نداری.</flux:text>
    @endforelse
</div>
