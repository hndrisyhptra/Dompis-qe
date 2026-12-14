<?php

namespace App\Services;

use App\Enums\LopSegment;
use App\Models\ServiceArea;
use App\Models\TicketSegmentMap;
use App\Support\TicketSource;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Menarik data tiket dari DB operasional eksternal (koneksi read-only
 * `mysql_dompis`, tabel sumber yang dikonfigurasi) untuk auto-fill Input LOP.
 *
 * Hanya membaca. Tidak pernah menulis ke koneksi eksternal.
 */
class TicketLookupService
{
    public function __construct(private readonly DatekParserService $datekParser) {}

    public function lookupTypes(array $incidents): array
    {
        $incidents = array_values(array_unique(array_filter(array_map(fn ($incident) => mb_strtoupper(trim((string) $incident)), $incidents))));
        $results = array_fill_keys($incidents, ['found' => false]);
        try {
            foreach (array_chunk($incidents, 500) as $chunk) {
                $tickets = TicketSource::query()
                    ->whereIn(DB::raw('UPPER(TRIM('.TicketSource::rawColumn('incident').'))'), $chunk)
                    ->get(['incident', TicketSource::column('type').' as jenis_tiket_2']);
                foreach ($tickets as $ticket) {
                    $results[mb_strtoupper(trim($ticket->incident))] = [
                        'found' => true,
                        'jenis_tiket_2' => $ticket->jenis_tiket_2,
                    ];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return array_fill_keys($incidents, ['found' => false, 'error' => true]);
        }

        return $results;
    }

    /**
     * @return array{
     *     found: bool,
     *     error?: bool,
     *     message?: string,
     *     sto?: ?string,
     *     branch?: ?string,
     *     segment?: ?string,
     *     jenis_tiket_2?: ?string,
     *     summary?: string,
     *     datek?: array<string, mixed>,
     *     warnings?: array<int, string>,
     * }
     */
    public function lookup(string $incident): array
    {
        $incident = mb_strtoupper(trim($incident));

        if ($incident === '') {
            return ['found' => false];
        }

        try {
            $ticket = TicketSource::query()
                ->whereRaw('UPPER(TRIM('.TicketSource::rawColumn('incident').')) = ?', [$incident])
                ->first();
        } catch (Throwable $e) {
            report($e);

            return [
                'found' => false,
                'error' => true,
                'message' => 'Tidak dapat terhubung ke database tiket. Isi field secara manual.',
            ];
        }

        if ($ticket === null) {
            return ['found' => false];
        }

        $ticket->workzone = $ticket->{TicketSource::column('workzone')} ?? null;
        $ticket->jenis_tiket_2 = $ticket->{TicketSource::column('type')} ?? null;
        $ticket->reported_date = $ticket->{TicketSource::column('reported_date')} ?? null;

        $warnings = [];

        $workzone = $ticket->workzone !== null ? trim((string) $ticket->workzone) : '';
        $branch = $this->resolveBranch($workzone);

        if ($branch === null) {
            $warnings[] = $workzone === ''
                ? 'Workzone tiket kosong sehingga Branch tidak dapat ditentukan otomatis. Pilih Branch manual.'
                : sprintf('Branch tidak dapat ditentukan otomatis dari workzone "%s". Pilih Branch manual.', $workzone);
        }

        $jenisTiket2 = $ticket->jenis_tiket_2 !== null ? trim((string) $ticket->jenis_tiket_2) : '';
        $segment = $this->resolveSegment($jenisTiket2);

        if ($segment === null && $jenisTiket2 !== '') {
            $warnings[] = sprintf(
                'Segmen tiket %s belum terpetakan. Pilih segmen secara manual.',
                $jenisTiket2,
            );
        }

        $summary = $this->buildSummary($ticket);

        return [
            'found' => true,
            'sto' => $workzone !== '' ? mb_strtoupper($workzone) : null,
            'branch' => $branch,
            'segment' => $segment,
            'jenis_tiket_2' => $jenisTiket2 !== '' ? $jenisTiket2 : null,
            'summary' => $summary,
            'datek' => $this->datekParser->parse($summary, $segment),
            'warnings' => $warnings,
        ];
    }

    /**
     * Label ringkasan -> daftar kandidat nama kolom di tabel ticket eksternal
     * (skema bisa berbeda antar-instalasi, jadi ambil kolom pertama yang ada).
     *
     * @var array<string, array<int, string>>
     */
    private const SUMMARY_MAP = [
        'Incident' => ['incident', 'no_tiket', 'ticket_number'],
        'Ringkasan' => ['summary', 'headline', 'deskripsi', 'description', 'keterangan', 'ket'],
        'Workzone' => ['workzone', 'sto'],
        'Jenis Tiket' => ['jenis_tiket_2', 'jenis_tiket_1', 'jenis_tiket'],
        'Status' => ['status', 'status_tiket', 'ticket_status', 'last_status'],
        'Tanggal' => ['reported_date', 'report_date', 'tanggal', 'tgl_lapor', 'open_time', 'datetime_report', 'created_at'],
    ];

    /**
     * Rangkai snapshot baris tiket menjadi teks "Label: value" per baris.
     * Kolom yang tidak ada / kosong dilewati.
     */
    private function buildSummary(object $ticket): string
    {
        $row = (array) $ticket;
        $lines = [];

        foreach (self::SUMMARY_MAP as $label => $candidates) {
            foreach ($candidates as $key) {
                if (! array_key_exists($key, $row)) {
                    continue;
                }

                $value = trim((string) ($row[$key] ?? ''));

                if ($value === '') {
                    continue;
                }

                $lines[] = $label.': '.$value;
                break;
            }
        }

        return implode("\n", $lines);
    }

    /** Resolve a ticket workzone against Dompis QE's local location master. */
    private function resolveBranch(string $workzone): ?string
    {
        if ($workzone === '') {
            return null;
        }

        return ServiceArea::query()
            ->with('branch:id_branch,name')
            ->whereRaw('UPPER(TRIM(workzone)) = ?', [mb_strtoupper(trim($workzone))])
            ->orderBy('id_service_area')
            ->first()?->branch?->name;
    }

    private function resolveSegment(string $jenisTiket2): ?string
    {
        $normalized = $this->normalizeSourceValue($jenisTiket2);

        if ($normalized === '') {
            return null;
        }

        $segment = TicketSegmentMap::query()
            ->where('source_value', $normalized)
            ->value('segment');

        if ($segment === null) {
            // Fallback: data master bisa mengandung spasi ganda, non-breaking
            // space, atau kapitalisasi lain sehingga exact match di atas gagal.
            $segment = TicketSegmentMap::query()
                ->get(['source_value', 'segment'])
                ->first(fn (TicketSegmentMap $map) => $this->normalizeSourceValue((string) $map->source_value) === $normalized)
                ?->segment;
        }

        if ($segment instanceof LopSegment) {
            return $segment->value;
        }

        return $segment !== null && $segment !== '' ? (string) $segment : null;
    }

    /**
     * Samakan bentuk nilai jenis tiket: buang karakter spasi tak terlihat
     * (NBSP dan sejenisnya), rapatkan spasi berlebih, trim, lalu uppercase.
     */
    private function normalizeSourceValue(string $value): string
    {
        $normalized = preg_replace(
            '/[\s\x{00A0}\x{2007}\x{202F}\x{200B}\x{FEFF}]+/u',
            ' ',
            $value,
        );

        return mb_strtoupper(trim($normalized ?? $value));
    }
}
