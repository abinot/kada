<!DOCTYPE html>
<html lang="fa" dir="rtl">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:start-2 focus:top-2 focus:z-50 focus:rounded-lg focus:bg-zinc-900 focus:p-3 focus:text-white">رفتن به محتوای صفحه</a>
        @php
            $isDashboard = request()->routeIs('khoneh', 'khoneh.dashboard') && ! request()->route('current_team');
            $workspaceTeams = $isDashboard ? collect() : auth()->user()->visibleWorkspaces();
        @endphp

        <flux:header container class="border-b border-zinc-200 bg-zinc-50 px-3 sm:px-5 dark:border-zinc-700 dark:bg-zinc-900">
            @unless ($isDashboard)
                <flux:sidebar.toggle class="lg:hidden me-2" icon="bars-2" inset="left" />
            @endunless

            <x-app-logo href="{{ route('khoneh.dashboard') }}" wire:navigate />

            <flux:navbar class="-mb-px ms-3 hidden lg:flex">
                <flux:navbar.item icon="layout-grid" :href="route('khoneh.dashboard')" :current="$isDashboard" wire:navigate>
                    {{ __('داشبورد') }}
                </flux:navbar.item>
            </flux:navbar>

            <flux:spacer />

            <livewire:command-palette />
            <livewire:notification-center />

            <flux:navbar class="me-1.5 hidden space-x-0.5 rtl:space-x-reverse py-0! sm:flex">
                <flux:tooltip :content="__('مدیریت تیم‌ها')" position="bottom">
                    <flux:navbar.item class="!h-10 [&>div>svg]:size-5" icon="users" :href="route('teams.index')" :label="__('تیم‌ها')" wire:navigate />
                </flux:tooltip>
                <flux:tooltip :content="__('تنظیمات')" position="bottom">
                    <flux:navbar.item class="!h-10 [&>div>svg]:size-5" icon="cog-6-tooth" :href="route('profile.edit')" :label="__('تنظیمات')" wire:navigate />
                </flux:tooltip>
            </flux:navbar>

            <x-desktop-user-menu :showTeam="false" />
        </flux:header>

        @unless ($isDashboard)
            <flux:sidebar collapsible="mobile" sticky class="lg:hidden border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
                <flux:sidebar.header>
                    <x-app-logo :sidebar="true" href="{{ route('khoneh.dashboard') }}" wire:navigate />
                    <flux:sidebar.collapse class="lg:hidden" />
                </flux:sidebar.header>

                @include('layouts.app.workspace-sidebar-items', ['mobile' => true])
            </flux:sidebar>
        @endunless

        <div class="flex min-h-[calc(100vh-4rem)] w-full items-start">
            @unless ($isDashboard)
                <aside class="sticky top-16 hidden h-[calc(100vh-4rem)] w-64 shrink-0 flex-col overflow-y-auto border-e border-zinc-200 bg-zinc-50 lg:flex dark:border-zinc-700 dark:bg-zinc-900">
                    @include('layouts.app.workspace-sidebar-items')
                </aside>
            @endunless

            <div class="min-w-0 flex-1 w-full">
                {{ $slot }}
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
