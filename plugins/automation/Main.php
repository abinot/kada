<?php

namespace Plugins\Automation;

use App\Core\Plugins\PluginAccess;
use App\Core\Plugins\PluginFields;
use App\Core\Plugins\PluginHooks;
use App\Core\Plugins\PluginRecordData;
use App\Models\Project;
use App\Models\Record;
use App\Models\RecordHistory;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Plugins\Framework\FrameworkService;

final class Main
{
    public function __construct(private readonly PluginAccess $access, private readonly PluginRecordData $data) {}

    public function register(PluginHooks $hooks): void
    {
        $hooks->register('settings.validate.automation', $this->validate(...));
        $hooks->register('record.history', $this->apply(...));
        $hooks->register('records.table.header', fn (array $context): string => app(AutomationTable::class)->header($context));
        $hooks->register('records.table.cell', fn (array $context): string => app(AutomationTable::class)->cell($context));
        foreach (['records.actions', 'records.edit'] as $name) {
            $hooks->add($name, fn (array $context): string => app(AutomationTable::class)->action($context));
        }
    }

    /** @param array{rules: list<array<string, mixed>>} $settings */
    private function validate(array $settings): void
    {
        foreach ($settings['rules'] ?? [] as $i => $rule) {
            $operator = $rule['operator'];
            $prefix = 'settings.rules.'.$i.'.';
            if ($operator !== 'always' && blank($rule['field'] ?? null)) {
                throw ValidationException::withMessages([$prefix.'field' => 'کلید شرط را وارد کنید.']);
            }
            if (! in_array($operator, ['always', 'empty', 'changed'], true) && blank($rule['expected'] ?? null)) {
                throw ValidationException::withMessages([$prefix.'expected' => 'مقدار مقایسه را بنویسید.']);
            }
            if (in_array($operator, ['gt', 'lt'], true) && ! is_numeric($rule['expected'])) {
                throw ValidationException::withMessages([$prefix.'expected' => 'برای مقایسه، عدد وارد کنید.']);
            }
            if ($rule['action'] === 'set_field' && blank($rule['target'] ?? null)) {
                throw ValidationException::withMessages([$prefix.'target' => 'کلید فیلد مقصد را بنویسید.']);
            }
            if ($rule['action'] !== 'webhook' && blank($rule['value'] ?? null)) {
                throw ValidationException::withMessages([$prefix.'value' => 'مقدار اقدام را وارد کنید.']);
            }
        }
    }

    /** @param array{actor: User, project: Project, record: Record, history: RecordHistory} $context */
    private function apply(array $context): void
    {
        ['actor' => $actor, 'project' => $project, 'record' => $record, 'history' => $history] = $context;
        $activation = $this->access->forProject('automation', $project, $actor, ['records.read']);
        if (! $activation || $record->trashed() || ! in_array($history->action, ['created', 'updated', 'bulk_updated', 'imported', 'framework_applied', 'restored', 'version_restored'], true)) {
            return;
        }
        $permissions = $activation->permissions ?? [];
        $hooks = app(PluginHooks::class);
        foreach ($activation->settings['rules'] ?? [] as $rule) {
            if (! $rule['enabled'] || $rule['project'] !== $project->uuid || ! in_array($rule['event'], ['any', $history->action], true)
                || ! $this->matches($record, $history, $rule)) {
                continue;
            }

            $applied = match ($rule['action']) {
                'notify', 'notify_creator' => in_array('notifications.send', $permissions, true)
                    && $hooks->dispatch('notifications.send', $context + [
                        'recipient' => $rule['action'] === 'notify' ? $actor : $record->creator,
                        'title' => $rule['name'], 'body' => $rule['value'],
                    ]),
                'webhook' => in_array('connector.send', $permissions, true) && $hooks->dispatch('connector.send', $context),
                'create_record' => in_array('records.create', $permissions, true) && $this->followUp($actor, $project, $rule['value']),
                'set_title', 'set_note', 'set_field' => in_array('records.update', $permissions, true)
                    && $this->write($record, $project, $actor, $rule),
                default => false,
            };

            if ($applied) {
                $this->data->set($record, 'automation', 'last_rule:'.$project->id, $rule['name']);
                $hooks->dispatch('automation.applied', $context + ['rule' => $rule['name']]);
            }
        }
    }

    private function followUp(User $actor, Project $project, string $title): bool
    {
        if (! $actor->can('createRecord', $project)) {
            return false;
        }

        DB::transaction(function () use ($actor, $project, $title): void {
            $record = Record::query()->create(['title' => $title, 'created_by' => $actor->id]);
            $record->projects()->attach($project->id, ['added_by' => $actor->id]);
            $record->completeInitialHistory();
        });

        return true;
    }

    /** @param array<string, mixed> $rule */
    private function matches(Record $record, RecordHistory $history, array $rule): bool
    {
        $field = $rule['field'] ?? '';
        if ($rule['operator'] === 'changed') {
            $key = in_array($field, ['title', 'note'], true) ? $field : 'data.'.addcslashes(PluginFields::key($field), '\\.#');

            return array_key_exists($key, $history->changes ?? []);
        }

        return $rule['operator'] === 'always' || PluginFields::matches(PluginFields::value($record, $field), $rule['operator'], $rule['expected'] ?? '');
    }

    /** @param array<string, mixed> $rule */
    private function write(Record $record, Project $project, User $actor, array $rule): bool
    {
        return DB::transaction(function () use ($record, $project, $actor, $rule): bool {
            $current = $project->activeRecords()->whereKey($record->id)->lockForUpdate()->first();
            if (! $current || ! $actor->can('updateRecord', [$project, $current]) || ! $this->access->source($current)?->is($project)) {
                return false;
            }

            $before = $current->historySnapshot();
            if ($rule['action'] === 'set_field') {
                if (class_exists(FrameworkService::class) && app(FrameworkService::class)->hasAppliedTemplate($current)) {
                    return false;
                }
                $node = $current->rootValueAt($rule['target']);
                if ($node && ! in_array($node->value_type, ['string', 'text'], true)) {
                    return false;
                }
                $node ??= $current->values()->create(['key' => $rule['target'], 'value_type' => 'string']);
                $node->updateValue($rule['value'], 'string');
                $current->touch();
            } else {
                $current->update([$rule['action'] === 'set_title' ? 'title' : 'note' => $rule['value']]);
            }
            $logged = $current->logChanges($before, 'automation_applied', $actor);
            $record->refresh();

            return $logged !== null;
        });
    }
}
