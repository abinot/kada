<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark" dir="rtl">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-neutral-100 antialiased dark:bg-linear-to-b dark:from-neutral-950 dark:to-neutral-900">
        <div class="bg-zinc-50 dark:bg-zinc-950 flex min-h-svh flex-col items-center justify-center gap-4 p-4 sm:gap-6 sm:p-6 md:p-10">
            <div class="flex w-full max-w-lg flex-col gap-6">
                <a href="{{ route('home') }}" class="flex flex-col items-center gap-2 font-medium" wire:navigate>
                    <span class="flex h-9 w-9 items-center justify-center rounded-md">
                        <x-app-logo-icon class="size-9 fill-current text-black dark:text-white" />
                    </span>

                    <span class="sr-only">{{ config('app.name', 'Kada') }}</span>
                </a>

                <div class="flex flex-col gap-6">
                    <div class="rounded-xl border border-zinc-200 bg-white dark:bg-zinc-900 dark:border-zinc-700 text-zinc-800 dark:text-zinc-100 shadow-xs">
                        <div class="px-4 py-6 sm:px-8 sm:py-8">{{ $slot }}</div>
                    </div>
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
