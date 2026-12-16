<?php

namespace App\Console\Commands;

use App\Services\GoogleSheetsAissSyncService;
use App\Services\GoogleSheetsAissClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncAissGoogleSheet extends Command
{
    protected $signature = 'aiss:sync-google-sheet {--dry-run : Uji akses dan header Google Sheet tanpa membuat batch import}';

    protected $description = 'Ambil data Status AISS dari Google Sheet dan antrekan proses import';

    public function handle(GoogleSheetsAissSyncService $sync, GoogleSheetsAissClient $client): int
    {
        $lock = Cache::lock('aiss_google_sheet_sync', 90 * 60);
        if (! $lock->get()) {
            $this->info('Sinkronisasi Google Sheet AISS lain masih berjalan.');

            return self::SUCCESS;
        }

        try {
            if ($this->option('dry-run')) {
                $source = $client->readAissRows();
                $counts = implode(', ', array_map(fn ($key, $value) => "{$key}: {$value}", array_keys($source['read_counts']), $source['read_counts']));
                $this->info("Akses Google Sheet berhasil. Tab {$source['sheet']}, header baris {$source['header_row']}, ".count($source['rows'])." baris data; ".$source['range_count']." rentang terbaca — {$counts}. Tidak ada batch dibuat.");

                return self::SUCCESS;
            }

            if ($sync->hasPendingAissImport()) {
                $this->info('Sinkronisasi dilewati karena masih ada batch import AISS yang berjalan.');

                return self::SUCCESS;
            }

            $batch = $sync->queueImport();
            if ($batch === null) {
                $this->info('Google Sheet tidak memiliki baris data untuk diproses.');

                return self::SUCCESS;
            }

            $batch->refresh();
            $skipped = (int) data_get($batch->metadata, 'skipped_rows', 0);
            $this->info("Batch AISS {$batch->uuid}: {$batch->status}, {$batch->success_rows} berhasil, {$skipped} dilewati, {$batch->failed_rows} gagal dari {$batch->total_rows} baris.");

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->error('Sinkronisasi Google Sheet AISS gagal. Periksa log aplikasi dan konfigurasi koneksi.');

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
