<!DOCTYPE html>
<html lang="fa" dir="rtl">
    <head>
        @include('partials.head', ['title' => 'کادا'])
    </head>
    <body class="min-h-screen bg-zinc-50 text-zinc-900 antialiased dark:bg-zinc-900 dark:text-zinc-100">
        <div class="mx-auto flex min-h-screen w-full max-w-5xl flex-col px-4 py-6 sm:px-6 lg:px-8">
            <header class="flex items-center justify-between gap-3">
                <a href="{{ route('home') }}" class="flex items-center gap-2 text-lg font-bold text-zinc-900 dark:text-zinc-100">
                    <span class="flex size-9 items-center justify-center overflow-hidden rounded-xl bg-zinc-900 p-1.5 dark:bg-zinc-100">
                        <img src="{{ asset('favicon.svg') }}" alt="" class="size-full object-contain">
                    </span>
                    کادا
                </a>

                <nav class="flex items-center gap-2">
                    @auth
                        <flux:button href="{{ route('khoneh.dashboard') }}" size="sm" variant="primary">
                            ورود به میزکار
                        </flux:button>
                    @else
                        <flux:button href="{{ route('login') }}" size="sm" variant="primary">
                            ورود و ثبت‌نام
                        </flux:button>
                    @endauth
                </nav>
            </header>

            <main class="flex flex-1 flex-col items-center justify-center py-12 text-center sm:py-20">
                <span class="mb-4 inline-flex items-center rounded-full border border-zinc-200 bg-white px-3 py-1 text-xs font-medium text-zinc-600 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">
                    میزکار تیمی داده‌ها و پروژه‌ها
                </span>

                <h1 class="max-w-2xl text-3xl font-bold leading-tight text-zinc-900 sm:text-5xl dark:text-zinc-100">
                    داده‌های تیم‌ات را ساده، مرتب و همیشه در دسترس نگه دار
                </h1>

                <p class="mt-4 max-w-xl text-sm leading-7 text-zinc-600 sm:text-base dark:text-zinc-400">
                    کادا فضایی برای ساخت میزکارهای مستقل، مدیریت پروژه‌ها و رکوردهای تیمی است؛ با یادآورهای هوشمند و افزونه‌های قابل تنظیم.
                </p>

                <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                    @auth
                        <flux:button href="{{ route('khoneh.dashboard') }}" variant="primary" icon="layout-grid">
                            رفتن به میزکارها
                        </flux:button>
                    @else
                        <flux:button href="{{ route('login') }}" variant="primary" icon="phone">
                            ورود با شماره موبایل
                        </flux:button>
                    @endauth
                </div>
            </main>

            <footer class="border-t border-zinc-200 pt-4 text-center text-xs text-zinc-500 dark:border-zinc-700 dark:text-zinc-400">
                ساخته‌شده برای کار تیمی آرام‌تر
            </footer>
        </div>
    </body>
</html>
