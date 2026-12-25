<?php

use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('تنظیمات امنیت')] class extends Component {}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">تنظیمات امنیت</flux:heading>

    <x-pages::settings.layout heading="امنیت" subheading="ورود به حساب با کد یکبارمصرف انجام می‌شود">
        <flux:card class="mt-6">
            <div class="space-y-2">
                <flux:heading size="sm">ورود بدون رمز عبور</flux:heading>
                <flux:text class="text-sm text-neutral-600 dark:text-neutral-400">
                    برای ورود یا ثبت‌نام، فقط شماره موبایل خود را وارد می‌کنید و کد یکبارمصرف را تأیید می‌کنید.
                </flux:text>
            </div>
        </flux:card>
    </x-pages::settings.layout>
</section>
