<x-layouts::auth :title="$completed ? 'خوش اومدی' : 'اسمت را بگو'">
    <div class="flex flex-col gap-6">
        @if ($teamInvitation)
            <x-team-invitation-alert :invitation="$teamInvitation" :action="__('ادامه')" />
        @endif

        @if (! $completed)
            <div class="welcome-stage flex flex-col items-center gap-3 text-center" data-test="welcome-step-name">
                <div class="welcome-float flex size-16 items-center justify-center rounded-2xl bg-zinc-900 text-3xl text-white shadow-lg dark:bg-zinc-100 dark:text-zinc-900" aria-hidden="true">
                    👋
                </div>
                <flux:heading size="xl">سلام! خوش اومدی به خونه</flux:heading>
                <flux:subheading class="max-w-md">
                    حسابی ساختی و همه‌چیز آماده‌ست. فقط بگو دوست داری صدات کنیم چی تا از این به بعد با هم راحت‌تر باشیم.
                </flux:subheading>
            </div>

            <form method="POST" action="{{ route('welcome.onboarding.save', array_filter(['invitation' => $invitationCode ?? null])) }}" class="flex flex-col gap-5">
                @csrf
                <flux:input
                    name="name"
                    label="چه اسمی صدات کنیم؟"
                    :value="old('name', $user->name === 'همسفر تازه' ? '' : $user->name)"
                    type="text"
                    required
                    autofocus
                    autocomplete="name"
                    placeholder="مثلاً زهرا یا امیر"
                    data-test="welcome-name"
                />

                @error('name')
                    <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
                @enderror

                <flux:button variant="primary" type="submit" class="w-full" data-test="welcome-submit">
                    بریم ادامه
                </flux:button>
            </form>
        @else
            <div class="welcome-stage flex flex-col items-center gap-4 text-center" data-test="welcome-congrats">
                <div class="welcome-pop text-6xl" aria-hidden="true">🎉</div>
                <flux:heading size="xl">{{ $user->name }} جان، خوش اومدی!</flux:heading>
                <flux:subheading class="max-w-md leading-7">
                    تبریک! حسابت ساخته شد و میزکار شخصی‌ات آماده‌ست.
                    از همین‌جا اولین میزکار و پروژه‌هایت را بچین و کارها را راحت پیش ببر.
                </flux:subheading>

                <flux:button
                    variant="primary"
                    :href="route('khoneh.dashboard', array_filter(['invitation' => $invitationCode ?? null]))"
                    data-test="welcome-dashboard-link"
                    wire:navigate
                >
                    ورود به میزکار
                </flux:button>
            </div>
        @endif
    </div>
</x-layouts::auth>
