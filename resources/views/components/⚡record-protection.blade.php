<?php

use App\Models\Project;
use App\Models\Record;
use Flux\Flux;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public Project $project;

    public Record $record;

    public bool $restricted = false;

    public array $editors = [];

    public function mount(Project $project, Record $record): void
    {
        $this->authorize('view', $project);
        $this->project = $project;
        $this->record = $record;
        $link = $this->link()->firstOrFail();
        if (auth()->user()->can('protectRecords', $project) && $link->editor_memberships !== null) {
            $this->restricted = true;
            $this->editors = array_values(array_intersect(json_decode($link->editor_memberships, true), $this->members->keys()->all()));
        }
    }

    private function link(): \Illuminate\Database\Query\Builder
    {
        return DB::table('project_record')->where('is_active', true)
            ->where('project_id', $this->project->id)->where('record_id', $this->record->id);
    }

    #[Computed]
    public function members(): Collection
    {
        $this->authorize('protectRecords', $this->project);

        return $this->project->team->members()->withPivot('id')->wherePivot('role', 'member')->orderBy('name')
            ->get()->mapWithKeys(fn ($member): array => [$member->pivot->id => $member->name]);
    }

    public function save(): void
    {
        $this->authorize('protectRecords', $this->project);
        $this->validate([
            'editors' => ['array', 'list'],
            'editors.*' => ['integer', 'distinct', Rule::in($this->members->keys()->all())],
        ]);

        DB::transaction(function (): void {
            $link = $this->link()->lockForUpdate()->firstOrFail();
            $editors = $this->restricted ? json_encode(array_map('intval', $this->editors), JSON_THROW_ON_ERROR) : null;
            if ($link->editor_memberships !== $editors) {
                $this->link()->update(['editor_memberships' => $editors, 'updated_at' => now()]);
                $this->record->logHistory('protection_changed');
            }
        });
        Flux::toast(variant: 'success', text: 'دسترسی رکورد ذخیره شد.');
    }
};
?>

<div>
    @can('protectRecords', $project)
        <details class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <summary class="cursor-pointer text-sm font-medium">دسترسی ویرایش این رکورد</summary>
            <form wire:submit="save" class="mt-4 space-y-4">
                <flux:checkbox wire:model.live="restricted" label="ویرایش و حذف را به مدیران و اعضای منتخب محدود کن" />
                @if ($restricted)
                    <flux:text>اگر عضوی انتخاب نکنی، فقط مدیران اجازه دارند. انتخاب عضو، مجوزهای پروژه را افزایش نمی‌دهد.</flux:text>
                    @foreach ($this->members as $id => $name)
                        <flux:checkbox wire:key="editor-{{ $id }}" wire:model="editors" :value="(string) $id" :label="$name" />
                    @endforeach
                    <flux:error name="editors.*" />
                @endif
                <flux:button type="submit" variant="primary" size="sm">ذخیره دسترسی رکورد</flux:button>
            </form>
        </details>
    @endcan
</div>
