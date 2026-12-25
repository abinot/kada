<?php

use App\Core\Plugins\PluginHooks;
use App\Core\Plugins\PluginManager;
use App\Enums\PluginScope;
use App\Models\Plugin;
use App\Models\PluginActivation;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Modules\Plugins\Livewire\PluginManagerPanel;
use Plugins\Framework\FrameworkService;
use Plugins\Framework\Livewire\TemplateManager;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->user->update(['current_team_id' => $this->team->id]);
    $this->user->refresh();
    $this->actingAs($this->user);
});

it('renders the plugin management page for team admins and shows installed plugins and modules', function () {
    $this->get(route('plugins.manager', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('مدیریت افزونه‌ها')
        ->assertSee('چهارچوب')
        ->assertSee('یادآور')
        ->assertSee('قابل غیرفعال‌سازی نیست');

    $this->get(route('khoneh', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('مدیریت افزونه‌ها');
});

it('applies validated workspace defaults to new frameworks without re-enabling a disabled plugin', function () {
    $panel = Livewire::test(PluginManagerPanel::class)
        ->call('openSettings', 'framework')->assertSee('حالت پیش‌فرض چهارچوب جدید')
        ->set('settings.default_mode', 'strict')->set('settings.days_before', '3')
        ->set('settings.interval_days', 0)->call('saveSettings')->assertHasErrors('settings.interval_days')
        ->set('settings.interval_days', '2')->call('saveSettings')->assertHasNoErrors();

    Livewire::test(TemplateManager::class)->assertSet('mode', 'strict')
        ->assertSet('reminderDaysBefore', 3)->assertSet('reminderIntervalDays', 2)
        ->call('addReminder')->assertSet('additionalReminders.0.interval_days', 2);

    $panel->call('toggleActivation', 'framework');
    Livewire::test(TemplateManager::class)->assertSet('templates', [])->assertSee('فعال نیست');
    expect(app(PluginManager::class)->isEnabledFor('framework', PluginScope::Team, $this->team->id))->toBeFalse();
});

it('shows official mandatory badges, Persian permission labels and saves advanced settings JSON', function () {
    $component = Livewire::test(PluginManagerPanel::class)
        ->assertSee('رسمی')
        ->assertSee('الزامی')
        ->assertSee('خواندن چهارچوب‌ها')
        ->assertSee('اعمال چهارچوب')
        ->assertSee('مدیریت یادآورها')
        ->call('openSettings', 'framework')
        ->assertSet('editingSettingsSlug', 'framework')
        ->assertSet('settingsJson', '{}')
        ->assertSee('data-test="plugin-advanced-settings"', false)
        ->set('settingsJson', '{"default_mode":"strict"}')
        ->call('saveSettings')
        ->assertSet('editingSettingsSlug', null)
        ->assertSet('settingsError', '');

    $framework = Plugin::query()->where('slug', 'framework')->sole();
    $activation = PluginActivation::query()
        ->where('plugin_id', $framework->id)
        ->where('scope_key', PluginScope::Team->scopeKey($this->team->id))
        ->sole();

    expect($activation->enabled)->toBeTrue()
        ->and($activation->settings)->toBe(['default_mode' => 'strict']);

    $component->call('openSettings', 'framework')
        ->set('settingsJson', '{invalid json')
        ->call('saveSettings')
        ->assertSet('settingsError', 'تنظیمات باید JSON معتبر باشد.')
        ->assertSet('editingSettingsSlug', 'framework');

    $component->set('settingsJson', '[1,2]')
        ->call('saveSettings')
        ->assertSet('settingsError', 'تنظیمات باید یک شیء JSON باشد.')
        ->assertSet('editingSettingsSlug', 'framework');
});

it('renders plugin hook outputs inside core record table pages', function () {
    $project = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه هوک',
    ]);

    $record = Record::create(['title' => 'رکورد هوک']);
    $record->projects()->attach($project->id);

    app(PluginHooks::class)->add(
        'records.table.footer',
        fn (array $context): string => '<span data-test="plugin-hook-footer">'.$context['project']->name.'</span>',
        5,
    );

    expect(app(PluginHooks::class)->has('records.table.footer'))->toBeTrue();

    $this->get(route('projects.records.index', [
        'current_team' => $this->team,
        'project' => $project,
    ]))
        ->assertOk()
        ->assertSeeHtml('data-test="plugin-hook-footer"')
        ->assertSee('پروژه هوک');
});

it('renders plugin hooks on the create, show and framework form pages', function () {
    $hooks = app(PluginHooks::class);
    $hooks->add('records.create.form', fn (array $context): string => '<span data-test="hook-create-form">'.$context['project']->name.'</span>', 10);
    $hooks->add('records.show.sections', fn (array $context): string => '<span data-test="hook-show-section">'.$context['record']->title.'</span>', 10);
    $hooks->add('forms.framework.record.extra', fn (array $context): string => '<span data-test="hook-framework-form">'.$context['project']->name.'</span>', 10);

    $project = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه هوک‌ها',
    ]);
    $record = Record::create(['title' => 'رکورد هوک']);
    $record->projects()->attach($project->id);

    $this->get(route('projects.records.create', [
        'current_team' => $this->team,
        'project' => $project,
    ]))
        ->assertOk()
        ->assertSeeHtml('data-test="hook-create-form"')
        ->assertSee('پروژه هوک‌ها');

    $this->get(route('projects.records.show', [
        'current_team' => $this->team,
        'project' => $project,
        'record' => $record,
    ]))
        ->assertOk()
        ->assertSeeHtml('data-test="hook-show-section"')
        ->assertSee('رکورد هوک');

    $manager = app(PluginManager::class);
    $manager->sync();
    $manager->activate(
        'framework',
        PluginScope::Team,
        $this->team->id,
        [],
        ['frameworks.read', 'frameworks.write', 'frameworks.apply'],
    );
    app(FrameworkService::class)->createTemplate([
        'name' => 'قالب هوک',
        'fields' => [
            ['key' => 'name', 'label' => 'نام', 'type' => 'string'],
        ],
    ], PluginScope::Team, $this->team->id);

    $this->get(route('framework.records.create', [
        'current_team' => $this->team,
        'project' => $project,
    ]))
        ->assertOk()
        ->assertSeeHtml('data-test="hook-framework-form"')
        ->assertSee('پروژه هوک‌ها');
});

