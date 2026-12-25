<?php

use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use App\Models\User;
use App\Services\RecordExporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

uses(RefreshDatabase::class);

function exportArchiveContents(BinaryFileResponse $response): array
{
    $path = $response->getFile()->getPathname();
    $zip = new ZipArchive;
    $opened = $zip->open($path);
    expect($opened)->toBeTrue();

    $entries = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $entries[$name] = $zip->getFromIndex($i);
    }

    $zip->close();

    return [$entries, $path];
}

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->user->update(['current_team_id' => $this->team->id]);
    $this->user->refresh();
    $this->actingAs($this->user);

    $this->project = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه خروجی',
    ]);

    $this->record = Record::create([
        'title' => 'رکورد فارسی',
        'note' => 'یادداشت تست',
    ]);
    $this->record->projects()->attach($this->project->id);
    $this->record->syncValues([
        'name' => 'علی',
        'count' => 3,
    ]);
});

it('exports a valid xlsx workbook for a project with Persian values', function () {
    $path = null;

    try {
        $response = app(RecordExporter::class)->exportProject($this->project, [], 'xlsx');

        expect($response)->toBeInstanceOf(BinaryFileResponse::class)
            ->and($response->headers->get('Content-Type'))->toContain('spreadsheetml.sheet')
            ->and($response->getFile()->getFilename())->toEndWith('.xlsx');

        [$entries, $path] = exportArchiveContents($response);

        expect($entries)->toHaveKeys([
            '[Content_Types].xml',
            '_rels/.rels',
            'xl/workbook.xml',
            'xl/_rels/workbook.xml.rels',
            'xl/styles.xml',
            'xl/worksheets/sheet1.xml',
        ])
            ->and($entries['xl/workbook.xml'])->toContain('رکوردها')
            ->and($entries['xl/worksheets/sheet1.xml'])->toContain('رکورد فارسی')
            ->and($entries['xl/worksheets/sheet1.xml'])->toContain('علی')
            ->and($entries['xl/worksheets/sheet1.xml'])->toContain('data.name');
    } finally {
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }
});

it('exports a multi-format zip bundle with json ndjson csv and xlsx', function () {
    $path = null;

    try {
        $response = app(RecordExporter::class)->exportProject($this->project, [], 'zip');

        expect($response)->toBeInstanceOf(BinaryFileResponse::class)
            ->and($response->headers->get('Content-Type'))->toContain('application/zip')
            ->and($response->getFile()->getFilename())->toEndWith('.zip');

        [$entries, $path] = exportArchiveContents($response);

        expect($entries)->toHaveKeys(['data.json', 'data.ndjson', 'data.csv', 'data.xlsx']);

        $decoded = json_decode($entries['data.json'], true, 512, JSON_THROW_ON_ERROR);

        expect($decoded)->toHaveCount(1)
            ->and($decoded[0]['title'])->toBe('رکورد فارسی')
            ->and($decoded[0]['data']['name'])->toBe('علی')
            ->and($entries['data.ndjson'])->toContain('رکورد فارسی')
            ->and($entries['data.csv'])->toContain('علی')
            ->and($entries['data.csv'])->toStartWith("\xEF\xBB\xBF");

        $xlsxPath = tempnam(sys_get_temp_dir(), 'xlsx_test_');
        file_put_contents($xlsxPath, $entries['data.xlsx']);
        [$xlsxEntries] = exportArchiveContentsFromPath($xlsxPath);
        @unlink($xlsxPath);

        expect($xlsxEntries)->toHaveKey('xl/worksheets/sheet1.xml')
            ->and($xlsxEntries['xl/worksheets/sheet1.xml'])->toContain('رکورد فارسی');
    } finally {
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }
});

