<?php

namespace App\Http\Controllers;

use App\Models\ImportBatch;
use App\Models\Project;
use App\Models\Record;
use App\Models\Team;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RecordDownloadController extends Controller
{
    public function attachment(Request $request, Team $current_team, Project $project, Record $record, int $value): StreamedResponse
    {
        abort_unless($project->team_id === $current_team->id, 404);
        abort_unless($request->user()->can('view', $project), 403);
        abort_unless($project->activeRecords()->whereKey($record->id)->exists(), 404);
        $node = $record->values()->whereKey($value)->where('value_type', 'attachment')->whereNotNull('attachment_token')->firstOrFail();

        return $this->download($node->attachmentPath($record), $node->value_string);
    }

    public function export(Request $request, Team $current_team, Project $project, ImportBatch $batch): StreamedResponse
    {
        abort_unless($project->team_id === $current_team->id && $project->id === $batch->project_id
            && $batch->team_id === $current_team->id && $batch->user_id === $request->user()->id, 404);
        abort_unless($request->user()->can('view', $project), 403);
        abort_unless($batch->isDownloadable(), 404);

        return $this->download($batch->privatePath(), $batch->original_filename);
    }

    private function download(string $path, string $name): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path), 404);

        return $disk->download($path, $name, [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
