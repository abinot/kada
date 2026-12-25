<?php

use App\Core\Plugins\PluginHooks;
use App\Core\Plugins\PluginManager;
use App\Core\Plugins\PluginRecordData;
use App\Enums\PluginScope;
use App\Models\Project;
use App\Models\Record;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Plugins\Livewire\PluginManagerPanel;
use Plugins\Reports\Livewire\ReportDashboard;

/** @return array{User, Project, PluginManager} */
function workflowWorkspace(): array
{
    $owner = User::factory()->create();
    $project = Project::factory()->for($owner->currentTeam)->create();
    $manager = app(PluginManager::class);
    $manager->sync();

    return [$owner, $project, $manager];
}

it('applies matching rules after project and value attachment without triggering nested histories', function () {
    [$owner, $project, $manager] = workflowWorkspace();
    $this->actingAs($owner);
    $rule = ['name' => 'تأیید <درخواست>', 'event' => 'any', 'project' => $project->uuid,
        'field' => 'amount', 'operator' => 'gt', 'expected' => '10', 'action' => 'set_field', 'target' => 'status', 'value' => 'مجاز'];
    Livewire::test(PluginManagerPanel::class)->call('openSettings', 'automation')->call('addRow', 'rules')
        ->assertSee('کلید شرط')->set('settings.rules.0', $rule)->call('saveSettings')
        ->assertHasNoErrors()->assertSet('editingSettingsSlug', null);
    $seen = [];
    app(PluginHooks::class)->register('record.history', function (array $context) use (&$seen): void {
        $seen[] = $context['history']->action;
    });

    $records = DB::transaction(function () use ($project): array {
        $records = [];
        foreach ([11, 10] as $amount) {
            $record = Record::factory()->create();
            $record->projects()->attach($project);
            $record->setValue('amount', $amount);
            $record->completeInitialHistory();
            $records[] = $record;
        }

        return $records;
    });

    expect($seen)->toBe(['created', 'created']);
    expect($records[0]->getValue('status'))->toBe('مجاز');
    expect($records[1]->getValue('status'))->toBeNull();
    expect($records[0]->histories()->pluck('action')->all())->toBe(['created', 'automation_applied']);
    $hooks = app(PluginHooks::class);
    expect($hooks->render('records.table.header', compact('project', 'records')))->toContain('<th');
    expect($hooks->render('records.table.cell', ['project' => $project, 'record' => $records[0]]))->toContain('<td', 'تأیید &lt;درخواست&gt;');
    $manager->deactivate('automation', PluginScope::Team, $project->team_id);
    expect($hooks->render('records.table.header', compact('project')))->toBe('');
});

it('creates a single follow-up without recursively applying the same rule', function () {
    [$owner, $project, $manager] = workflowWorkspace();
    $this->actingAs($owner);
    $manager->activate('automation', PluginScope::Team, $project->team_id, ['rules' => [[
        'name' => 'پیگیری', 'project' => $project->uuid, 'action' => 'create_record', 'value' => 'تماس بعدی',
    ]]], ['records.read', 'records.create']);

    DB::transaction(function () use ($project): void {
        $project->records()->save(Record::factory()->make(['title' => 'درخواست']));
    });

    expect($project->records()->orderBy('records.id')->pluck('title')->all())->toBe(['درخواست', 'تماس بعدی']);
    expect($project->records()->where('title', 'تماس بعدی')->sole()->histories()->sole()->user_id)->toBe($owner->id);
});

it('drops rolled back events and prevents writes without project or plugin edit rights', function () {
    [$owner, $project, $manager] = workflowWorkspace();
    $member = User::factory()->create();
    $project->team->members()->attach($member, ['role' => 'member', 'project_access' => ['default' => ['view']]]);
    $record = Record::factory()->create(['title' => 'قبل']);
    $record->projects()->attach($project);
    $settings = ['rules' => [['name' => 'عنوان', 'event' => 'updated', 'project' => $project->uuid,
        'field' => 'title', 'operator' => 'changed', 'action' => 'set_title', 'value' => 'بعد']]];
    $manager->activate('automation', PluginScope::Team, $project->team_id, $settings, ['records.read', 'records.update']);
    $changes = ['title' => ['old' => null, 'new' => 'قبل']];
    $events = [];
    app(PluginHooks::class)->register('record.updated', function (array $context) use (&$events): void {
        $events[] = $context['actor']->id;
    });

    DB::beginTransaction();
    $record->logHistory('updated', $changes, $owner);
    DB::rollBack();
    $record->logHistory('updated', $changes, $member);
    $manager->activate('automation', PluginScope::Team, $project->team_id, $settings, ['records.read']);
    $record->logHistory('updated', $changes, $owner);

    expect($events)->toBe([$member->id, $owner->id]);
    expect($record->fresh()->title)->toBe('قبل');
    $manager->activate('automation', PluginScope::Team, $project->team_id, $settings, ['records.read', 'records.update']);
    $record->logHistory('updated', $changes, $owner);
    expect($record->fresh()->title)->toBe('بعد');
});

