<?php

namespace App\Exports;

use App\Services\MaterialReportService;
use Generator;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Export .xlsx Laporan BOQ Actual. Semua bentuk baris/kolom didelegasikan ke
 * MaterialReportService::flatten()/columns() supaya identik dengan CSV & layar.
 */
class BoqActualExport implements FromGenerator, ShouldAutoSize, WithHeadings, WithMapping, WithTitle
{
    public function __construct(
        private readonly MaterialReportService $service,
        private readonly array $payload,   // hasil perLop()/rekap() dgn perPage = null
        private readonly string $report,   // 'boq'
        private readonly string $mode,     // 'per_lop' | 'rekap'
    ) {}

    /** @return array<int, array<string, mixed>> */
    public function array(): array
    {
        return $this->service->flatten($this->payload, $this->report, $this->mode);
    }

    public function generator(): Generator
    {
        yield from $this->service->flattenRows($this->payload, $this->report, $this->mode);
    }

    /** @return array<int, string> */
    public function headings(): array
    {
        return array_values($this->service->columns($this->report, $this->mode, $this->payload['priced']));
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<int, mixed>
     */
    public function map($row): array
    {
        $keys = array_keys($this->service->columns($this->report, $this->mode, $this->payload['priced']));

        return array_map(fn ($k) => $row[$k] ?? '', $keys);
    }

    public function title(): string
    {
        return 'BOQ Actual';
    }
}
