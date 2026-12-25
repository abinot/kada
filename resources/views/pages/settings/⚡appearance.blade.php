<?php

use Livewire\Component;
use Livewire\Attributes\Title;

new #[Title('تنظیمات نمایش')] class extends Component {
    //
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">تنظیمات نمایش</flux:heading>

    <x-pages::settings.layout heading="نمایش" subheading="حالت نمایشی حساب کاربری‌ات را انتخاب کن">
        <flux:radio.group x-data variant="segmented" x-model="$flux.appearance">
            <flux:radio value="light" icon="sun">روشن</flux:radio>
            <flux:radio value="dark" icon="moon">تاریک</flux:radio>
            <flux:radio value="system" icon="computer-desktop">سیستم</flux:radio>
        </flux:radio.group>
    </x-pages::settings.layout>
</section>
