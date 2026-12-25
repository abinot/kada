<x-layouts::auth :title="__('تأیید کد ورود')">
    <div class="flex flex-col gap-6">
        @if ($exposedCode)
            <div data-test="otp-exposed-code" class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-center text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100">
                <div class="text-sm">کد تأیید (حالت تست):</div>
                <div class="mt-1 text-2xl font-bold tracking-[0.35em]" dir="ltr">{{ $exposedCode }}</div>
                <div class="mt-1 text-[11px] text-amber-700 dark:text-amber-300">برای اجرای واقعی، نمایش کد در محیط تست را خاموش کنید.</div>
            </div>
        @endif

        <x-auth-header
            :title="$purpose === 'register' ? 'تأیید ثبت‌نام' : 'تأیید ورود'"
            :description="'کد تأیید به شماره ' . $phone . ' پیامک شد.'"
        />

        <x-auth-session-status class="text-center" :status="session('status')" />

        @if ($teamInvitation)
            <x-team-invitation-alert :invitation="$teamInvitation" :action="$purpose === 'register' ? 'ثبت‌نام' : 'ورود'" />
        @endif

        <form method="POST" action="{{ route('otp.verify.submit', array_filter(['invitation' => $invitationCode ?? null])) }}" class="flex flex-col gap-6">
            @csrf

            <flux:input
                name="code"
                label="کد تأیید"
                type="text"
                inputmode="numeric"
                required
                autofocus
                autocomplete="one-time-code"
                placeholder="123456"
                dir="ltr"
                data-test="otp-code"
            />

            @error('code')
                <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
            @enderror

            <flux:button variant="primary" type="submit" class="w-full" data-test="verify-otp-button">
                تأیید و ادامه
            </flux:button>
        </form>

        <div class="flex items-center justify-between gap-2 text-sm">
            <form method="POST" action="{{ route('otp.resend', array_filter(['invitation' => $invitationCode ?? null])) }}">
                @csrf
                <flux:button type="submit" variant="ghost" size="sm" data-test="resend-otp-button">
                    ارسال دوباره کد
                </flux:button>
            </form>

            <flux:link :href="route('login', array_filter(['invitation' => $invitationCode ?? null]))" wire:navigate>
                تغییر شماره
            </flux:link>
        </div>
    </div>
</x-layouts::auth>