it('sends notifications only through enabled plugins and only to an authorized record creator', function () {
    [$owner, $project, $manager] = workflowWorkspace();
    $creator = User::factory()->create();
    $project->team->members()->attach($creator, ['role' => 'member']);
    $record = Record::factory()->create(['created_by' => $creator->id]);
    $record->projects()->attach($project);
    $manager->activate('automation', PluginScope::Team, $project->team_id, ['rules' => [[
        'name' => 'خبر', 'project' => $project->uuid, 'event' => 'updated', 'action' => 'notify_creator', 'value' => 'ویرایش شد',
    ]]], ['records.read', 'notifications.send']);

    $record->logHistory('updated', [], $owner);
    $manager->activate('notifications', PluginScope::Team, $project->team_id, [], ['notifications.send']);
    $record->logHistory('updated', [], $owner);
    $project->team->members()->detach($creator);
    $record->logHistory('updated', [], $owner);

    $this->assertDatabaseCount('notifications', 1);
    $this->assertDatabaseHas('notifications', ['notifiable_id' => $creator->id, 'record_id' => $record->id, 'project_id' => $project->id]);
});

it('builds filtered charts from active core values and shares saved reports only with authorized viewers', function () {
    [$owner, $project, $manager] = workflowWorkspace();
    $this->actingAs($owner);
    $activation = $manager->activate('reports', PluginScope::Team, $project->team_id, [], ['records.read', 'reports.manage']);
    foreach ([[4, true], [6, true], [80, false], [2, true]] as [$amount, $active]) {
        $record = Record::factory()->create();
        $record->projects()->attach($project, ['is_active' => $active]);
        $record->syncValues(['category' => '<آبی>', 'amount' => $amount]);
        app(PluginRecordData::class)->set($record, 'connector', 'amount', 900);
    }

    $this->get(route('reports.dashboard', ['current_team' => $project->team, 'project' => $project->uuid]))->assertSee('گزارش‌ساز');
    $page = Livewire::test(ReportDashboard::class)->set('form.project', $project->uuid)
        ->set('form.name', 'تجمیع خصوصی')->set('form.group', 'category')->set('form.aggregate', 'avg')
        ->set('form.metric', 'amount')->set('form.filter', 'amount')->set('form.operator', 'gt')->set('form.expected', '2')
        ->set('form.chart', 'column')->call('save')->assertHasNoErrors()
        ->assertSet('preview.total', 2)->assertSet('preview.groups.0.value', 5.0)->assertSeeHtml('data-chart="column"')->assertSee('<آبی>');
    $saved = $activation->fresh()->settings['saved'];
    expect($saved)->toHaveCount(1);
    expect(app(PluginHooks::class)->render('dashboard.sections', ['team' => $project->team]))->toContain('تجمیع خصوصی');
    expect(app(PluginHooks::class)->render('dashboard.sections', ['team' => null]))->toContain(route('reports.dashboard', ['current_team' => $project->team]));
    $page->call('open', $saved[0]['id'])->set('form.aggregate', 'sum')->call('save')->assertSet('preview.groups.0.value', 10.0);

    $viewer = User::factory()->create();
    $project->team->members()->attach($viewer, ['role' => 'member', 'project_access' => ['default' => []]]);
    $viewer->switchTeam($project->team);
    $this->actingAs($viewer);
    Livewire::test(ReportDashboard::class)->assertDontSee('تجمیع خصوصی')->call('open', $saved[0]['id'])->assertNotFound();
    expect(app(PluginHooks::class)->render('dashboard.sections', ['team' => $project->team]))->not->toContain('تجمیع خصوصی');
    $this->actingAs($owner);
    Livewire::test(ReportDashboard::class)->call('delete', $saved[0]['id']);
    expect($activation->fresh()->settings['saved'])->toBe([]);
});

it('denies foreign projects, missing report grants and management after a permission change', function () {
    [$owner, $project, $manager] = workflowWorkspace();
    $this->actingAs($owner);
    $foreign = Project::factory()->create();
    $route = route('reports.dashboard', ['current_team' => $project->team]);
    $this->get($route)->assertForbidden();
    $activation = $manager->activate('reports', PluginScope::Team, $project->team_id, [], ['records.read', 'reports.manage']);
    $this->get($route.'?project='.$foreign->uuid)->assertNotFound();
    Livewire::test(ReportDashboard::class)->set('form.project', $foreign->uuid)->call('save')->assertNotFound();
    $page = Livewire::test(ReportDashboard::class)->set('form.project', $project->uuid);
    $activation->update(['permissions' => ['records.read']]);
    $page->call('save')->assertForbidden();
    expect($activation->fresh()->settings['saved'])->toBe([]);
});
