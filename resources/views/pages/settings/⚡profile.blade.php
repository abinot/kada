<?php

use App\Concerns\ProfileValidationRules;
use App\Support\PhoneNumber;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('پروفایل')] class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $phone = '';

    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->phone = Auth::user()->phone ?? '';
    }

    public function updateProfileInformation(): void
    {
        $user = Auth::user();
        $this->phone = PhoneNumber::normalize($this->phone) ?? $this->phone;

        $validated = $this->validate($this->profileRules($user->id));

        $user->fill($validated);
        $user->save();

        Flux::toast(variant: 'success', text: 'پروفایل به‌روزرسانی شد.');
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading level="2" class="sr-only">پروفایل</flux:heading>

    <x-pages::settings.layout heading="پروفایل" subheading="نام و شماره موبایلت را به‌روز کن">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" label="نام" type="text" required autofocus autocomplete="name" />

            <flux:input wire:model="phone" label="شماره موبایل" type="tel" required autocomplete="tel" dir="ltr" />

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="update-profile-button">
                        ذخیره
                    </flux:button>
                </div>
            </div>
        </form>

        <livewire:pages::settings.delete-user-form />
    </x-pages::settings.layout>
</section>
