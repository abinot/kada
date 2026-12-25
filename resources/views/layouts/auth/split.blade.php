<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark" dir="rtl">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white antialiased dark:bg-linear-to-b dark:from-neutral-950 dark:to-neutral-900">
        <div class="relative grid min-h-dvh flex-col items-center justify-center px-4 py-8 sm:px-6 sm:py-10 lg:max-w-none lg:grid-cols-2 lg:px-0 lg:py-0">
            <div class="bg-neutral-900 relative hidden h-full flex-col p-10 text-white lg:flex dark:border-e dark:border-neutral-800">
                <div class="absolute inset-0 bg-neutral-900"></div>
                <a href="{{ route('home') }}" class="relative z-20 flex items-center text-lg font-medium" wire:navigate>
                    <span class="flex h-10 w-10 items-center justify-center rounded-md">
                        <x-app-logo-icon class="me-2 h-7 fill-current text-white" />
                    </span>
                    {{ config('app.name', 'Kada') }}
                </a>

                <div class="relative z-20 mt-auto space-y-4">
                    <flux:heading size="lg">کده، خانه‌ی میزکارهای تیم شما</flux:heading>
                    <flux:text class="max-w-sm leading-7 text-neutral-300">
                        میزکارها، پروژه‌ها و رکوردهای تیم‌تان را ساده، سریع و فارسی مدیریت کنید.
                    </flux:text>
                </div>
            </div>
            <div class="w-full lg:p-8">
                <div class="mx-auto flex w-full max-w-md flex-col justify-center gap-6 sm:w-full lg:max-w-md">
                    <a href="{{ route('home') }}" class="z-20 flex flex-col items-center gap-2 font-medium lg:hidden" wire:navigate>
                        <span class="flex h-9 w-9 items-center justify-center rounded-md">
                            <x-app-logo-icon class="size-9 fill-current text-black dark:text-white" />
                        </span>

                        <span class="sr-only">{{ config('app.name', 'Kada') }}</span>
                    </a>
                    {{ $slot }}
                </div>
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
