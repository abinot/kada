<?php

use App\Models\Record;
use App\Services\ProjectAccess;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $search = '';

    /** @return list<array{label: string, context: string, url: string}> */
    #[Computed]
    public function results(): array
    {
        $term = trim($this->search);
        if ($term === '') {
            return [
                ['label' => 'همه میزکارها', 'context' => 'داشبورد', 'url' => route('khoneh.dashboard')],
                ['label' => 'مدیریت میزکارها و اعضا', 'context' => 'تنظیمات', 'url' => route('teams.index')],
                ['label' => 'مرکز اعلان‌ها', 'context' => 'حساب', 'url' => route('notifications.index')],
                ['label' => 'کلیدهای API', 'context' => 'تنظیمات', 'url' => route('api-keys.index')],
                ['label' => 'حالت روشن و تاریک', 'context' => 'نمایش', 'url' => route('appearance.edit')],
            ];
        }

        if (mb_strlen($term) < 2 || mb_strlen($term) > 80 || trim($term, " %_\\") === '') {
            return [];
        }

        $like = '%'.$term.'%';
        $visible = app(ProjectAccess::class)->visibleProjects(auth()->user());
        $projects = (clone $visible)->with('team:id,uuid,name')
            ->whereLike('projects.name', $like)->orderBy('name')->limit(5)
            ->get(['id', 'team_id', 'uuid', 'name']);

        $items = [];
        foreach ($projects as $project) {
            $items[] = [
                'label' => $project->name,
                'context' => 'پروژه · '.$project->team->name,
                'url' => route('projects.show', ['current_team' => $project->team, 'project' => $project]),
            ];
        }

        $matches = Record::query()
            ->join('project_record as link', 'link.record_id', '=', 'records.id')
            ->join('projects as p', 'p.id', '=', 'link.project_id')
            ->join('teams as t', 't.id', '=', 'p.team_id')
            ->where('link.is_active', true)
            ->whereIn('p.id', $visible->select('projects.id'))
            ->where(fn ($query) => $query->whereLike('records.title', $like)->orWhereLike('records.note', $like)
                ->orWhereHas('values', fn ($values) => $values->where(fn ($fields) => $fields
                    ->whereLike('value_string', $like)->orWhereLike('value_text', $like))))
            ->latest('records.updated_at')->limit(10)
            ->get(['records.id', 'records.uuid', 'records.title', 'p.uuid as project_uuid', 'p.name as project_name', 't.uuid as team_uuid', 't.name as team_name']);

        foreach ($matches as $record) {
            $items[] = [
                'label' => $record->title ?: 'رکورد '.$record->id,
                'context' => $record->team_name.' · '.$record->project_name,
                'url' => route('projects.records.show', ['current_team' => $record->team_uuid, 'project' => $record->project_uuid, 'record' => $record]),
            ];
        }

        return $items;
    }
};
?>

<div x-data="{
        open() { this.$refs.palette.showModal(); this.$refs.term.focus(); this.$refs.term.select() },
        move(direction) {
            const options = [this.$refs.term, ...this.$refs.palette.querySelectorAll('a')];
            const index = options.indexOf(document.activeElement);
            options[(index + direction + options.length) % options.length].focus()
        }
    }" x-on:keydown.ctrl.k.window.prevent="open()" x-on:keydown.meta.k.window.prevent="open()">
    <button type="button" aria-label="جست‌وجو و میان‌برها" aria-keyshortcuts="Control+k Meta+k" aria-haspopup="dialog"
        x-on:click="open()" class="inline-flex h-10 items-center gap-2 rounded-lg px-2.5 text-zinc-600 hover:bg-zinc-200 dark:text-zinc-300 dark:hover:bg-zinc-800">
        <flux:icon name="magnifying-glass" class="size-5" />
        <kbd dir="ltr" class="hidden text-xs lg:block">Ctrl K</kbd>
    </button>
    <dialog x-ref="palette" wire:ignore.self aria-labelledby="palette-heading" dir="rtl"
        x-on:keydown.down.prevent="move(1)" x-on:keydown.up.prevent="move(-1)"
        x-on:click.self="$el.close()" class="mx-auto mt-[12vh] w-[min(36rem,94vw)] rounded-2xl bg-white text-zinc-900 shadow-xl backdrop:bg-black/45 dark:bg-zinc-900 dark:text-zinc-100">
        <div class="space-y-3 p-4">
            <div class="flex items-center justify-between gap-2">
                <label id="palette-heading" for="palette-term" class="font-semibold">جست‌وجو در همه میزکارها</label>
                <button type="button" class="rounded px-2 py-1 text-sm" x-on:click="$refs.palette.close()">بستن (Esc)</button>
            </div>
            <input x-ref="term" id="palette-term" type="search" autocomplete="off" maxlength="80" wire:model.live.debounce.250ms="search"
                x-on:keydown.enter.prevent="$refs.palette.querySelector('a')?.click()"
                placeholder="نام پروژه، عنوان یا مقدار رکورد…" class="w-full rounded-lg border border-zinc-300 bg-transparent p-3 dark:border-zinc-600" />
            <div aria-live="polite" class="max-h-[50vh] overflow-y-auto" wire:loading.class="opacity-50">
                @forelse ($this->results as $item)
                    <a wire:key="command-{{ md5($item['url']) }}" href="{{ $item['url'] }}" wire:navigate
                        class="flex flex-wrap items-center justify-between gap-1 rounded-lg px-3 py-2 hover:bg-zinc-100 focus:bg-zinc-100 dark:hover:bg-zinc-800 dark:focus:bg-zinc-800">
                        <span class="truncate">{{ $item['label'] }}</span>
                        <small class="truncate text-zinc-600 dark:text-zinc-400">{{ $item['context'] }}</small>
                    </a>
                @empty
                    <p class="px-2 py-4 text-sm">{{ mb_strlen(trim($search)) < 2 ? 'دست‌کم دو حرف بنویس.' : 'نتیجه‌ای پیدا نشد.' }}</p>
                @endforelse
            </div>
            <p class="text-xs text-zinc-600 dark:text-zinc-400">با ↑ و ↓ جابه‌جا شو و با Enter باز کن.</p>
        </div>
    </dialog>
</div>