it('exports workspace xlsx and zip with one sheet per project', function () {
    $second = Project::create([
        'team_id' => $this->team->id,
        'name' => 'پروژه دوم',
    ]);

    $secondRecord = Record::create(['title' => 'رکورد دوم']);
    $secondRecord->projects()->attach($second->id);
    $secondRecord->syncValues(['name' => 'حسن']);

    $xlsxPath = null;
    $zipPath = null;

    try {
        $xlsx = app(RecordExporter::class)->exportTeam($this->team, [], 'xlsx');
        [$xlsxEntries, $xlsxPath] = exportArchiveContents($xlsx);

        expect($xlsxEntries['xl/workbook.xml'])->toContain('پروژه خروجی')
            ->and($xlsxEntries['xl/workbook.xml'])->toContain('پروژه دوم')
            ->and($xlsxEntries)->toHaveKey('xl/worksheets/sheet2.xml')
            ->and($xlsxEntries['xl/worksheets/sheet2.xml'])->toContain('حسن');

        $zip = app(RecordExporter::class)->exportTeam($this->team, [], 'zip');
        [$zipEntries, $zipPath] = exportArchiveContents($zip);

        expect($zipEntries)->toHaveKeys(['workspace.json', 'workspace.ndjson', 'workspace.xlsx']);

        $workspace = json_decode($zipEntries['workspace.json'], true, 512, JSON_THROW_ON_ERROR);

        expect($workspace['_meta']['projects_count'])->toBe(2)
            ->and($workspace['_meta']['total_records'])->toBe(2)
            ->and($zipEntries['workspace.ndjson'])->toContain('رکورد دوم');
    } finally {
        foreach ([$xlsxPath, $zipPath] as $temp) {
            if ($temp && is_file($temp)) {
                @unlink($temp);
            }
        }
    }
});

it('supports exporting only selected columns and records as xlsx', function () {
    $selection = $this->project->records()->with('values')->get();
    $path = null;

    try {
        $response = app(RecordExporter::class)->exportSelection($selection, ['name'], 'xlsx');
        [$entries, $path] = exportArchiveContents($response);
        $sheet = $entries['xl/worksheets/sheet1.xml'];

        expect($sheet)->toContain('data.name')
            ->and($sheet)->toContain('علی')
            ->and($sheet)->not->toContain('data.count');
    } finally {
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }
});

it('shows Excel and ZIP options in the record export modals', function () {
    Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->assertSee('Excel (XLSX)')
        ->assertSee('ZIP چندفرمتی');
});

function exportArchiveContentsFromPath(string $path): array
{
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();

    $entries = [];

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $entries[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }

    $zip->close();

    return [$entries];
}

it('builds a custom bundle with only the selected formats and README', function () {
    $path = null;

    try {
        $response = app(RecordExporter::class)->exportBundle(
            $this->project->records()->with('values')->get(),
            [],
            ['json', 'sqlite', 'xlsx', 'bogus'],
            'custom',
        );
        [$entries, $path] = exportArchiveContents($response);

        expect($entries)->toHaveKeys(['data.json', 'data.sqlite', 'data.xlsx', 'README.txt'])
            ->and(substr($entries['data.sqlite'], 0, 15))->toBe('SQLite format 3')
            ->and($entries)->not->toHaveKeys(['data.csv', 'data.ndjson'])
            ->and($entries['README.txt'])->toContain('JSON')
            ->and($entries['README.txt'])->toContain('XLSX')
            ->and($entries['README.txt'])->not->toContain('NDJSON');

        $xlsxPath = tempnam(sys_get_temp_dir(), 'xlsx_test_');
        file_put_contents($xlsxPath, $entries['data.xlsx']);
        [$xlsxEntries] = exportArchiveContentsFromPath($xlsxPath);
        @unlink($xlsxPath);

        expect($xlsxEntries['xl/worksheets/sheet1.xml'])->toContain('رکورد فارسی');
    } finally {
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }
});

it('rejects a custom bundle with no supported formats', function () {
    expect(fn () => app(RecordExporter::class)->exportBundle(
        $this->project->records()->with('values')->get(),
        [],
        ['unknown'],
    ))->toThrow(InvalidArgumentException::class);
});

it('exposes custom ZIP bundle controls and blocks empty selection in Livewire', function () {
    $component = Livewire::test('pages::projects.records.index', ['project' => $this->project])
        ->assertSee('بسته ZIP سفارشی')
        ->assertSeeHtml('wire:click="exportProjectBundle"');

    $component->set('exportFormats', [])
        ->call('exportProjectBundle')
        ->assertHasNoErrors();

    $component->set('exportFormats', ['json', 'csv']);
    $response = $component->instance()->exportProjectBundle();
    $path = null;

    try {
        [$entries, $path] = exportArchiveContents($response);

        expect($entries)->toHaveKeys(['data.json', 'data.csv', 'README.txt'])
            ->and($entries)->not->toHaveKey('data.xlsx');
    } finally {
        if ($path && is_file($path)) {
            @unlink($path);
        }
    }
});
