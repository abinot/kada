<?php

use App\Concerns\EditsProjectAccess;
use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Rules\UniqueTeamInvitation;
use App\Services\NotificationCenter;
use App\Support\PhoneNumber;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    use EditsProjectAccess;

    public Team $team;

    public string $invitePhone = '';

    public string $inviteRole = 'member';

    public function mount(Team $team): void
    {
        $this->team = $team;
    }

    public function createInvitation(): void
    {
        $this->invitePhone = PhoneNumber::normalize($this->invitePhone) ?? $this->invitePhone;

        DB::transaction(function (): void {
            $team = Team::query()->lockForUpdate()->findOrFail($this->team->id);
            Gate::authorize('inviteMember', $team);

            $validated = $this->validate([
                'invitePhone' => ['bail', 'required', 'string', 'regex:/^09\\d{9}$/', new UniqueTeamInvitation($team)],
                'inviteRole' => ['required', 'string', Rule::in(array_column($this->availableRoles, 'value'))],
            ], [
                'invitePhone.required' => 'شماره موبایل را وارد کن.',
                'invitePhone.regex' => 'شماره موبایل باید ۱۱ رقم باشد و با ۰۹ شروع شود.',
                'inviteRole.in' => 'این نقش قابل انتخاب نیست.',
            ]);

            $team->invitations()->create([
                'phone' => $validated['invitePhone'],
                'role' => TeamRole::from($validated['inviteRole']),
                'project_access' => $this->inviteRole === 'member' ? $this->validatedAccess($team) : null,
                'invited_by' => Auth::id(),
                'expires_at' => now()->addDays(3),
            ]);

            $recipient = User::query()->where('phone', $validated['invitePhone'])->first();
            if ($recipient) {
                app(NotificationCenter::class)->send($recipient, 'دعوت به میزکار',
                    "به میزکار «{$team->name}» دعوت شدی. تا سه روز فرصت داری دعوت را در داشبورد بپذیری یا رد کنی.");
            }
        });

        $this->reset('invitePhone', 'inviteRole');
        $this->loadProjectAccess(null);
        $this->dispatch('close-modal', name: 'invite-member');

        Flux::toast(variant: 'success', text: 'دعوت‌نامه ثبت شد.');

        $this->redirectRoute('teams.edit', ['team' => $this->team->uuid], navigate: true);
    }

    #[Computed]
    public function availableRoles(): array
    {
        return array_filter(TeamRole::assignable(), fn (array $role): bool => $role['value'] === 'member' || Auth::user()->ownsTeam($this->team));
    }

    protected function accessTeam(): Team
    {
        return $this->team;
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

            <flux:select wire:model.live="inviteRole" label="نقش" data-test="invite-role">
                @foreach ($this->availableRoles as $role)
                    <flux:select.option value="{{ $role['value'] }}">{{ $role['label'] }}</flux:select.option>
                @endforeach
            </flux:select>
            @if ($inviteRole === 'member')
                @include('partials.project-access', ['projects' => $this->accessProjects])
            @else
                <flux:text>مدیر به تمام پروژه‌ها و رکوردهای این میزکار دسترسی دارد.</flux:text>
            @endif
        </div>

        <div class="flex justify-end space-x-2 rtl:space-x-reverse">
            <flux:modal.close>
                <flux:button variant="filled">انصراف</flux:button>
            </flux:modal.close>
            <flux:button variant="primary" type="submit" data-test="invite-submit">ارسال دعوت‌نامه</flux:button>
        </div>
    </form>
</flux:modal>
