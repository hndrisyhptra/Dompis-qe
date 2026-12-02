<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class QueueMonitorController extends Controller
{
    public function status(): JsonResponse
    {
        $jobs = DB::table('jobs')->selectRaw('COUNT(*) as total, COUNT(reserved_at) as reserved')->first();
        $pendingJobs = (int) $jobs->total;
        $failedJobs = DB::table('failed_jobs')->count();
        $reservedJobs = (int) $jobs->reserved;
        $lastProcessedAt = Cache::get('queue_last_processed_at', null);

        return response()->json([
            'status' => $pendingJobs > 0 ? 'processing' : 'idle',
            'pending_jobs' => $pendingJobs,
            'reserved_jobs' => $reservedJobs,
            'failed_jobs' => $failedJobs,
            'last_processed_at' => $lastProcessedAt,
        ]);
    }
}
