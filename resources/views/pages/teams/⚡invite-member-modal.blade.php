<?php

use App\Enums\TeamRole;
use App\Models\Team;
use App\Rules\UniqueTeamInvitation;
use App\Support\PhoneNumber;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public Team $team;

    public string $invitePhone = '';

    public string $inviteRole = 'member';

    public function mount(Team $team): void
    {
        $this->team = $team;
    }

    public function createInvitation(): void
    {
        Gate::authorize('inviteMember', $this->team);

        $this->invitePhone = PhoneNumber::normalize($this->invitePhone) ?? $this->invitePhone;

        $validated = $this->validate([
            'invitePhone' => ['required', 'string', 'regex:/^09\\d{9}$/', new UniqueTeamInvitation($this->team)],
            'inviteRole' => ['required', 'string', Rule::enum(TeamRole::class)],
        ]);

        $this->team->invitations()->create([
            'phone' => $validated['invitePhone'],
            'role' => TeamRole::from($validated['inviteRole']),
            'invited_by' => Auth::id(),
            'expires_at' => now()->addDays(3),
        ]);

        $this->reset('invitePhone', 'inviteRole');
        $this->dispatch('close-modal', name: 'invite-member');

        Flux::toast(variant: 'success', text: 'دعوت‌نامه ثبت شد.');

        $this->redirectRoute('teams.edit', ['team' => $this->team->uuid], navigate: true);
    }

    #[Computed]
    public function availableRoles(): array
    {
        return TeamRole::assignable();
    }
}; ?>

<flux:modal name="invite-member" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
    <form wire:submit="createInvitation" class="space-y-6">
        <div>
            <flux:heading size="lg">دعوت عضو جدید به تیم</flux:heading>
            <flux:subheading>برای پیوستن به این تیم، دعوت‌نامه بفرست.</flux:subheading>
        </div>

        <div class="space-y-4">
            <flux:input wire:model="invitePhone" type="tel" label="شماره موبایل" dir="ltr" required data-test="invite-phone" />

            <flux:select wire:model="inviteRole" label="نقش" data-test="invite-role">
                @foreach ($this->availableRoles as $role)
                    <flux:select.option value="{{ $role['value'] }}">{{ $role['label'] }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">انصراف</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" type="submit" data-test="invite-submit">ارسال دعوت‌نامه</flux:button>
        </div>
    </form>
</flux:modal>
