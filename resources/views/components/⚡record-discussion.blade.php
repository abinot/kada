<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\RecordComment;
use App\Models\RecordHistory;
use App\Models\User;
use App\Services\NotificationAccess;
use App\Services\NotificationCenter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public Project $project;

    #[Locked]
    public Record $record;

    #[Locked]
    public int $limit = 20;

    public string $body = '';

    /** @var list<string> */
    public array $mentionIds = [];

    public function mount(Project $project, Record $record): void
    {
        $this->project = $project;
        $this->record = $record;
        $this->authorizeRead();
    }

    public function hydrate(): void
    {
        $this->authorizeRead();
    }

    private function authorizeRead(): void
    {
        Gate::authorize('view', $this->project);
        abort_unless($this->project->activeRecords()->whereKey($this->record->id)->exists(), 404);
    }

    /** @return Collection<string, User> */
    #[Computed]
    public function members(): Collection
    {
        $members = $this->project->team->members()
            ->where('users.id', '!=', auth()->id())
            ->orderBy('users.name')->orderBy('users.id')
            ->get(['users.id', 'users.uuid', 'users.name']);
        $policy = NotificationAccess::policy($members->modelKeys(), [$this->project->team_id]);

        return $members->toBase()->filter(fn (User $user): bool => $policy->view($user, $this->project))->keyBy('uuid');
    }

    /**
     * Match the longest complete display name. Ambiguous names require the explicit picker.
     *
     * @return Collection<string, User>
     */
    private function recipients(): Collection
    {
        $ids = $this->mentionIds;
        if (str_contains($this->body, '@')) {
            $groups = $this->members->groupBy('name')->sortByDesc(fn (Collection $members): int => mb_strlen($members->first()->name));
            $parts = preg_split('/(?<![\p{L}\p{N}_])@/u', $this->body);
            foreach (array_slice($parts, 1) as $part) {
                foreach ($groups as $name => $members) {
                    if (! str_starts_with($part, (string) $name) || preg_match('/^[\p{L}\p{M}\p{N}_\x{200c}]/u', substr($part, strlen((string) $name)))) {
                        continue;
                    }
                    if ($members->count() === 1) {
                        $ids[] = $members->first()->uuid;
                    }
                    break;
                }
            }
        }

        $ids = array_unique($ids);
        $recipients = $this->members->only($ids);
        if (count($ids) > 20 || $recipients->count() !== count($ids)) {
            throw ValidationException::withMessages(['mentionIds' => 'حداکثر ۲۰ نفر از اعضایی را انتخاب کنید که به این پروژه دسترسی دارند.']);
        }

        return $recipients;
    }

    public function addComment(): void
    {
        Gate::authorize('updateRecord', [$this->project, $this->record]);
        $this->body = trim($this->body);
        $this->validate([
            'body' => ['required', 'string', 'max:3000'],
            'mentionIds' => ['array', 'list', 'max:20'],
            'mentionIds.*' => ['required', 'string', 'uuid'],
        ], [
            'body.required' => 'متن دیدگاه را بنویسید.',
            'body.max' => 'دیدگاه نمی‌تواند بیش از ۳۰۰۰ نویسه باشد.',
            'mentionIds.*' => 'فهرست اعضای انتخاب‌شده معتبر نیست.',
            'mentionIds.*.*' => 'عضو انتخاب‌شده معتبر نیست.',
        ]);

        $author = auth()->user();
        $recipients = $this->recipients();
        DB::transaction(function () use ($author, $recipients): void {
            RecordComment::create([
                'project_id' => $this->project->id,
                'record_id' => $this->record->id,
                'user_id' => $author->id,
                'user_name' => $author->name,
                'body' => $this->body,
                'mentions' => $recipients->map(fn (User $user): array => ['uuid' => $user->uuid, 'name' => $user->name])->values()->all(),
            ]);

            app(NotificationCenter::class)->sendMany($recipients->map(fn (User $user): array => [
                'user' => $user,
                'title' => $author->name.' در یک دیدگاه به شما اشاره کرد',
                'body' => Str::limit($this->body, 200),
                'project' => $this->project,
                'record' => $this->record,
            ])->values()->all());
        });

        $this->reset('body', 'mentionIds');
        unset($this->timeline);
    }

    public function showMore(): void
    {
        $this->limit += 20;
    }

    /** @return Collection<int, RecordHistory|RecordComment> */
    #[Computed]
    public function timeline(): Collection
    {
        $history = $this->record->histories()->reorder()->latest()->latest('id')
            ->limit($this->limit + 1)->get(['id', 'action', 'user_name', 'changes', 'created_at']);
        $comments = RecordComment::query()->whereBelongsTo($this->project)->whereBelongsTo($this->record)
            ->latest()->latest('id')->limit($this->limit + 1)->get();

        return $history->toBase()->concat($comments)
            ->sortByDesc(fn (RecordHistory|RecordComment $event): array => [$event->created_at?->timestamp, $event instanceof RecordComment, $event->id])
            ->values();
    }
};
?>

