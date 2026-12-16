<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Jobs\ProcessAissImport;
use App\Models\QeImportBatch;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Throwable;

class GoogleSheetsAissSyncService
{
    public function __construct(
        private readonly GoogleSheetsAissClient $client,
        private readonly ImportBatchService $batches,
        private readonly AissImportService $imports,
    ) {}

    public function hasPendingAissImport(): bool
    {
        return QeImportBatch::query()
            ->where('type', 'aiss')
            ->whereIn('status', ['queued', 'processing'])
            ->exists();
    }

    public function queueImport(): ?QeImportBatch
    {
        $actor = $this->syncActor();
        $source = $this->client->readAissRows();
        if ($source['rows'] === []) {
            return null;
        }

        $temporaryPath = tempnam(sys_get_temp_dir(), 'aiss-google-sheet-');
        if ($temporaryPath === false) {
            throw new RuntimeException('File sementara untuk sinkronisasi AISS tidak dapat dibuat.');
        }

        $batch = null;
        try {
            $this->writeImportWorkbook($temporaryPath, $source['rows']);
            $file = new UploadedFile(
                $temporaryPath,
                'google-sheet-aiss.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                UPLOAD_ERR_OK,
                true,
            );
            $batch = $this->batches->create('aiss', $file, $actor, [
                'source' => 'google_sheets',
                'spreadsheet_id' => config('services.aiss_google_sheets.spreadsheet_id'),
                'sheet_name' => $source['sheet'],
                'source_rows' => count($source['rows']),
                'synced_at' => now()->toIso8601String(),
            ]);

            try {
                ProcessAissImport::dispatch($batch->getKey());
            } catch (Throwable $exception) {
                $this->imports->fail($batch, 'Sinkronisasi Google Sheet gagal masuk antrean. Periksa konfigurasi queue.');
                throw new RuntimeException('Batch Google Sheet tidak berhasil dimasukkan ke antrean.', previous: $exception);
            }

            return $batch;
        } finally {
            @unlink($temporaryPath);
        }
    }

    private function syncActor(): User
    {
        $actorId = config('services.aiss_google_sheets.sync_user_id');
        if (! is_numeric($actorId) || (int) $actorId < 1) {
            throw new RuntimeException('AISS_GOOGLE_SYNC_USER_ID harus menunjuk ke akun Super Admin aktif.');
        }

        $actor = User::query()->find((int) $actorId);
        if ($actor === null || ! $actor->isActive() || ! $actor->hasRole(UserRole::SUPER_ADMIN)
            || ! Gate::forUser($actor)->allows('import-aiss')) {
            throw new RuntimeException('Akun sinkronisasi AISS harus aktif dan memiliki izin Super Admin untuk impor AISS.');
        }

        return $actor;
    }

    private function writeImportWorkbook(string $path, array $rows): void
    {
        $workbook = new Spreadsheet;
        $sheet = $workbook->getActiveSheet();
        $sheet->setTitle('AISS Sync');
        foreach (['A1' => '__SOURCE_ROW_NUMBER__', 'B1' => 'ID IHLD', 'H1' => 'NAMA PROGRAM', 'L1' => 'STATUS', 'W1' => 'INCIDENT'] as $cell => $header) {
            $sheet->setCellValueExplicit($cell, $header, DataType::TYPE_STRING);
        }

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2;
            $sheet->setCellValueExplicit('A'.$rowNumber, (string) $row['row_number'], DataType::TYPE_STRING);
            foreach (['ihld_id' => 'B', 'nama_lop' => 'H', 'status_aiss' => 'L', 'incident' => 'W'] as $key => $column) {
                $cell = $column.$rowNumber;
                if ($row['formula'] && $key === 'status_aiss') {
                    // Keep the existing importer guard: any formula among the match/status fields skips the row.
                    $sheet->setCellValue($cell, '=1');

                    continue;
                }
                $sheet->setCellValueExplicit($cell, $row['data'][$key], DataType::TYPE_STRING);
            }
        }

        try {
            (new Xlsx($workbook))->save($path);
        } finally {
            $workbook->disconnectWorksheets();
        }
    }
}
