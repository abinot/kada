<?php

use App\Models\ApiKey;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('کلیدهای API')] class extends Component
{
    public string $name = '';
    public string $expires = '';
    public bool $readOnly = false;
    public bool $all = false;
    public array $teamIds = [];
    public array $projectIds = [];

    #[Computed]
    public function workspaces(): Collection
    {
        return auth()->user()->visibleWorkspaces();
    }

    #[Computed]
    public function keys(): Collection
    {
        return auth()->user()->apiKeys()->whereNull('revoked_at')->latest('id')->get();
    }

    public function issue(): void
    {
        $this->name = trim($this->name);
        $projects = $this->workspaces->flatMap->projects;
        $this->validate([
            'name' => ['required', 'string', 'max:100'],
            'expires' => ['nullable', 'date_format:Y-m-d', 'after:today'],
            'teamIds' => ['array', 'list'],
            'teamIds.*' => ['integer', 'distinct', Rule::in($this->workspaces->modelKeys())],
            'projectIds' => ['array', 'list'],
            'projectIds.*' => ['integer', 'distinct', Rule::in($projects->pluck('id'))],
        ], [
            'name.required' => 'برای کلید یک نام بنویس.',
            'expires.after' => 'تاریخ انقضا باید پس از امروز باشد.',
            'teamIds.*.in' => 'دسترسی به این میزکار نداری.',
            'projectIds.*.in' => 'دسترسی به این پروژه نداری.',
        ]);

        if (! $this->all && ! $this->teamIds && ! $this->projectIds) {
            $this->addError('scope', 'حداقل یک پروژه یا میزکار انتخاب کن.');

            return;
        }

        $scope = [
            'all' => $this->all,
            'teams' => $this->all ? [] : array_map('intval', $this->teamIds),
            'projects' => $this->all ? [] : $projects->whereNotIn('team_id', $this->teamIds)
                ->whereIn('id', $this->projectIds)->pluck('id')->all(),
        ];
        $token = ApiKey::issue(auth()->user(), $this->name, $scope, $this->readOnly,
            $this->expires ? now()->parse($this->expires)->startOfDay() : null);
        $this->reset();
        unset($this->keys);
        $this->dispatch('api-key-issued', token: $token)->self();
    }

    public function revoke(int $id): void
    {
        $key = auth()->user()->apiKeys()->whereNull('revoked_at')->findOrFail($id);
        $key->revoked_at = now();
        $key->save();
        unset($this->keys);
        $this->dispatch('api-key-revoked')->self();
    }
};
?>

