@props([
    'sidebar' => false,
])

@if($sidebar)
    <flux:sidebar.brand {{ $attributes->merge(['aria-label' => 'کادا']) }}>
        <x-slot name="logo" class="flex items-center justify-center">
            <x-app-logo-icon class="size-5 fill-current text-white dark:text-black" />
        </x-slot>
    </flux:sidebar.brand>
@else
    <flux:brand {{ $attributes->merge(['aria-label' => 'کادا']) }}>
        <x-slot name="logo" class="flex items-center justify-center">
            <x-app-logo-icon class="size-5 fill-current text-white dark:text-black" />
        </x-slot>
    </flux:brand>
@endif