it('renders the dashboard hook on the dashboard view', function () {
    $hooks = app(PluginHooks::class);
    $hooks->add('dashboard.sections', fn (array $context): string => '<span data-test="hook-dashboard-section">dashboard hook</span>', 10);

    expect(view('khoneh', ['team' => null])->render())
        ->toContain('data-test="hook-dashboard-section"');
});

it('runs plugin hooks by priority and skips failing callbacks', function () {
    $hooks = app(PluginHooks::class);
    $hooks->add('records.table.footer', fn (): string => 'later', 20);
    $hooks->add('records.table.footer', fn (): string => throw new RuntimeException('broken hook'), 1);
    $hooks->add('records.table.footer', fn (): string => 'first', 5);
    $hooks->add('records.table.footer', fn (): string => 'same-priority-later', 10);

    expect($hooks->run('records.table.footer'))->toBe(['first', 'same-priority-later', 'later']);
});

it('blocks non-admin team members from plugin management', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member->id, ['role' => 'member']);
    $member->update(['current_team_id' => $this->team->id]);
    $member->refresh();

    $this->actingAs($member);

    $this->get(route('plugins.manager', ['current_team' => $this->team]))
        ->assertForbidden();
});

it('keeps advanced settings when toggling permissions and reactivating a plugin', function () {
    $component = Livewire::test(PluginManagerPanel::class)
        ->call('toggleActivation', 'framework')
        ->call('openSettings', 'framework')
        ->set('settingsJson', '{"default_mode":"loose","feature_flag":true}')
        ->call('saveSettings')
        ->assertSet('settingsError', '');

    $framework = Plugin::query()->where('slug', 'framework')->sole();
    $activationFor = fn () => PluginActivation::query()
        ->where('plugin_id', $framework->id)
        ->where('scope_key', PluginScope::Team->scopeKey($this->team->id))
        ->sole();

    expect($activationFor()->settings)->toBe(['default_mode' => 'loose', 'feature_flag' => true]);

    $component->call('togglePermission', 'framework', 'frameworks.write');

    expect($activationFor()->permissions)->not->toContain('frameworks.write')
        ->and($activationFor()->settings)->toBe(['default_mode' => 'loose', 'feature_flag' => true]);

    $component->call('toggleActivation', 'framework');
    expect($activationFor()->enabled)->toBeFalse();

    $component->call('toggleActivation', 'framework');

    expect($activationFor()->enabled)->toBeTrue()
        ->and($activationFor()->settings)->toBe(['default_mode' => 'loose', 'feature_flag' => true])
        ->and($activationFor()->permissions)->not->toContain('frameworks.write');
});

it('activates toggles permissions deactivates and reactivates team plugins while protecting modules', function () {
    $component = Livewire::test(PluginManagerPanel::class);

    $framework = Plugin::query()->where('slug', 'framework')->sole();
    $manifestPermissions = $framework->manifest['permissions'];

    $component->call('toggleActivation', 'framework');

    $manager = app(PluginManager::class);
    $activation = PluginActivation::query()
        ->where('plugin_id', $framework->id)
        ->where('scope_key', PluginScope::Team->scopeKey($this->team->id))
        ->sole();

    expect($activation->enabled)->toBeTrue()
        ->and($activation->permissions)->toEqualCanonicalizing($manifestPermissions)
        ->and($manager->allows('framework', 'frameworks.write', PluginScope::Team, $this->team->id))->toBeTrue();

    $component->call('togglePermission', 'framework', 'frameworks.write');

    expect($manager->allows('framework', 'frameworks.write', PluginScope::Team, $this->team->id))->toBeFalse()
        ->and($manager->allows('framework', 'frameworks.read', PluginScope::Team, $this->team->id))->toBeTrue();

    $component->call('toggleActivation', 'framework');

    expect($activation->fresh()->enabled)->toBeFalse()
        ->and($manager->allows('framework', 'frameworks.read', PluginScope::Team, $this->team->id))->toBeFalse();

    $component->call('toggleActivation', 'framework');

    $reactivated = $activation->fresh();

    expect($reactivated->enabled)->toBeTrue()
        ->and($reactivated->permissions)->not->toContain('frameworks.write')
        ->and($reactivated->permissions)->toContain('frameworks.read')
        ->and($manager->allows('framework', 'frameworks.read', PluginScope::Team, $this->team->id))->toBeTrue();

    $theme = Plugin::query()->where('slug', 'theme')->sole();

    $component->call('toggleActivation', 'theme');

    expect(PluginActivation::query()->where('plugin_id', $theme->id)->count())->toBe(0);

    $component->call('togglePermission', 'reminder', 'reminders.write');

    expect(PluginActivation::query()
        ->where('plugin_id', Plugin::query()->where('slug', 'reminder')->value('id'))
        ->count())->toBe(0);
});
