<div class="flex items-start gap-6 max-md:flex-col max-md:gap-4">
    <div class="w-full shrink-0 pb-4 md:w-[220px]">
        <flux:navlist aria-label="تنظیمات">
            <flux:navlist.item :href="route('profile.edit')" wire:navigate>پروفایل</flux:navlist.item>
            <flux:navlist.item :href="route('security.edit')" wire:navigate>امنیت</flux:navlist.item>
            <flux:navlist.item :href="route('api-keys.index')" wire:navigate>کلیدهای API</flux:navlist.item>
            <flux:navlist.item :href="route('notifications.index')" wire:navigate>اعلان‌ها</flux:navlist.item>
            <flux:navlist.item :href="route('teams.index')" :current="request()->routeIs('teams.*')" wire:navigate>تیم‌ها</flux:navlist.item>
            <flux:navlist.item :href="route('appearance.edit')" wire:navigate>نمایش</flux:navlist.item>
        </flux:navlist>
    </div>

    <flux:separator class="md:hidden" />

    <div class="min-w-0 flex-1 self-stretch max-md:pt-4">
        <flux:heading>{{ $heading ?? '' }}</flux:heading>
        <flux:subheading>{{ $subheading ?? '' }}</flux:subheading>

        <div class="mt-5 w-full max-w-lg">
            {{ $slot }}
        </div>
    </div>
</div>
