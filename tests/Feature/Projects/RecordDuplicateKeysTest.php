<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->user->update(['current_team_id' => $this->team->id]);
    $this->user->refresh();
    $this->actingAs($this->user);

    $this->project = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه کلید تکراری',
    ]);
});

it('warns about duplicate keys and keeps all values after confirmation', function () {
    $component = Livewire::test('pages::projects.records.create', ['project' => $this->project])
        ->set('title', 'رکورد تکراری')
        ->set('rows', [
            ['key' => 'name', 'value' => 'علی', 'type' => 'string'],
            ['key' => 'name', 'value' => 'رضا', 'type' => 'string'],
            ['key' => 'count', 'value' => '2', 'type' => 'integer'],
            ['key' => 'count', 'value' => '5', 'type' => 'integer'],
        ])
        ->call('save')
        ->assertSet('showDuplicateModal', true)
        ->assertSee('چند فیلد با کلید تکراری داری');

    expect(Record::query()->count())->toBe(0)
        ->and($component->get('duplicateWarnings')['duplicate_keys'])->toEqualCanonicalizing(['name', 'count']);

    $component->call('confirmDuplicateSave', 'keep_both')
        ->assertSet('showPostSaveModal', true)
        ->assertSet('showDuplicateModal', false);

    $record = Record::query()->sole();

    expect($record->rootValues()->where('key', 'name')->pluck('value_string')->all())
        ->toEqualCanonicalizing(['علی', 'رضا'])
        ->and($record->rootValues()->where('key', 'count')->pluck('value_number')->map(fn ($v) => (int) $v)->all())
        ->toEqualCanonicalizing([2, 5]);
});

it('detects fully identical rows and can keep only one of them', function () {
    $component = Livewire::test('pages::projects.records.create', ['project' => $this->project])
        ->set('rows', [
            ['key' => 'phone', 'value' => '0912', 'type' => 'string'],
            ['key' => 'phone', 'value' => '0912', 'type' => 'string'],
        ])
        ->call('save')
        ->assertSet('showDuplicateModal', true)
        ->assertSee('کلید و مقدار کاملاً یکسان');

    expect($component->get('duplicateWarnings')['exact_duplicates'])->toBe(['phone']);

    $component->call('confirmDuplicateSave', 'keep_one')
        ->assertSet('showPostSaveModal', true)
        ->assertSet('showDuplicateModal', false);

    $record = Record::query()->sole();

    expect($record->rootValues()->where('key', 'phone')->count())->toBe(1)
        ->and($record->getValue('phone'))->toBe('0912');
});

it('displays every duplicate occurrence as its own identified column with a short hash', function () {
    $record = Record::create(['title' => 'رکورد چندمقداری']);
    $record->projects()->attach($this->project->id);
    $record->syncRows([
        ['key' => 'name', 'value' => 'علی', 'type' => 'string'],
        ['key' => 'tag', 'value' => 'اول', 'type' => 'string'],
        ['key' => 'tag', 'value' => 'دوم', 'type' => 'string'],
    ]);

    $tagColumns = collect($this->project->columnDefinitions())
        ->where('key', 'tag')
        ->values();

    expect($tagColumns)->toHaveCount(2)
        ->and($tagColumns->pluck('occurrence')->all())->toBe([0, 1])
        ->and($tagColumns->pluck('short')->unique())->toHaveCount(2);

    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->assertSee('data-test="records-table"', false)
        ->assertSee($tagColumns[0]['short'])
        ->assertSee($tagColumns[1]['short'])
        ->assertSee('اول')
        ->assertSee('دوم');
});

it('paginates records in pages and infinite scroll modes', function () {
    foreach (range(1, 12) as $index) {
        $record = Record::create(['title' => "رکورد {$index}"]);
        $record->projects()->attach($this->project->id);
    }

    $component = Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->set('perPage', 5)
        ->assertSet('paginationMode', 'pages')
        ->assertSee('data-test="records-pagination"', false);

    expect($component->instance()->records->count())->toBe(5)
        ->and($component->instance()->records->total())->toBe(12);

    $component->call('gotoPage', 2, 'page');

    expect($component->instance()->records->currentPage())->toBe(2)
        ->and($component->instance()->records->count())->toBe(5);

    $component->set('paginationMode', 'infinite')
        ->assertDontSee('data-test="records-pagination"', false);

    expect($component->instance()->records->currentPage())->toBe(1)
        ->and($component->instance()->records->count())->toBe(5)
        ->and($component->instance()->hasMoreRecords)->toBeTrue()
        ->and($component->instance()->records->total())->toBe(12);

    $component->call('loadMore')
        ->assertSee('بارگذاری ادامه (2 رکورد دیگر)');

    expect($component->instance()->records->count())->toBe(10)
        ->and($component->instance()->hasMoreRecords)->toBeTrue();

    $component->call('loadMore')
        ->assertSee('همه‌ی رکوردها نمایش داده شد.');

    expect($component->instance()->records->count())->toBe(12)
        ->and($component->instance()->hasMoreRecords)->toBeFalse();
});