<section class="w-full" x-data="{ token: '', copied: false }"
    x-on:api-key-issued="token = $event.detail.token; copied = false; $nextTick(() => $refs.token.focus())"
    x-on:api-key-revoked="token = ''" x-on:livewire:navigating.window="token = ''">
    @include('partials.settings-heading')
    <x-pages::settings.layout heading="کلیدهای API" subheading="برای هر اتصال یک کلید جدا بساز. دسترسی کلید همیشه به مجوزهای فعلی خودت محدود است.">
        <div class="space-y-6">
            <div x-cloak x-show="token" class="space-y-3 rounded-xl border border-amber-400 bg-amber-50 p-4 dark:bg-amber-950/40" role="status">
                <p class="text-sm">کلید ساخته شد. فقط همین بار نمایش داده می‌شود.</p>
                <input aria-label="کلید جدید" readonly x-ref="token" x-bind:value="token" x-on:focus="$el.select()" dir="ltr" class="w-full rounded-lg border border-zinc-400 p-2 font-mono text-sm" />
                <div class="flex gap-2">
                    <flux:button size="sm" x-on:click="$refs.token.select(); if (navigator.clipboard) navigator.clipboard.writeText(token).then(() => copied = true)"><span x-text="copied ? 'کپی شد' : 'کپی کلید'"></span></flux:button>
                    <flux:button size="sm" variant="ghost" x-on:click="token = ''">بستن</flux:button>
                </div>
            </div>
            <form wire:submit="issue" class="space-y-4">
                <flux:input wire:model="name" label="نام کلید" placeholder="مثلاً اتصال حسابداری" maxlength="100" required />
                <fieldset class="space-y-3 rounded-xl border border-zinc-200 p-4 text-sm dark:border-zinc-700">
                    <legend class="px-1 font-medium">محدوده دسترسی</legend>
                    <label class="flex items-center gap-2 font-semibold"><input type="checkbox" wire:model.live="all" /> کل حساب کاربری</label>
                    @foreach ($this->workspaces as $team)
                        @php($wholeTeam = $all || in_array($team->id, $teamIds))
                        <div wire:key="api-team-{{ $team->id }}" class="ms-2 space-y-2 border-s border-zinc-200 ps-3 dark:border-zinc-700">
                            <label class="flex items-center gap-2">
                                @if ($all)
                                    <input type="checkbox" wire:key="all-team-{{ $team->id }}" checked disabled />
                                @else
                                    <input type="checkbox" wire:key="select-team-{{ $team->id }}" wire:model.live="teamIds" value="{{ $team->id }}" />
                                @endif
                                {{ $team->name }}
                            </label>
                            @foreach ($team->projects as $project)
                                <label class="ms-5 flex items-center gap-2" wire:key="scope-project-{{ $project->id }}-{{ (int) $wholeTeam }}">
                                    @if ($wholeTeam)
                                        <input type="checkbox" checked disabled />
                                    @else
                                        <input type="checkbox" wire:model="projectIds" value="{{ $project->id }}" />
                                    @endif
                                    {{ $project->name }}
                                </label>
                            @endforeach
                        </div>
                    @endforeach
                    <flux:text class="text-xs">انتخاب حساب یا میزکار، پروژه‌های آینده‌ی آن را هم شامل می‌شود.</flux:text>
                    @foreach (['scope', 'teamIds.*', 'projectIds.*'] as $error)
                        @error($error)<p role="alert" class="text-red-600 dark:text-red-400">{{ $message }}</p>@enderror
                    @endforeach
                </fieldset>
                <flux:checkbox wire:model="readOnly" label="فقط خواندن" />
                <flux:input wire:model="expires" type="date" label="انقضا در ابتدای روز (اختیاری)" min="{{ now()->addDay()->toDateString() }}" />
                <flux:button type="submit" variant="primary">ساخت کلید</flux:button>
            </form>
            <flux:separator />
            <flux:heading>کلیدهای من</flux:heading>
            @forelse ($this->keys as $key)
                <article class="space-y-2 rounded-xl border border-zinc-200 p-3 text-sm dark:border-zinc-700" wire:key="api-key-{{ $key->id }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <strong class="break-all">{{ $key->name }}</strong>
                        <flux:button type="button" size="xs" variant="danger" wire:click="revoke({{ $key->id }})" wire:confirm="دسترسی این کلید فوراً قطع شود؟">لغو کلید</flux:button>
                    </div>
                    <div class="flex flex-wrap gap-2"><code dir="ltr">{{ $key->prefix }}…</code><span>{{ $key->read_only ? 'فقط خواندن' : 'خواندن و نوشتن' }}</span></div>
                    <ul class="list-inside list-disc text-xs leading-6">
                        @if ($key->scope['all'])
                            <li>کل حساب کاربری</li>
                        @else
                            @foreach ($this->workspaces as $team)
                                @if ($key->coversTeam($team->id))
                                    <li>{{ $team->name }} · همه‌ی پروژه‌ها</li>
                                @else
                                    @foreach ($team->projects as $project)
                                        @if ($key->coversProject($project))<li>{{ $team->name }} · {{ $project->name }}</li>@endif
                                    @endforeach
                                @endif
                            @endforeach
                        @endif
                    </ul>
                    <flux:text class="text-xs">آخرین استفاده: {{ $key->last_used_at?->format('Y-m-d H:i') ?? 'استفاده نشده' }} · انقضا: {{ $key->expires_at?->isPast() ? 'منقضی شده' : ($key->expires_at?->toDateString() ?? 'ندارد') }}</flux:text>
                </article>
            @empty
                <flux:text>هنوز کلیدی نداری.</flux:text>
            @endforelse
            <details class="space-y-3 rounded-xl bg-zinc-50 p-3 text-sm dark:bg-zinc-900">
                <summary class="cursor-pointer">راهنمای اتصال به API نسخه ۱</summary>
                <p>در هدر درخواست‌ها کلید را پس از Bearer قرار بده. نشانی فهرست رکوردهای هر پروژه در <code>records_url</code> برمی‌گردد.</p>
                <pre dir="ltr" class="overflow-x-auto rounded bg-zinc-950 p-3 text-xs leading-6 text-zinc-100">Authorization: Bearer &lt;key&gt;
Accept: application/json
GET /api/v1/workspaces
GET /api/v1/projects/{uuid}/records?per_page=25
POST /api/v1/projects/{uuid}/records
{"title":"نمونه","rows":[{"key":"تعداد","type":"integer","value":2}]}</pre>
                <p>برای خواندن، ویرایش یا حذف یک رکورد، شناسه‌ی UUID آن را به انتهای نشانی رکوردها اضافه کن و به ترتیب از GET، PATCH یا DELETE استفاده کن. ارسال آرایه‌ی <code>rows</code> همه‌ی فیلدهای عادی را جایگزین می‌کند؛ برای حفظ فیلدها و زیرمجموعه‌ها شناسه‌ی آن‌ها را هم بفرست.</p>
            </details>
        </div>
    </x-pages::settings.layout>
</section>
