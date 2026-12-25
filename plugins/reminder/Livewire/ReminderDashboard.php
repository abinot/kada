<?php

namespace Plugins\Reminder\Livewire;

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;
use Plugins\Reminder\ReminderService;

class ReminderDashboard extends Component
{
    public int $limit = 6;

    public function loadMore(): void
    {
        $this->limit += 6;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function reminders(): array
    {
        $user = Auth::user();

        if (! $user) {
            return [];
        }

        $teams = $user->teams()->get()->keyBy('id');
        if ($teams->isEmpty()) {
            return [];
        }

        $records = app(ReminderService::class)
            ->visibleRemindersForUser($user->id, $teams->keys()->all())
            ->take($this->limit);

        $items = [];

        foreach ($records as $record) {
            /** @var Record $record */
            /** @var Project|null $project */
            $project = $record->projects->first();
            if (! $project) {
                continue;
            }

            /** @var Team|null $team */
            $team = $teams->get($project->team_id);
            if (! $team) {
                continue;
            }

            $reminder = app(ReminderService::class)->getReminder($record);

            $items[] = [
                'record' => $record,
                'project' => $project,
                'team' => $team,
                'message' => (string) ($reminder[ReminderService::KEY_MESSAGE] ?? ''),
                'due_at' => $reminder[ReminderService::KEY_DUE_AT] ?? null,
                'href' => route('projects.records.show', [
                    'current_team' => $team,
                    'project' => $project,
                    'record' => $record,
                ]),
            ];
        }

        return $items;
    }

    public function totalVisible(): int
    {
        $user = Auth::user();

        if (! $user) {
            return 0;
        }

        $teamIds = $user->teams()->pluck('teams.id')->all();

        return app(ReminderService::class)->visibleRemindersForUser($user->id, $teamIds)->count();
    }

    public function render(): View
    {
        $items = $this->reminders();

        return view('partials.reminder-dashboard', [
            'items' => $items,
            'total' => max($this->totalVisible(), count($items)),
            'hasMore' => $this->totalVisible() > count($items),
        ]);
    }
}
