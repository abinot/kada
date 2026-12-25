<?php

namespace Plugins\Reminder\Concerns;

use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Plugins\Reminder\ReminderService;
use Throwable;

trait HandlesReminderForm
{
    public string $message = '';

    public string $dueAt = '';

    public bool $showMe = true;

    public bool $showAll = false;

    /**
     * @var array<int, int|string>
     */
    public array $recipientIds = [];

    public bool $preNotifyEnabled = false;

    public string $preNotifyStart = '';

    public string $preNotifyEnd = '';

    public int $preNotifyInterval = 1;

    public int $previewLimit = ReminderService::DEFAULT_PREVIEW_LIMIT;

    /**
     * @var array<string, mixed>
     */
    public array $reminder = [];

    protected function loadReminderIntoForm(Record $record): void
    {
        try {
            $reminder = app(ReminderService::class)->getReminder($record);
        } catch (Throwable) {
            $this->reminder = [];

            return;
        }

        $this->reminder = $reminder;
        $this->fillReminderForm($reminder);
    }

    /**
     * @param  array<string, mixed>  $reminder
     */
    protected function fillReminderForm(array $reminder): void
    {
        $this->message = (string) ($reminder[ReminderService::KEY_MESSAGE] ?? '');
        $this->dueAt = $this->formatReminderDueAt($reminder[ReminderService::KEY_DUE_AT] ?? null);
        $this->showMe = (bool) ($reminder[ReminderService::KEY_SHOW_ME] ?? true);
        $this->showAll = (bool) ($reminder[ReminderService::KEY_SHOW_ALL] ?? false);
        $this->recipientIds = array_values(array_map('intval', $reminder[ReminderService::KEY_RECIPIENT_IDS] ?? []));
        $preNotify = $reminder[ReminderService::KEY_PRE_NOTIFY] ?? [];
        $this->preNotifyEnabled = (bool) ($preNotify['enabled'] ?? false);
        $this->preNotifyStart = (string) ($preNotify['start'] ?? '');
        $this->preNotifyEnd = (string) ($preNotify['end'] ?? '');
        $this->preNotifyInterval = max(1, (int) ($preNotify['interval'] ?? 1));
        $this->previewLimit = ReminderService::DEFAULT_PREVIEW_LIMIT;
    }

    protected function resetReminderForm(): void
    {
        $this->message = '';
        $this->dueAt = '';
        $this->showMe = true;
        $this->showAll = false;
        $this->recipientIds = [];
        $this->preNotifyEnabled = false;
        $this->preNotifyStart = '';
        $this->preNotifyEnd = '';
        $this->preNotifyInterval = 1;
        $this->previewLimit = ReminderService::DEFAULT_PREVIEW_LIMIT;
        $this->reminder = [];
    }

    public function updatedShowAll(mixed $value): void
    {
        if ((bool) $value) {
            $this->showMe = true;
            $this->recipientIds = [];
        }
    }

    public function updatedShowMe(mixed $value): void
    {
        if ($this->showAll && ! (bool) $value) {
            $this->showMe = true;
        }
    }

    public function updatedRecipientIds(): void
    {
        $this->recipientIds = array_values(array_filter(array_map('intval', (array) $this->recipientIds)));

        if ($this->recipientIds !== []) {
            $this->showMe = false;
            $this->showAll = false;
        }
    }

    /**
     * @return Collection<int, User>
     */
    public function reminderRecipients(): Collection
    {
        $team = $this->reminderTeam();

        if (! $team) {
            return collect();
        }

        return $team->members()->orderBy('users.name')->get();
    }

    public function reminderTeam(): ?Team
    {
        if (isset($this->team) && $this->team instanceof Team) {
            return $this->team;
        }

        if (isset($this->team) && is_string($this->team) && $this->team !== '') {
            return Team::query()->where('uuid', $this->team)->first();
        }

        return Auth::user()?->currentTeam;
    }

    /**
     * @return array<int, string>
     */
    public function reminderPreviewDates(): array
    {
        if (! $this->preNotifyEnabled || $this->preNotifyStart === '' || $this->preNotifyEnd === '') {
            return [];
        }

        try {
            $all = app(ReminderService::class)->scheduleDates(
                $this->preNotifyStart,
                $this->preNotifyEnd,
                max(1, $this->preNotifyInterval),
            );
        } catch (Throwable) {
            return [];
        }

        return array_slice($all, 0, max(1, $this->previewLimit));
    }

    public function reminderPreviewTotal(): int
    {
        if (! $this->preNotifyEnabled || $this->preNotifyStart === '' || $this->preNotifyEnd === '') {
            return 0;
        }

        try {
            return count(app(ReminderService::class)->scheduleDates(
                $this->preNotifyStart,
                $this->preNotifyEnd,
                max(1, $this->preNotifyInterval),
            ));
        } catch (Throwable) {
            return 0;
        }
    }