<flux:card class="space-y-5" data-test="record-discussion">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading size="lg">گفت‌وگو و فعالیت‌ها</flux:heading>
        <flux:button type="button" size="sm" variant="ghost" wire:click="$refresh">به‌روزرسانی</flux:button>
    </div>

    @can('updateRecord', [$project, $record])
        <form wire:submit="addComment" class="space-y-3">
            <flux:textarea wire:model="body" label="دیدگاه جدید" rows="3" maxlength="3000" placeholder="دیدگاه خود را بنویسید. برای اشاره به هم‌تیمی، پیش از نام کامل او @ بگذارید." required />
            @if ($this->members->isNotEmpty())
                <details class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                    <summary class="cursor-pointer text-sm">اشاره به اعضای تیم</summary>
                    <flux:checkbox.group wire:model="mentionIds">
                        <div class="mt-3 grid max-h-44 gap-3 overflow-y-auto sm:grid-cols-2 lg:grid-cols-3">
                            @foreach ($this->members as $member)
                                <flux:checkbox wire:key="mention-{{ $member->uuid }}" :value="$member->uuid" :label="'@'.$member->name" />
                            @endforeach
                        </div>
                    </flux:checkbox.group>
                </details>
            @endif
            <flux:error name="mentionIds" />
            <flux:error name="mentionIds.*" />
            <div class="flex justify-end">
                <flux:button type="submit" variant="primary">ثبت دیدگاه</flux:button>
            </div>
        </form>
    @endcan

    <ol class="space-y-4 border-s border-zinc-200 ps-4 dark:border-zinc-700">
        @forelse ($this->timeline->take($limit) as $event)
            @php $isComment = $event instanceof \App\Models\RecordComment; @endphp
            <li class="space-y-2 text-sm" wire:key="{{ $isComment ? 'comment' : 'activity' }}-{{ $event->id }}">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-medium">{{ $event->user_name ?: 'سیستم' }}</span>
                    <flux:badge size="sm" color="zinc">{{ $isComment ? 'دیدگاه' : $event->actionLabel() }}</flux:badge>
                    <time class="text-xs text-zinc-500" dir="ltr" datetime="{{ $event->created_at?->toAtomString() }}">{{ $event->created_at?->format('Y-m-d H:i') }}</time>
                </div>
                @if ($isComment)
                    <p class="whitespace-pre-wrap wrap-anywhere leading-7">{{ $event->body }}</p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($event->mentions ?? [] as $mention)
                            <flux:badge size="sm" color="zinc" wire:key="comment-{{ $event->id }}-{{ $mention['uuid'] }}">{{ '@'.$mention['name'] }}</flux:badge>
                        @endforeach
                    </div>
                @elseif ($event->changes)
                    <div class="flex flex-wrap gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                        @foreach ($event->changes as $field => $change)
                            <span class="wrap-anywhere" wire:key="activity-{{ $event->id }}-{{ $loop->index }}">
                                {{ $event->changeLabel((string) $field) }}:
                                <del>{{ \Illuminate\Support\Str::limit($event->formatChangeValue($change['old'] ?? null), 60) }}</del>
                                ← {{ \Illuminate\Support\Str::limit($event->formatChangeValue($change['new'] ?? null), 60) }}
                            </span>
                        @endforeach
                    </div>
                @endif
            </li>
        @empty
            <li><flux:text>هنوز فعالیتی ثبت نشده است.</flux:text></li>
        @endforelse
    </ol>
    @if ($this->timeline->count() > $limit)
        <flux:button type="button" variant="outline" size="sm" wire:click="showMore">فعالیت‌های قدیمی‌تر</flux:button>
    @endif
</flux:card>
