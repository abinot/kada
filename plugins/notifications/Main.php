<?php

namespace Plugins\Notifications;

use App\Core\Plugins\PluginAccess;
use App\Core\Plugins\PluginHooks;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use App\Services\NotificationCenter;

final class Main
{
    public function __construct(private readonly PluginAccess $access) {}

    public function register(PluginHooks $hooks): void
    {
        $hooks->register('notifications.send', $this->send(...));
        $hooks->register('record.history', function (array $context): void {
            ['actor' => $actor, 'project' => $project, 'record' => $record, 'history' => $history] = $context;
            if ($record->created_by === $actor->id || ! in_array($history->action, ['updated', 'bulk_updated', 'framework_applied'], true)) {
                return;
            }
            $activation = $this->access->forProject('notifications', $project, $actor, ['notifications.send']);
            if ($activation?->settings['notify_creator'] ?? false) {
                $this->send($context + ['recipient' => $record->creator, 'title' => 'ویرایش رکورد', 'body' => 'رکورد شما در «'.$project->name.'» به‌روز شد.']);
            }
        });
    }

    /** @param array{actor: User, recipient: ?User, project: Project, record: Record, title: string, body: string} $context */
    private function send(array $context): bool
    {
        ['actor' => $actor, 'recipient' => $recipient, 'project' => $project, 'record' => $record] = $context;
        if (! $recipient || ! $this->access->forProject('notifications', $project, $actor, ['notifications.send'])
            || ! $recipient->can('view', $project) || ! $this->access->source($record)?->is($project) || $record->trashed()) {
            return false;
        }

        app(NotificationCenter::class)->send($recipient, $context['title'], $context['body'], $project, $record);

        return true;
    }
}
