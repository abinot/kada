<?php

namespace Plugins\Reminder\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Plugins\Reminder\ReminderService;

class ReminderDashboard extends Component
{
    #[Locked]
    public int $limit = 6;

    public function loadMore(): void
    {
        $this->limit += 6;
    }

    public function render(): View
    {
        $user = Auth::user();
        $items = $user ? app(ReminderService::class)->dashboardItems($user, array_values($user->teams()->pluck('teams.id')->all())) : collect();

        return view('partials.reminder-dashboard', [
            'items' => $items->take($this->limit)->all(),
            'total' => $items->count(),
            'hasMore' => $items->count() > $this->limit,
        ]);
    }
}
