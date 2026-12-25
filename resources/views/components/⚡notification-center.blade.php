<?php

use App\Services\NotificationCenter;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    #[Computed]
    public function unreadCount(): int
    {
        return app(NotificationCenter::class)->unreadCount(auth()->user());
    }
};
?>

<div class="relative" wire:poll.60s.visible x-on:notifications-read.window="$wire.$refresh()" dir="rtl">
    @auth
        <flux:button :href="route('notifications.index')" wire:navigate variant="ghost" icon="bell"
            :aria-label="'مرکز اعلان‌ها، '.$this->unreadCount.' خوانده‌نشده'" title="مرکز اعلان‌ها" />
        @if ($this->unreadCount)
            <span data-test="unread-count" aria-live="polite" class="pointer-events-none absolute -top-0.5 end-0 grid min-h-4 min-w-4 place-items-center rounded-full bg-red-600 px-1 text-xs font-medium text-white">
                {{ $this->unreadCount }}
            </span>
        @endif
    @endauth
</div>
