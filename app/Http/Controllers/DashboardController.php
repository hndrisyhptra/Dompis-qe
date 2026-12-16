<?php

namespace App\Http\Controllers;

use App\Models\QeImportBatch;
use App\Services\AdminDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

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
