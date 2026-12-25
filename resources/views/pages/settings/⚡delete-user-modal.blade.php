<?php

use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    public bool $confirmed = false;

    public function deleteUser(Logout $logout): void
    {
        $this->validate([
            'confirmed' => ['accepted'],
        ], [
            'confirmed.accepted' => 'برای حذف حساب، تأیید کنید که از این کار مطمئن هستید.',
        ]);

        tap(Auth::user(), $logout(...))->delete();

        $this->redirect('/', navigate: true);
    }
}; ?>

<flux:modal name="confirm-user-deletion" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
    <form method="POST" wire:submit="deleteUser" class="space-y-6">
        <div>
            <flux:heading size="lg">حذف حساب کاربری</flux:heading>

            <flux:subheading>
                با حذف حساب کاربری، همه‌ی منابع و اطلاعاتت برای همیشه پاک می‌شوند.
            </flux:subheading>
        </div>

        <flux:checkbox
            wire:model="confirmed"
            label="از حذف دائمی حساب کاربری‌ام مطمئن هستم."
            data-test="confirm-delete-checkbox"
        />

        @error('confirmed')
            <flux:text class="text-sm text-red-600">{{ $message }}</flux:text>
        @enderror

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">انصراف</flux:button>
            </flux:modal.close>

            <flux:button variant="danger" type="submit" data-test="confirm-delete-user-button">
                حذف حساب کاربری
            </flux:button>
        </div>
    </form>
</flux:modal>
