<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\WriteRecordRequest;
use App\Http\Resources\Api\V1\RecordResource;
use App\Models\Project;
use App\Models\Record;
use App\Services\RecordFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Plugins\Framework\FrameworkService;

class RecordController extends Controller
{
    public function __construct(private RecordFields $fields) {}

    public function index(Request $request, Project $project): AnonymousResourceCollection
    {
        $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return RecordResource::collection($project->activeRecords()->with('values')->orderByDesc('records.id')
            ->paginate($request->integer('per_page', 25))->appends($request->only('per_page')));
    }

    public function show(Project $project, Record $record): RecordResource
    {
        return new RecordResource($record->load('values'));
    }

    public function store(WriteRecordRequest $request, Project $project): JsonResponse
    {
        $record = DB::transaction(function () use ($request, $project): Record {
            $record = Record::create($request->safe()->only(['title', 'note']) + ['created_by' => $request->user()->id]);
            $record->projects()->attach($project, ['added_by' => $request->user()->id]);
            $this->writeRows($request, $project, $record);
            $record->completeInitialHistory();

            return $record;
        });

        return (new RecordResource($record->fresh('values')))->response()->setStatusCode(201);
    }

    public function update(WriteRecordRequest $request, Project $project, Record $record): RecordResource
    {
        $updated = DB::transaction(function () use ($request, $project, $record): Record {
            $record = Record::query()->lockForUpdate()->findOrFail($record->id);
            Gate::authorize('updateRecord', [$project, $record]);
            $before = $record->historySnapshot();
            $record->fill($request->safe()->only(['title', 'note']));
            $record->touch();
            $this->writeRows($request, $project, $record);
            $record->logChanges($before);

            return $record;
        });

        return new RecordResource($updated->fresh('values'));
    }

    public function destroy(Project $project, Record $record): Response
    {
        DB::transaction(function () use ($project, $record): void {
            $record = Record::query()->lockForUpdate()->findOrFail($record->id);
            Gate::authorize('deleteRecord', [$project, $record]);
            $record->logHistory('deleted');
            $record->delete();
        });

        return response()->noContent();
    }

    private function writeRows(WriteRecordRequest $request, Project $project, Record $record): void
    {
        if (! $request->has('rows')) {
            return;
        }
        if (app(FrameworkService::class)->hasAppliedTemplate($record)) {
            throw ValidationException::withMessages(['rows' => 'فیلدهای این رکورد باید از طریق چهارچوب آن ویرایش شوند.']);
        }

        $input = $request->validated('rows');
        $rows = $this->fields->validateRows($project, $input, $record);
        $kept = array_column($input, 'id');
        foreach ($rows as $index => $row) {
            $parent = $row['node']?->parent_id;
            if (($parent && ! in_array($parent, $kept)) || (isset($input[$index]['parent_id']) && $input[$index]['parent_id'] != $parent)) {
                throw ValidationException::withMessages(["rows.$index.parent_id" => 'والد اصلی این فیلد باید حفظ شود.']);
            }
        }
        $stored = [];
        $this->fields->persist($record, $rows, [], $stored);
    }
}
