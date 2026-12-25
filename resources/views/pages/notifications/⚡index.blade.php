<?php

use App\Services\NotificationCenter;
use App\Services\NotificationPreferences;
use Flux\Flux;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('مرکز اعلان‌ها')] class extends Component
{
    use WithPagination;

    public bool $unreadOnly = false;

    public string $timezone = '';

    public string $email = '';

    public bool $sms = false;

    public function mount(NotificationPreferences $preferences): void
    {
        $settings = $preferences->for(auth()->user());
        $this->timezone = $settings['timezone'];
        $this->email = $settings['email'] ?? '';
        $this->sms = $settings['sms'];
    }

    #[Computed]
    public function inbox(): Paginator
    {
        return app(NotificationCenter::class)->visibleTo(auth()->user())
            ->when($this->unreadOnly, fn ($query) => $query->whereNull('read_at'))
            ->orderByDesc('id')->simplePaginate(15);
    }

    public function updatedUnreadOnly(): void
    {
        $this->resetPage();
    }

    public function markRead(string $id, NotificationCenter $center): void
    {
        $center->markRead(auth()->user(), $id);
        $this->dispatch('notifications-read');
    }

    public function markAllRead(NotificationCenter $center): void
    {
        $center->markAllRead(auth()->user());
        $this->resetPage();
        $this->dispatch('notifications-read');
    }

    public function savePreferences(NotificationPreferences $preferences): void
    {
        $this->validate([
            'timezone' => ['required', 'timezone:all'],
            'email' => ['nullable', 'email', 'max:254'],
        ], [
            'timezone.*' => 'منطقهٔ زمانی معتبر انتخاب کنید.',
            'email.*' => 'نشانی ایمیل معتبر وارد کنید.',
        ]);

        $preferences->update(auth()->user(), [
            'timezone' => $this->timezone,
            'email' => trim($this->email) ?: null,
            'sms' => $this->sms,
        ]);
        Flux::toast(variant: 'success', text: 'تنظیمات اعلان‌ها ذخیره شد.');
    }

    /** @param array<string, mixed> $subscription */
    public function subscribe(array $subscription, NotificationPreferences $preferences): void
    {
        abort_unless($preferences->configured('push'), 403);
        $validated = Validator::make($subscription, [
            'endpoint' => ['required', 'string', 'url:https', 'max:2048'],
            'keys' => ['required', 'array:p256dh,auth'],
            'keys.p256dh' => ['required', 'string', 'max:256', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
            'keys.auth' => ['required', 'string', 'max:128', 'regex:/^[A-Za-z0-9_-]+={0,2}$/'],
        ], ['*' => 'مشخصات اشتراک مرورگر معتبر نیست.'])->validate();
        $preferences->update(auth()->user(), ['push' => $validated]);
        Flux::toast(variant: 'success', text: 'اعلان مرورگر فعال شد.');
    }

    public function unsubscribe(NotificationPreferences $preferences): void
    {
        $preferences->update(auth()->user(), ['push' => null]);
        Flux::toast(variant: 'success', text: 'اعلان مرورگر غیرفعال شد.');
    }
};
?>

@inject('preferences', 'App\Services\NotificationPreferences')
@php
    $saved = $preferences->for(auth()->user());
    $channels = ['email' => 'ایمیل', 'sms' => 'پیامک', 'push' => 'مرورگر'];
    $statuses = ['queued' => 'در صف', 'sending' => 'در حال ارسال', 'sent' => 'ارسال شد', 'failed' => 'ناموفق', 'skipped' => 'ارسال نشد'];
@endphp
<section dir="rtl" class="mx-auto flex max-w-3xl flex-col gap-5 py-4" wire:poll.60s.visible>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">مرکز اعلان‌ها</flux:heading>
        <flux:button size="sm" wire:click="markAllRead">خواندن همه</flux:button>
    </div>
    <details class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" wire:key="notification-settings">
        <summary class="cursor-pointer text-sm font-medium">تنظیمات دریافت اعلان و منطقهٔ زمانی</summary>
        <form wire:submit="savePreferences" class="mt-4 grid gap-4 sm:grid-cols-2">
            <flux:select label="منطقهٔ زمانی" dir="ltr" wire:model="timezone">
                @foreach (DateTimeZone::listIdentifiers() as $zone)
                    <option wire:key="zone-{{ $zone }}" value="{{ $zone }}">{{ $zone }}</option>
                @endforeach
            </flux:select>
            <flux:input type="email" dir="ltr" wire:model="email" label="ایمیل اعلان‌ها (اختیاری)" placeholder="name@example.com" />
            <div class="space-y-2 text-xs text-zinc-500 sm:col-span-2 dark:text-zinc-400">
                <flux:checkbox wire:model="sms" label="پیامک به شمارهٔ حساب من" />
                <p>همهٔ اعلان‌ها اینجا ذخیره می‌شوند. برای توقف ایمیل، نشانی را پاک کنید.</p>
                @foreach ($channels as $channel => $label)
                    @unless ($preferences->configured($channel))
                        <p wire:key="unavailable-{{ $channel }}">سرویس {{ $label }} هنوز روی سرور تنظیم نشده است.</p>
                    @endunless
                @endforeach
            </div>
            <div class="sm:col-span-2"><flux:button type="submit" variant="primary">ذخیره تنظیمات</flux:button></div>
        </form>
        @if ($preferences->configured('push') || $saved['push'])
            <div class="mt-4 flex flex-wrap items-center gap-3" x-data="{ busy: false, error: false }">
                @if ($preferences->configured('push'))
                    <flux:button size="sm" x-bind:disabled="busy" x-on:click="
                        busy = true; error = false;
                        try {
                            if (await Notification.requestPermission() !== 'granted') throw new Error();
                            const scope = @js(route('notifications.index', [], false));
                            const worker = await navigator.serviceWorker.register(@js(route('notifications.worker', [], false)), { scope });
                            if (!worker.active) {
                                const pending = worker.installing || worker.waiting;
                                await new Promise((resolve, reject) => {
                                    const check = () => {
                                        if (pending.state === 'activated') resolve();
                                        if (pending.state === 'redundant') reject(new Error());
                                    };
                                    pending.addEventListener('statechange', check);
                                    check();
                                });
                            }
                            const previous = await worker.pushManager.getSubscription();
                            if (previous) await previous.unsubscribe();
                            const subscription = await worker.pushManager.subscribe({
                                userVisibleOnly: true, applicationServerKey: @js(config('notification_center.push.public_key'))
                            });
                            await $wire.subscribe(subscription.toJSON());
                        } catch (e) { error = true; } finally { busy = false; }
                    ">{{ $saved['push'] ? 'انتقال اعلان‌ها به این مرورگر' : 'فعال‌سازی اعلان این مرورگر' }}</flux:button>
                @endif
                @if ($saved['push'])
                    <flux:button size="sm" wire:click="unsubscribe">قطع اعلان مرورگر</flux:button>
                @endif
                <p class="text-sm text-red-600" x-cloak x-show="error">اتصال برقرار نشد. دسترسی اعلان‌ها و پشتیبانی مرورگر را بررسی کنید.</p>
                @error('endpoint') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                @error('keys*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
        @endif
    </details>
    <flux:checkbox wire:model.live="unreadOnly" label="فقط خوانده‌نشده‌ها" />
    <div class="divide-y divide-zinc-200 dark:divide-zinc-700">
        @forelse ($this->inbox as $notification)
            <article wire:key="notice-{{ $notification->id }}" class="flex flex-col gap-2 py-4">
                <div class="flex flex-wrap items-center gap-2">
                    @unless ($notification->read_at)<flux:badge color="blue" size="sm">جدید</flux:badge>@endunless
                    <h2 class="font-medium wrap-anywhere">{{ $notification->data['title'] }}</h2>
                    <time dir="ltr" class="ms-auto text-xs text-zinc-500 dark:text-zinc-400" datetime="{{ $notification->created_at->toAtomString() }}">
                        {{ $notification->created_at->setTimezone($saved['timezone'])->format('Y-m-d H:i') }}
                    </time>
                </div>
                <p class="text-sm leading-7 whitespace-pre-wrap wrap-anywhere text-zinc-700 dark:text-zinc-300">{{ $notification->data['body'] }}</p>
                <div class="flex flex-wrap items-center gap-3 text-xs text-zinc-500 dark:text-zinc-400">
                    @foreach ($notification->data['channels'] as $channel => $status)
                        <span wire:key="{{ $notification->id }}-{{ $channel }}">{{ $channels[$channel] }}: {{ $statuses[$status] }}</span>
                    @endforeach
                    @if ($notification->data['url'])
                        <a class="font-medium text-blue-600 hover:underline dark:text-blue-400" href="{{ $notification->data['url'] }}" wire:navigate>{{ $notification->record_id ? 'مشاهدهٔ رکورد' : 'مشاهدهٔ پروژه' }}</a>
                    @endif
                    @unless ($notification->read_at)
                        <flux:button size="xs" variant="ghost" class="ms-auto" wire:click="markRead('{{ $notification->id }}')">خواندم</flux:button>
                    @endunless
                </div>
            </article>
        @empty
            <p class="py-10 text-center text-sm text-zinc-500">{{ $unreadOnly ? 'همهٔ اعلان‌ها را خوانده‌اید.' : 'هنوز اعلانی ندارید.' }}</p>
        @endforelse
    </div>
    <div class="flex justify-between">
        @unless ($this->inbox->onFirstPage())<flux:button wire:click="previousPage" size="sm">جدیدتر</flux:button>@endunless
        @if ($this->inbox->hasMorePages())<flux:button wire:click="nextPage" size="sm" class="ms-auto">قدیمی‌تر</flux:button>@endif
    </div>
</section>
