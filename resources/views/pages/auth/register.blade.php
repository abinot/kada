<x-layouts::auth :title="__('ثبت‌نام')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('ثبت‌نام با کد یکبارمصرف')" description="نام و شماره موبایل خود را وارد کنید تا کد تأیید ثبت شود." />

        <x-auth-session-status class="text-center" :status="session('status')" />

        @if ($teamInvitation)
            <x-team-invitation-alert :invitation="$teamInvitation" :action="__('ثبت‌نام')" />
        @endif

        <form method="POST" action="{{ route('register.store', array_filter(['invitation' => $invitationCode ?? null])) }}" class="flex flex-col gap-6">
            @csrf

            <flux:input
                name="name"
                label="نام و نام خانوادگی"
                :value="old('name')"
                type="text"
                required
                autofocus
                autocomplete="name"
                placeholder="نام کامل"
                data-test="register-name"
            />

            <flux:input
                name="phone"
                label="شماره موبایل"
                :value="old('phone')"
                type="tel"
                required
                autocomplete="tel"
                placeholder="09121234567"
                dir="ltr"
                data-test="register-phone"
            />

            @error('name')
                <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
            @enderror
            @error('phone')
                <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
            @enderror

            <div class="flex items-center justify-end">
                <flux:button type="submit" variant="primary" class="w-full" data-test="register-user-button">
                    دریافت کد ثبت‌نام
                </flux:button>
            </div>
        </form>

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-zinc-600 dark:text-zinc-400">
            <span>قبلاً ثبت‌نام کرده‌اید؟</span>
            <flux:link
                :href="route('login', array_filter(['invitation' => $invitationCode ?? null]))"
                data-test="team-invitation-login-link"
                wire:navigate
            >
                وارد شوید
            </flux:link>
        </div>
    </div>
</x-layouts::auth>
