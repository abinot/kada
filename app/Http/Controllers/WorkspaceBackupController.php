<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Services\Backups\WorkspaceArchive;
use App\Services\Backups\WorkspaceBackups;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkspaceBackupController extends Controller
{
    public function __construct(private readonly WorkspaceBackups $backups) {}

    public function index(Request $request, Team $currentTeam): Response
    {
        $owner = $request->user()->ownsTeam($currentTeam);
        $operations = $owner ? $this->backups->available($currentTeam, $request->user())
            ->leftJoin('teams as restored', 'restored.id', '=', 'workspace_backups.restored_team_id')
            ->select('workspace_backups.*', 'restored.uuid as restored_uuid')
            ->latest('workspace_backups.created_at')->orderByDesc('workspace_backups.uuid')->limit(30)->get() : collect();

        $uploadLimit = WorkspaceArchive::maxBytes();
        foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
            $bytes = ini_parse_quantity(ini_get($setting) ?: '0');
            if ($bytes > 0) {
                $uploadLimit = min($uploadLimit, $bytes);
            }
        }

        return response()->view('pages.backups.index', [
            'team' => $currentTeam, 'owner' => $owner, 'operations' => $operations,
            'pending' => $operations->whereIn('status', ['queued', 'running'])->isNotEmpty(),
            'maxMb' => round($uploadLimit / 1024 / 1024, 2),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Team $currentTeam): RedirectResponse
    {
        $this->backups->submit($currentTeam, $request->user());

        return to_route('backups.index', ['current_team' => $currentTeam])->with('status', 'درخواست پشتیبان‌گیری ثبت شد.');
    }

    public function restore(Request $request, Team $currentTeam): RedirectResponse
    {
        $request->validate([
            'archive' => ['required', 'file', 'max:'.(WorkspaceArchive::maxBytes() / 1024)],
            'confirm' => ['accepted'],
        ], [
            'archive.required' => 'فایل پشتیبان را انتخاب کنید.', 'archive.file' => 'فایل معتبر نیست.',
            'archive.max' => 'حجم فایل بیش از حد مجاز است.', 'archive.uploaded' => 'بارگذاری فایل ناموفق بود.',
            'confirm.accepted' => 'ساخت میزکار جدید را تأیید کنید.',
        ]);
        $archive = $request->file('archive');
        if (file_get_contents($archive->getPathname(), length: strlen(WorkspaceArchive::MAGIC)) !== WorkspaceArchive::MAGIC) {
            throw ValidationException::withMessages(['archive' => 'فایل پشتیبان کادا معتبر نیست.']);
        }
        $this->backups->submit($currentTeam, $request->user(), $archive);

        return to_route('backups.index', ['current_team' => $currentTeam])->with('status', 'درخواست بازیابی ثبت شد.');
    }

    public function recover(Request $request, Team $currentTeam, string $backup): RedirectResponse
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'ساخت میزکار جدید را تأیید کنید.']);
        $this->backups->submit($currentTeam, $request->user(), source: $backup);

        return to_route('backups.index', ['current_team' => $currentTeam])->with('status', 'درخواست بازیابی ثبت شد.');
    }

    public function download(Request $request, Team $currentTeam, string $backup): StreamedResponse
    {
        $this->backups->authorize($currentTeam, $request->user());
        $operation = $this->backups->export($currentTeam, $request->user(), $backup);
        $path = WorkspaceArchive::path($operation->uuid);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($path) && $disk->size($path) === $operation->bytes, 404);

        return $disk->download($path, 'kada-'.$operation->uuid.'.kada', [
            'Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, Team $currentTeam, string $backup): RedirectResponse
    {
        $operation = $this->backups->available($currentTeam, $request->user())->where('uuid', $backup)
            ->whereIn('status', ['completed', 'failed'])->firstOrFail();
        abort_unless($this->backups->remove($operation->uuid), 503);

        return to_route('backups.index', ['current_team' => $currentTeam])->with('status', 'درخواست و فایل موقت آن حذف شدند.');
    }
}
