<div x-data="{
        step: 1, key: 'kada.tour.{{ $user->uuid }}',
        init() { try { if (localStorage.getItem(this.key)) this.step = 0 } catch {} },
        finish() { this.step = 0; try { localStorage.setItem(this.key, 'done') } catch {} }
    }" x-cloak>
    <button x-show="!step" x-on:click="step = 1" class="rounded-lg text-sm font-medium underline underline-offset-4">راهنمای شروع</button>
    <section x-show="step" aria-label="تور آشنایی با کادا" class="space-y-3 rounded-xl border border-zinc-200 bg-zinc-50 p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <div class="flex items-center justify-between gap-3">
            <h2 class="font-semibold">خوش آمدی، {{ $user->name }}!</h2>
            <button class="rounded-lg px-2 py-1 text-sm" x-on:click="finish()">رد کردن راهنما</button>
        </div>
        <div aria-live="polite" class="text-sm leading-7 text-zinc-700 dark:text-zinc-300">
            <p x-show="step === 1">از کارت‌های پایین یک میزکار را باز کن. هر میزکار در زبانه‌ای جدا باز می‌شود تا هم‌زمان به چند تیم سر بزنی.</p>
            <p x-show="step === 2">داخل میزکار، یک پروژه را انتخاب کن. از بخش رکوردها می‌توانی اطلاعات را ببینی و در صورت داشتن دسترسی، اولین رکورد را ثبت کنی.</p>
            <p x-show="step === 3">در فرم رکورد می‌توانی برای سررسید یادآور بگذاری. زنگ بالای صفحه اعلان‌هایت را نشان می‌دهد.</p>
            <p x-show="step === 4">برای پیدا کردن یک پروژه یا رکورد، روی ذره‌بین بزن یا <kbd dir="ltr">Ctrl / ⌘ + K</kbd> را فشار بده. از همین‌جا به تنظیمات و کلیدهای API هم دسترسی داری.</p>
        </div>
        <div class="flex flex-wrap items-center gap-3 text-sm">
            <progress class="h-1.5 w-20 accent-zinc-800 dark:accent-zinc-200" aria-label="پیشرفت راهنما" max="4" x-bind:value="step"></progress>
            <span x-text="step + ' از ۴'"></span>
            <button x-show="step > 1" x-on:click="step--" class="ms-auto rounded-lg px-3 py-2">قبلی</button>
            <button x-on:click="step === 4 ? finish() : step++" x-text="step === 4 ? 'پایان' : 'بعدی'" class="rounded-lg bg-zinc-900 px-4 py-2 text-white dark:bg-white dark:text-zinc-900"></button>
        </div>
    </section>
</div>