it('normalizes legacy selected keys to every duplicate column and sorts by a specific occurrence', function () {
    $first = Record::create(['title' => 'رکورد اول']);
    $first->projects()->attach($this->project->id);
    $first->syncRows([
        ['key' => 'tag', 'value' => 'same', 'type' => 'string'],
        ['key' => 'tag', 'value' => 'z', 'type' => 'string'],
    ]);

    $second = Record::create(['title' => 'رکورد دوم']);
    $second->projects()->attach($this->project->id);
    $second->syncRows([
        ['key' => 'tag', 'value' => 'same', 'type' => 'string'],
        ['key' => 'tag', 'value' => 'a', 'type' => 'string'],
    ]);

    $tagColumns = collect($this->project->columnDefinitions())
        ->where('key', 'tag')
        ->values();

    expect($tagColumns)->toHaveCount(2)
        ->and($tagColumns->pluck('occurrence')->all())->toBe([0, 1]);

    $component = Livewire::test('pages::projects.records.index', [
        'project' => $this->project,
        'selectedColumns' => ['tag'],
    ])->assertSet('selectedColumns', [$tagColumns[0]['id'], $tagColumns[1]['id']]);

    $component->call('toggleColumn', $tagColumns[0]['id']);

    expect($component->get('selectedColumns'))->toBe([$tagColumns[1]['id']]);

    $component->set('sortBy', $tagColumns[1]['id'])
        ->set('sortDir', 'asc');

    expect($component->instance()->records->pluck('id')->all())
        ->toBe([$second->id, $first->id]);
});

it('loads legacy projects with one thousand records and duplicate keys without data loss', function () {
    $now = now();
    $records = [];
    $uuids = [];

    foreach (range(1, 1000) as $index) {
        $uuid = (string) Str::uuid();
        $uuids[] = $uuid;
        $records[] = [
            'uuid' => $uuid,
            'title' => "رکورد {$index}",
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($records, 200) as $chunk) {
        DB::table('records')->insert($chunk);
    }

    $recordIds = DB::table('records')
        ->whereIn('uuid', $uuids)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    $pivots = [];
    $values = [];

    foreach ($recordIds as $index => $recordId) {
        $pivots[] = [
            'project_id' => $this->project->id,
            'record_id' => $recordId,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $values[] = [
            'record_id' => $recordId,
            'parent_id' => null,
            'key' => 'name',
            'value_type' => 'string',
            'value_string' => 'name-'.($index + 1),
            'sort_order' => 0,
            'kind' => 'field',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $values[] = [
            'record_id' => $recordId,
            'parent_id' => null,
            'key' => 'tag',
            'value_type' => 'string',
            'value_string' => 'first-'.($index + 1),
            'sort_order' => 1,
            'kind' => 'field',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $values[] = [
            'record_id' => $recordId,
            'parent_id' => null,
            'key' => 'tag',
            'value_type' => 'string',
            'value_string' => 'second-'.($index + 1),
            'sort_order' => 2,
            'kind' => 'field',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    foreach (array_chunk($pivots, 200) as $chunk) {
        DB::table('project_record')->insert($chunk);
    }

    foreach (array_chunk($values, 200) as $chunk) {
        DB::table('record_values')->insert($chunk);
    }

    $columns = collect($this->project->columnDefinitions());
    $tagColumns = $columns->where('key', 'tag')->values();

    expect($columns->firstWhere('key', 'name')['count'])->toBe(1000)
        ->and($tagColumns)->toHaveCount(2)
        ->and($tagColumns->pluck('occurrence')->all())->toBe([0, 1])
        ->and($tagColumns->pluck('count')->all())->toBe([1000, 1000]);

    $component = Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->set('perPage', 25)
        ->assertSee('first-1')
        ->assertSee('second-1');

    expect($component->instance()->records->total())->toBe(1000)
        ->and($component->instance()->records->count())->toBe(25);

    $component->set('paginationMode', 'infinite')
        ->call('loadMore');

    expect($component->instance()->records->count())->toBe(50)
        ->and($component->instance()->records->total())->toBe(1000)
        ->and($component->instance()->hasMoreRecords)->toBeTrue();
});

it('loads and keeps duplicate keys when editing a record', function () {
    $record = Record::create(['title' => 'رکورد ویرایش']);
    $record->projects()->attach($this->project->id);
    $record->syncRows([
        ['key' => 'tag', 'value' => 'اول', 'type' => 'string'],
        ['key' => 'tag', 'value' => 'دوم', 'type' => 'string'],
    ]);

    $component = Livewire::test('pages::projects.records.edit', [
        'project' => $this->project,
        'record' => $record,
    ]);

    expect(collect($component->get('rows'))->where('key', 'tag')->count())->toBe(2);

    $component->set('rows', [
        ['key' => 'tag', 'value' => 'اول', 'type' => 'string'],
        ['key' => 'tag', 'value' => 'دوم', 'type' => 'string'],
        ['key' => 'tag', 'value' => 'سوم', 'type' => 'string'],
    ])->call('save')
        ->assertSet('showDuplicateModal', true);

    $component->call('confirmDuplicateSave', 'keep_both')
        ->assertRedirect(route('projects.records.show', [
            'current_team' => $this->team,
            'project' => $this->project,
            'record' => $record->uuid,
        ]));

    expect($record->fresh()->rootValues()->where('key', 'tag')->pluck('value_string')->all())
        ->toEqualCanonicalizing(['اول', 'دوم', 'سوم']);
});
