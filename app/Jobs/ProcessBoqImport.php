<?php

namespace App\Jobs;

use App\Models\QeImportBatch;
use App\Models\QeLop;
use App\Models\User;
use App\Services\BoqImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use RuntimeException;
use Throwable;

class ProcessBoqImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(public int $batchId) {}

    public function handle(BoqImportService $service): void
    {
        $batch = QeImportBatch::find($this->batchId);
        if (! $batch || $batch->type !== 'boq' || $batch->isFinished()) {
            return;
        }

        // Gunakan cache lock agar tidak ada 2 job memproses batch yang sama bersamaan
        $lock = Cache::lock("import_batch_{$this->batchId}", $this->timeout + 60);

        if (! $lock->get()) {
            return;
        }

        try {
            if ($batch->refresh()->isFinished()) {
                return;
            }
            $actor = User::find($batch->uploaded_by);
            if (! $actor || ! $actor->isActive() || ! Gate::forUser($actor)->allows('create', QeLop::class)) {
                throw new RuntimeException('Akun pengunggah tidak aktif atau tidak lagi memiliki izin import BOQ.');
            }
            $service->process($batch, $actor);
        } catch (Throwable $exception) {
            $this->failed($exception);
            throw $exception;
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        QeImportBatch::whereKey($this->batchId)->whereNotIn('status', ['completed', 'partial', 'failed'])->update([
            'status' => 'failed',
            'error_message' => $exception instanceof QueryException
                ? 'Import BOQ terhenti karena database. Periksa hasil import dan hubungi administrator sebelum upload ulang.'
                : mb_substr($exception?->getMessage() ?? 'Job import BOQ gagal.', 0, 2000),
            'completed_at' => now(),
        ]);
    }
}
