<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Services\RecordExporter;
use App\Services\RecordImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class ProcessRecordTransfer implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    public function __construct(public int $batchId) {}

    public function handle(RecordImporter $importer, RecordExporter $exporter): void
    {
        $claimed = ImportBatch::whereKey($this->batchId)->where('status', 'pending')->update(['status' => 'processing']);
        if (! $claimed) {
            return;
        }
        $batch = ImportBatch::with(['project', 'user'])->findOrFail($this->batchId);
        try {
            $user = $batch->user;
            $project = $batch->project;
            if (! $project || ! $user || $project->team_id !== $batch->team_id || ! $user->can('view', $project)
                || ($batch->operation === 'import' && ! $user->can('createRecord', $project))) {
                $this->markFailed($batch, 'مجوز دسترسی به پروژه دیگر معتبر نیست.');

                return;
            }
            if ($batch->operation === 'import') {
                $importer->runQueued($batch, $project, $user);
            } else {
                $exporter->runQueued($batch, $project, $user);
            }
        } catch (ValidationException $exception) {
            $this->markFailed($batch, implode("\n", $exception->errors()['file'] ?? ['داده‌های ورودی معتبر نیستند.']));
        } catch (InvalidArgumentException $exception) {
            $this->markFailed($batch, 'فایل یا نگاشت ورودی معتبر نیست.');
            report($exception);
        } catch (Throwable $exception) {
            $this->failed($exception);
            throw $exception;
        } finally {
            if ($batch->operation === 'import') {
                Storage::disk('local')->delete($batch->privatePath());
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        $batch = ImportBatch::whereKey($this->batchId)->whereIn('status', ['pending', 'processing'])->first();
        if ($batch) {
            $this->markFailed($batch, 'پردازش فایل ناموفق بود. دوباره تلاش کن.');
        }
    }

    private function markFailed(ImportBatch $batch, string $message): void
    {
        $batch->update(['status' => 'failed', 'error_message' => mb_substr($message, 0, 8000)]);
        Storage::disk('local')->delete($batch->privatePath());
    }
}
