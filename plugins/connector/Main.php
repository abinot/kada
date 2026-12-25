<?php

namespace Plugins\Connector;

use App\Core\Plugins\PluginAccess;
use App\Core\Plugins\PluginHooks;
use App\Jobs\DeliverPluginRequest;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordHistory;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class Main
{
    public function __construct(private readonly PluginAccess $access) {}

    public function register(PluginHooks $hooks): void
    {
        $hooks->register('settings.validate.connector', $this->validate(...));
        $hooks->register('record.history', fn (array $context): bool => $this->enqueue($context, 'webhook'));
        $hooks->register('connector.send', fn (array $context): bool => $this->enqueue($context, 'rule'));
        $link = function (array $context): string {
            $record = $context['record'] ?? null;
            $project = $context['project'] ?? null;
            if (! $record instanceof Record || ! $project instanceof Project || ! auth()->check()
                || ! $this->activation($project, $record, auth()->user(), 'api')) {
                return '';
            }
            $url = route('connector.record', ['current_team' => $project->team, 'project' => $project, 'record' => $record]);

            return '<a wire:navigate class="text-sm underline" href="'.e($url).'">دریافت از سرویس بیرونی</a>';
        };
        $hooks->add('record.show', $link);
        $hooks->add('records.show.sections', $link);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $previous
     */
    private function validate(array $settings, array $previous): void
    {
        foreach (['webhook_url' => 'secret', 'api_url' => 'api_token'] as $url => $secret) {
            if (! isset($settings[$url])) {
                continue;
            }
            app(ConnectorEndpoint::class)->host($settings[$url], $url);
            if (empty($settings['project'])) {
                throw ValidationException::withMessages(['settings.project' => 'پروژهٔ مجاز را انتخاب کنید.']);
            }
            if (isset($previous[$secret]) && ($previous[$url] ?? null) !== $settings[$url] && $previous[$secret] === $settings[$secret]) {
                throw ValidationException::withMessages(['settings.'.$secret => 'برای مقصد جدید کلید را دوباره وارد کنید.']);
            }
        }
        if (isset($settings['webhook_url']) && blank($settings['secret'] ?? null)) {
            throw ValidationException::withMessages(['settings.secret' => 'وب‌هوک به کلید امضا نیاز دارد.']);
        }
        if (isset($settings['api_url']) && ! preg_match('/^[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9_-]+)*$/D', $settings['response_key'] ?? '')) {
            throw ValidationException::withMessages(['settings.response_key' => 'مسیر مقدار پاسخ معتبر نیست.']);
        }
        if (isset($settings['api_token']) && preg_match('/[\r\n]/', $settings['api_token'])) {
            throw ValidationException::withMessages(['settings.api_token' => 'توکن دسترسی معتبر نیست.']);
        }
    }

    /** @param array{actor: User, project: Project, record: Record, history?: RecordHistory} $context */
    public function enqueue(array $context, string $mode): bool
    {
        ['actor' => $actor, 'project' => $project, 'record' => $record] = $context;
        $history = $context['history'] ?? null;
        $activation = $this->activation($project, $record, $actor, $mode, $history);
        if (! $activation) {
            return false;
        }

        DeliverPluginRequest::dispatch($activation->id, $this->fingerprint($activation), $project->id, $record->id, $actor->id,
            $mode, $history?->id, (string) Str::uuid())->afterCommit();

        return true;
    }

    public function activation(Project $project, Record $record, User $actor, string $mode, ?RecordHistory $history = null): ?PluginActivation
    {
        $permission = $mode === 'api' ? 'connector.fetch' : 'connector.send';
        $activation = $this->access->forProject('connector', $project, $actor, ['records.read', $permission]);
        $settings = $activation?->settings ?? [];
        if (($settings['project'] ?? null) !== $project->uuid || ! $this->access->source($record)?->is($project)) {
            return null;
        }
        if ($mode === 'api') {
            return isset($settings['api_url']) && ! $record->trashed() && $actor->can('updateRecord', [$project, $record]) ? $activation : null;
        }

        if (! $history || $history->record_id !== $record->id || $history->user_id !== $actor->id
            || ! isset($settings['webhook_url'], $settings['secret']) || ($record->trashed() && $history->action !== 'deleted')) {
            return null;
        }
        $trigger = $settings['event'] ?? 'rule';
        if ($mode === 'rule') {
            return $trigger === 'rule' && $this->access->forProject('automation', $project, $actor, ['records.read', 'connector.send']) ? $activation : null;
        }

        return $mode === 'webhook' && in_array($trigger, ['any', $history->action], true) ? $activation : null;
    }

    public function fingerprint(PluginActivation $activation): string
    {
        return hash('sha256', json_encode($activation->settings, JSON_THROW_ON_ERROR));
    }
}
