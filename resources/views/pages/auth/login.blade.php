<x-layouts::auth :title="__('ورود یا ثبت‌نام')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('خوش اومدی!')" description="شماره موبایلت را بنویس؛ اگر حساب داشته باشی کد ورود و اگر تازه‌وارد باشی کد ثبت‌نام برایت می‌آید." />

        <x-auth-session-status class="text-center" :status="session('status')" />

        @if ($teamInvitation)
            <x-team-invitation-alert :invitation="$teamInvitation" :action="__('ورود')" />
        @endif

        <form method="POST" action="{{ route('login.store', array_filter(['invitation' => $invitationCode ?? null])) }}" class="flex flex-col gap-6">
            @csrf

            <flux:input
                name="phone"
                label="شماره موبایل"
                :value="old('phone')"
                type="tel"
                required
                autofocus
                autocomplete="tel"
                placeholder="09121234567"
                dir="ltr"
                data-test="login-phone"
            />

            @error('phone')
                <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
            @enderror

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    ادامه
                </flux:button>
            </div>
        </form>

        <p class="text-center text-sm leading-6 text-zinc-500 dark:text-zinc-400">
            با ادامه، کد یک‌بارمصرف برایت پیامک می‌شود. نه گذرواژه‌ای لازم است، نه فرم ثبت‌نام جداگانه.
        </p>
    </div>
</x-layouts::auth>
