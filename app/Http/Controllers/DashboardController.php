<?php

namespace App\Http\Controllers;

use App\Exports\DataLopExport;
use App\Models\QeImportBatch;
use App\Services\AdminDashboardService;
use App\Services\DataLopService;
use App\Services\GoogleSheetsAissSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DashboardController extends Controller
{
    public function __construct(private readonly AdminDashboardService $dashboardService) {}

    public function index(Request $request): View
    {
        $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'tab' => ['nullable', 'in:status,aiss,summary'],
            'program' => ['nullable', 'string', 'max:50'],
            'period' => ['nullable', 'in:all,range,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        return view('dashboard.index', $this->dashboardService->dashboard(
            $request->user(),
            $request->only(['region', 'branch', 'program', 'status', 'date', 'tab', 'period', 'month', 'date_from', 'date_to']),
        ));
    }

    public function incidentCoverage(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'period' => ['nullable', 'in:all,range,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        return response()->json($this->dashboardService->incidentCoverage($request->user(), $filters))
            ->withHeaders([
                'Cache-Control' => 'private, no-store, no-cache, max-age=0, must-revalidate',
                'Vary' => 'Cookie',
            ]);
    }

    public function aissSummary(Request $request): View
    {
        $filters = $request->validate([
            'region' => ['nullable', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'program' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:50'],
            'budget_type' => ['nullable', 'in:CAPEX,OPEX'],
            'period' => ['nullable', 'in:all,range,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        return view('dashboard.partials.aiss-summary', [
            'aissSummary' => $this->dashboardService->aissSummary($request->user(), $filters),
            'lastAissSync' => QeImportBatch::query()
                ->where('type', 'aiss')
                ->where('metadata->source', 'google_sheets')
                ->whereNotNull('completed_at')
                ->latest('completed_at')
                ->first(['status', 'completed_at']),
        ]);
    }

    public function aissLops(Request $request): JsonResponse
    {
        $filters = $this->validateAissLopFilters($request);
        $lops = $this->dashboardService->aissLops($request->user(), $filters);

        return response()->json([
            'data' => $lops->items(),
            'current_page' => $lops->currentPage(),
            'last_page' => $lops->lastPage(),
            'total' => $lops->total(),
            'per_page' => $lops->perPage(),
        ])->withHeaders(['Cache-Control' => 'private, no-store, no-cache, max-age=0, must-revalidate', 'Vary' => 'Cookie']);
    }

    public function exportAissLops(Request $request, DataLopService $dataLops): BinaryFileResponse
    {
        $filters = $this->validateAissLopFilters($request);
        $query = $this->dashboardService->aissLopQuery($request->user(), $filters);
        $status = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $filters['aiss_status']) ?: 'semua');
        $period = ($filters['drilldown_month'] ?? '') ?: (now('Asia/Jakarta')->format('Y').'-sep-des');

        return Excel::download(
            new DataLopExport($dataLops->rowsFromQuery($query)),
            "data-lop-aiss-{$status}-{$period}.xlsx",
            headers: ['Cache-Control' => 'private, no-store'],
        );
    }

    /** Validate both dashboard filters and the selected cell's drill-down criteria. */
    private function validateAissLopFilters(Request $request): array
    {
        $filters = $request->validate([
            'budget_type' => ['required', 'in:CAPEX,OPEX'],
            'aiss_status' => ['required', 'string', 'max:255'],
            'drilldown_month' => ['nullable', 'date_format:Y-m'],
            'branch_key' => ['nullable', 'string', 'max:300', 'regex:/^(branch:[0-9]+|legacy:.+)$/'],
            'region' => ['nullable', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'program' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:50'],
            'period' => ['nullable', 'in:all,range,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $year = (int) now('Asia/Jakarta')->format('Y');
        if (! empty($filters['drilldown_month']) && ! preg_match('/^'.$year.'-(09|10|11|12)$/', $filters['drilldown_month'])) {
            abort(422, 'Bulan drill-down harus berada pada September sampai Desember tahun berjalan.');
        }

        return $filters;
    }

    public function startAissSync(GoogleSheetsAissSyncService $sync): JsonResponse
    {
        $lock = Cache::lock('aiss_google_sheet_sync', 90 * 60);
        if (! $lock->get()) {
            return response()->json(['message' => 'Sinkronisasi Status AISS lain sedang berjalan.'], 409);
        }

        try {
            if ($sync->hasPendingAissImport()) {
                return response()->json(['message' => 'Masih ada batch Import AISS yang sedang diproses.'], 409);
            }

            $batch = $sync->queueImport();
            if ($batch === null) {
                return response()->json(['message' => 'Google Sheet tidak memiliki baris data untuk disinkronkan.'], 422);
            }

            return response()->json([
                'batch_uuid' => $batch->uuid,
                'status_url' => route('dashboard.aiss-sync.status', $batch->uuid, false),
            ], 202);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(['message' => 'Sinkronisasi Google Sheet gagal dimulai. Periksa log aplikasi.'], 500);
        } finally {
            $lock->release();
        }
    }

    public function aissSyncStatus(string $batchUuid): JsonResponse
    {
        $batch = QeImportBatch::query()
            ->where('uuid', $batchUuid)
            ->where('type', 'aiss')
            ->where('metadata->source', 'google_sheets')
            ->firstOrFail();

        return response()->json([
            'status' => $batch->status,
            'total_rows' => (int) $batch->total_rows,
            'processed_rows' => $batch->processedRows(),
            'success_rows' => (int) $batch->success_rows,
            'skipped_rows' => (int) data_get($batch->metadata, 'skipped_rows', 0),
            'failed_rows' => (int) $batch->failed_rows,
            'error_message' => $batch->status === 'failed' ? $batch->error_message : null,
        ]);
    }

    public function monitoringSummary(Request $request): View
    {
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'region' => ['nullable', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'program' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:50'],
            'period' => ['nullable', 'in:all,range,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        return view('dashboard.partials.monitoring', $this->dashboardService->monitoringSummary(
            $request->user(), $filters,
        ));
    }

    public function matrixLops(Request $request): JsonResponse
    {
        $request->validate([
            'region' => ['nullable', 'string', 'max:255'],
            'branch' => ['nullable', 'string', 'max:255'],
            'program' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:50'],
            'metric' => ['nullable', 'string', 'max:50'],
            'period' => ['nullable', 'in:all,range,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'region_id' => ['nullable', 'integer', 'min:1'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'service_area_id' => ['nullable', 'integer', 'min:1'],
            'service_area_unmapped' => ['nullable', 'boolean'],
        ]);

        return response()->json($this->dashboardService->matrixLops(
            $request->user(),
            $request->only(['region', 'branch', 'program', 'status', 'metric', 'period', 'month', 'date_from', 'date_to', 'region_id', 'branch_id', 'service_area_id', 'service_area_unmapped']),
        ));
    }

    public function monitoringLops(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'branch' => ['required', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:255'],
            'program' => ['nullable', 'string', 'max:50'],
            'status' => ['nullable', 'string', 'max:50'],
            'period' => ['nullable', 'in:all,range,month'],
            'month' => ['nullable', 'date_format:Y-m'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'movement' => ['nullable', 'in:moving,idle'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->dashboardService->monitoringLops($request->user(), $filters));
    }

    public function monitoringActivities(Request $request, int $lopId): JsonResponse
    {
        $filters = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Jakarta')->toDateString()],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->dashboardService->monitoringActivities($request->user(), $lopId, $filters));
    }
}