    public function reminderHasMorePreview(): bool
    {
        return $this->reminderPreviewTotal() > count($this->reminderPreviewDates());
    }

    public function reminderRemainingPreview(): int
    {
        return max(0, $this->reminderPreviewTotal() - count($this->reminderPreviewDates()));
    }

    public function loadMorePreview(int $step = ReminderService::DEFAULT_PREVIEW_LIMIT): void
    {
        $this->previewLimit += max(1, $step === 0 ? ReminderService::DEFAULT_PREVIEW_LIMIT : $step);
    }

    public function updatedPreNotifyEnabled(): void
    {
        $this->previewLimit = ReminderService::DEFAULT_PREVIEW_LIMIT;
    }

    public function updatedPreNotifyStart(): void
    {
        $this->previewLimit = ReminderService::DEFAULT_PREVIEW_LIMIT;
    }

    public function updatedPreNotifyEnd(): void
    {
        $this->previewLimit = ReminderService::DEFAULT_PREVIEW_LIMIT;
    }

    public function updatedPreNotifyInterval(): void
    {
        if ($this->preNotifyInterval < 1) {
            $this->preNotifyInterval = 1;
        }

        $this->previewLimit = ReminderService::DEFAULT_PREVIEW_LIMIT;
    }

    public function updatedDueAt(): void
    {
        // Keep the computed due date available to the form preview.
    }

    public function wantsReminder(): bool
    {
        return trim($this->message) !== ''
            || trim($this->dueAt) !== ''
            || $this->preNotifyEnabled
            || $this->showAll
            || ! $this->showMe
            || $this->recipientIds !== [];
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected function reminderValidationRules(): array
    {
        return [
            'message' => ['required', 'string', 'max:1000'],
            'dueAt' => ['required', 'date'],
            'recipientIds' => ['array'],
            'recipientIds.*' => ['integer'],
            'preNotifyInterval' => ['integer', 'min:1', 'max:365'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function reminderValidationMessages(): array
    {
        return [
            'message.required' => 'متن یادآور الزامی است.',
            'message.max' => 'متن یادآور نباید بیشتر از ۱۰۰۰ کاراکتر باشد.',
            'dueAt.required' => 'زمان یادآور الزامی است.',
            'dueAt.date' => 'زمان یادآور معتبر نیست.',
        ];
    }

    protected function validateReminderFields(): void
    {
        $this->validate($this->reminderValidationRules(), $this->reminderValidationMessages());

        if ($this->preNotifyEnabled) {
            $this->validate([
                'preNotifyStart' => ['required', 'date'],
                'preNotifyEnd' => ['required', 'date', 'after_or_equal:preNotifyStart'],
                'preNotifyInterval' => ['required', 'integer', 'min:1', 'max:365'],
            ], [
                'preNotifyStart.required' => 'تاریخ شروع یادآوری‌های دوره‌ای الزامی است.',
                'preNotifyEnd.required' => 'تاریخ پایان یادآوری‌های دوره‌ای الزامی است.',
                'preNotifyEnd.after_or_equal' => 'تاریخ پایان نباید قبل از تاریخ شروع باشد.',
                'preNotifyInterval.min' => 'فاصله روزها باید حداقل ۱ باشد.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function reminderOptions(): array
    {
        $recipients = array_values(array_unique(array_filter(array_map('intval', $this->recipientIds))));
        $showAll = $this->showAll;
        $showMe = $this->showMe;

        if ($recipients !== []) {
            $showMe = false;
            $showAll = false;
        } elseif ($showAll) {
            $showMe = true;
        }

        return [
            'show_me' => $showMe,
            'show_all' => $showAll,
            'recipient_ids' => $recipients,
            'pre_notify' => [
                'enabled' => $this->preNotifyEnabled,
                'start' => $this->preNotifyEnabled ? $this->preNotifyStart : '',
                'end' => $this->preNotifyEnabled ? $this->preNotifyEnd : '',
                'interval' => max(1, $this->preNotifyInterval),
            ],
        ];
    }

    protected function ensureReminderAccessFor(Record $record): void
    {
        app(ReminderService::class)->ensureAccessFor($record);
    }

    /**
     * @return array<string, mixed>
     */
    protected function persistReminderFor(Record $record): array
    {
        $this->ensureReminderAccessFor($record);

        $reminder = app(ReminderService::class)->schedule(
            $record,
            trim($this->message),
            $this->dueAt,
            $this->reminderOptions(),
        );

        $this->reminder = $reminder;

        return $reminder;
    }

    protected function formatReminderDueAt(mixed $value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i');
        }

        if (is_string($value) && $value !== '') {
            try {
                return Carbon::parse($value)->format('Y-m-d\TH:i');
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }
}
