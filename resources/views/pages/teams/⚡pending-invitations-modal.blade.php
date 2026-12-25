<?php

use App\Models\TeamInvitation;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\PhoneNumber;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public bool $showPendingInvitationsModal = true;

    public function mount(): void
    {
        if (session()->pull('team-invitation-accepted')) {
            Flux::toast(variant: 'success', text: 'دعوت‌نامه پذیرفته شد.');
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{code: string, inviter_name: string, team_name: string, role: string, expires: ?string}>
     */
    #[Computed]
    public function pendingInvitations(): \Illuminate\Support\Collection
    {
        $phone = PhoneNumber::normalize(Auth::user()->phone);

        return TeamInvitation::query()
            ->with(['inviter', 'team'])
            ->whereHas('team')
            ->where('phone', $phone)
            ->whereNull('accepted_at')
            ->where(fn ($query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>=', now()))
            ->latest()
            ->get()
            ->map(fn (TeamInvitation $invitation) => [
                'code' => $invitation->code,
                'inviter_name' => $invitation->inviter->name,
                'team_name' => $invitation->team->name,
                'role' => ($invitation->project_access['label'] ?? '') ?: $invitation->role->label(),
                'expires' => $invitation->expires_at?->format('Y-m-d H:i'),
            ]);
    }

    public function acceptInvitation(string $code): void
    {
        $user = Auth::user();

        DB::transaction(function () use ($user, $code): void {
            $invitation = $this->findPendingInvitation($code);
            $team = $invitation->team;

            $team->memberships()->firstOrCreate(
                ['user_id' => $user->id],
                ['role' => $invitation->role, 'project_access' => $invitation->project_access]
            );

            $invitation->update(['accepted_at' => now()]);

            $user->switchTeam($team);
        });

        session()->flash('team-invitation-accepted', true);

        $this->redirectRoute('khoneh', navigate: true);
    }

    public function declineInvitation(string $code): void
    {
        DB::transaction(fn () => $this->findPendingInvitation($code)->delete());

        Flux::toast(variant: 'success', text: 'دعوت رد شد.');
    }

    private function findPendingInvitation(string $code): TeamInvitation
    {
        $invitation = TeamInvitation::query()
            ->where('code', $code)
            ->whereHas('team')
            ->lockForUpdate()
            ->first();

        if (! $invitation) {
            throw ValidationException::withMessages([
                'invitation' => ['دعوت‌نامه پیدا نشد.'],
            ]);
        }

        if ($invitation->accepted_at !== null) {
            throw ValidationException::withMessages([
                'invitation' => ['این دعوت‌نامه قبلاً پذیرفته شده است.'],
            ]);
        }

        if ($invitation->isExpired()) {
            throw ValidationException::withMessages([
                'invitation' => ['این دعوت‌نامه منقضی شده است.'],
            ]);
        }

        if (PhoneNumber::normalize($invitation->phone) !== PhoneNumber::normalize(Auth::user()->phone)) {
            throw ValidationException::withMessages([
                'invitation' => ['این دعوت برای شماره موبایل دیگری ثبت شده است.'],
            ]);
        }

        return $invitation;
    }

}; ?>

<div>
    @if ($this->pendingInvitations->isNotEmpty())
        <flux:modal name="pending-invitations" wire:model="showPendingInvitationsModal" focusable class="max-w-lg">
            <div data-test="pending-invitations-modal" class="space-y-6">
                <div>
                    <flux:heading size="lg">دعوت‌نامه‌های تیم</flux:heading>
                    <flux:subheading>تیم‌هایی که به آن‌ها دعوت شده‌ای را بپذیر یا رد کن.</flux:subheading>
                </div>

                <div class="grid gap-4">
                    @foreach ($this->pendingInvitations as $invitation)
                        <div wire:key="invite-{{ $invitation['code'] }}" data-test="pending-invitation-row" class="rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                            <div class="space-y-1">
                                <p class="font-medium">{{ $invitation['team_name'] }}</p>
                                <flux:text class="text-sm text-zinc-500 dark:text-zinc-400">
                                    {{ $invitation['inviter_name'] }} تو را به تیم «{{ $invitation['team_name'] }}» دعوت کرده است.
                                </flux:text>
                                <flux:text class="text-sm">نقش: {{ $invitation['role'] }} @if ($invitation['expires']) · مهلت پذیرش: <bdi dir="ltr">{{ $invitation['expires'] }}</bdi> @endif</flux:text>
                            </div>

                            <div class="mt-4 flex justify-end gap-2">
                                <flux:button
                                    variant="filled"
                                    wire:click="declineInvitation('{{ $invitation['code'] }}')"
                                    wire:loading.attr="disabled"
                                    data-test="pending-invitation-decline"
                                >
                                    رد دعوت
                                </flux:button>

                                <flux:button
                                    variant="primary"
                                    wire:click="acceptInvitation('{{ $invitation['code'] }}')"
                                    wire:loading.attr="disabled"
                                    data-test="pending-invitation-accept"
                                >
                                    پذیرفتن دعوت
                                </flux:button>
                            </div>
                        </div>
                    @endforeach
                </div>
                <flux:error name="invitation" />
            </div>
        </flux:modal>
    @endif
</div>
