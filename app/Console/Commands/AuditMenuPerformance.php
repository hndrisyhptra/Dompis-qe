<?php

namespace App\Console\Commands;

use App\Support\TicketReportedDate;
use App\Support\TicketSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class AuditMenuPerformance extends Command
{
    protected $signature = 'dompis:audit-performance {--source : Periksa metadata dan EXPLAIN sumber tiket juga}';

    protected $description = 'Audit indeks dan rencana baca menu secara read-only, tanpa migration atau perubahan data';

    public function handle(): int
    {
        $this->info('Audit read-only: tidak mengubah data, indeks, schema, atau cache.');
        try {
            $schema = DB::connection()->getSchemaBuilder();
            foreach (['qe_lops', 'qe_evidences', 'qe_material_reservation_items'] as $table) {
                $indexes = $schema->getIndexes($table);
                $this->line($table.': '.count($indexes).' indeks');
                $this->table(['Indeks', 'Kolom'], array_map(fn ($index) => [$index['name'], implode(', ', $index['columns'])], $indexes));
            }
            if (! $this->option('source')) {
                $this->line('Gunakan --source untuk memeriksa sumber tiket pada environment ini.');

                return self::SUCCESS;
            }

            $source = DB::connection('mysql_dompis');
            $indexes = $source->getSchemaBuilder()->getIndexes((string) config('database.connections.mysql_dompis.ticket_table', 'tickets'));
            $this->line('Sumber ticket: '.count($indexes).' indeks');
            $this->table(['Indeks', 'Kolom'], array_map(fn ($index) => [$index['name'], implode(', ', $index['columns'])], $indexes));
            foreach ([TicketSource::column('id'), TicketSource::column('incident')] as $column) {
                if (! collect($indexes)->contains(fn ($index) => ($index['columns'][0] ?? null) === $column)) {
                    $this->warn('Belum ada indeks dengan kolom awal '.$column.'. Tinjau dengan pengelola database sumber sebelum menambah indeks.');
                }
            }

            $query = TicketSource::query()->select(TicketSource::column('id'))->whereRaw('TRIM('.TicketSource::rawColumn('incident').") <> ''")
                ->whereRaw('(UPPER(TRIM('.TicketSource::rawColumn('type').")) IN ('PREMAN', 'INFRACARE') OR UPPER(TRIM(".TicketSource::rawColumn('type').")) LIKE '%GAMAS%')")
                ->orderByDesc(TicketSource::column('id'))->limit(25);
            TicketReportedDate::applyRange(
                $query, $source->getDriverName(), TicketReportedDate::floor(), now('Asia/Jakarta')->toDateString(),
                TicketSource::rawColumn('reported_date'),
            );
            if (in_array($source->getDriverName(), ['mysql', 'mariadb'], true)) {
                $plan = $source->select('EXPLAIN '.$query->toSql(), $query->getBindings());
                $this->table(['Tabel', 'Akses', 'Indeks dipakai', 'Estimasi baris', 'Catatan'], array_map(fn ($row) => [
                    $row->table ?? '', $row->type ?? '', $row->key ?? 'tidak ada', $row->rows ?? '', $row->Extra ?? '',
                ], $plan));
            }
            $this->line('EXPLAIN adalah estimasi, bukan benchmark. Fungsi TRIM/UPPER/parse tanggal dapat membatasi pemakaian indeks biasa.');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            // Do not print connection strings, credentials, SQL bindings, or ticket data.
            $this->error('Audit tidak dapat mengakses metadata. Periksa koneksi/izin environment ini ('.class_basename($exception).').');

            return self::FAILURE;
        }
    }
}
