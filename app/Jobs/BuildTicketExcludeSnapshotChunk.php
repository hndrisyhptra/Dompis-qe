<?php

namespace App\Jobs;

use App\Services\TicketExcludeMonitoringService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class BuildTicketExcludeSnapshotChunk implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public bool $failOnTimeout = true;

    public int $uniqueFor = 180;

    public function __construct(
        public int $userId,
        public array $filters,
        public string $snapshotKey,
        public int|string|null $startId = null,
    ) {}

    public function uniqueId(): string
    {
        return hash('sha256', $this->snapshotKey.'|'.($this->startId ?? 'start'));
    }

    public function handle(TicketExcludeMonitoringService $service): void
    {
        $nextStart = $service->processSnapshotChunk(
            $this->userId,
            $this->filters,
            $this->snapshotKey,
            $this->startId,
        );

        if ($nextStart !== null) {
            self::dispatch($this->userId, $this->filters, $this->snapshotKey, $nextStart)
                ->onQueue($this->queue);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $state = Cache::get($this->snapshotKey.':state', []);
        Cache::put($this->snapshotKey.':state', [
            ...$state,
            'status' => 'failed',
            'start_id' => $state['start_id'] ?? $this->startId,
            'failed_at' => now()->timestamp,
        ], 3600);
    }
}
