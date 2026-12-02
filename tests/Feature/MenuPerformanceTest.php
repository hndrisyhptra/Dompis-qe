<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\IncidentExclude;
use App\Models\QeEvidence;
use App\Models\QeLop;
use App\Models\ServiceArea;
use App\Models\User;
use App\Services\AdminDashboardService;
use App\Services\EvidenceApprovalService;
use App\Services\TicketCoverageService;
use App\Services\TicketExcludeMonitoringService;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\MySqlConnection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\InteractsWithIncidentTickets;
use Tests\TestCase;

class MenuPerformanceTest extends TestCase
{
    use InteractsWithIncidentTickets, RefreshDatabase;

    private User $super;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now('Asia/Jakarta')->setDate(2026, 12, 2)->startOfDay());
        $this->fakeIncidentTickets([]);
        Cache::flush();
        config()->set('incident-monitoring.aggregate_cache_seconds', 0);
        $this->super = User::factory()->role('SUPER_ADMIN')->create();
        $this->branch = Branch::create(['code' => 'FAST', 'name' => 'FAST BRANCH', 'region' => 'REGION JATIM']);
        ServiceArea::create(['workzone' => 'FAST', 'name' => 'Fast Area', 'branch_id' => $this->branch->getKey()]);
        foreach (['INC-OPEN', 'INC-INCLUDED', 'INC-EXCLUDED'] as $incident) {
            DB::connection('mysql_dompis')->table('ticket')->insert([
                'incident' => $incident, 'jenis_tiket_2' => 'GAMAS ODP',
                'workzone' => 'FAST', 'reported_date' => '02/12/2026 08:00:00',
            ]);
        }
        QeLop::create(['incident' => 'INC-INCLUDED', 'nama_lop' => 'Included', 'program_type' => 'recovery', 'status_lop' => 'draft', 'branch_id' => $this->branch->getKey(), 'branch' => $this->branch->name, 'sto' => 'FAST', 'created_by' => $this->super->getKey()]);
        IncidentExclude::create(['incident' => 'INC-EXCLUDED', 'keterangan_exclude' => 'non_material', 'created_by' => $this->super->getKey()]);
    }

    public function test_monitoring_reuses_matrix_counts_for_filtered_detail_pagination(): void
    {
        $source = DB::connection('mysql_dompis');
        $source->enableQueryLog();
        foreach (['all' => 3, 'included' => 1, 'excluded' => 1, 'not_excluded' => 1, 'mapping' => 2] as $state => $count) {
            $source->flushQueryLog();
            $data = app(TicketExcludeMonitoringService::class)->dashboard($this->super, ['exclude_state' => $state]);
            $this->assertFalse($data['sourceUnavailable']);
            $this->assertSame($count, $data['tickets']->total());
            $this->assertSame($count, $data['tickets']->count());
            $this->assertCount(2, $source->getQueryLog(), 'Cold monitoring should execute one matrix SELECT and one bounded page SELECT, without a third COUNT scan.');
        }
    }

    public function test_monitoring_snapshot_reuses_aggregate_for_detail_but_invalidates_on_lop_or_exclude_change(): void
    {
        config()->set('incident-monitoring.aggregate_cache_seconds', 20);
        $service = app(TicketExcludeMonitoringService::class);
        $service->dashboard($this->super, []);
        $source = DB::connection('mysql_dompis');
        $source->enableQueryLog();
        $source->flushQueryLog();
        $detail = $service->cellDetail($this->super, ['cell' => 'create_lop']);
        $this->assertSame(1, $detail['tickets']->total());
        $this->assertCount(1, $source->getQueryLog(), 'A detail click must reuse the matrix and fetch only its page.');

        IncidentExclude::where('incident', 'INC-EXCLUDED')->delete();
        $source->flushQueryLog();
        $data = $service->dashboard($this->super, []);
        $this->assertSame(0, $data['stats']['excluded']);
        $this->assertSame(2, $data['stats']['without_lop']);
        $this->assertCount(2, $source->getQueryLog());

        QeLop::create(['incident' => 'INC-OPEN', 'nama_lop' => 'New occupancy', 'program_type' => 'recovery', 'status_lop' => 'draft', 'created_by' => $this->super->getKey()]);
        $this->assertSame(2, $service->dashboard($this->super, [])['stats']['with_lop']);
    }

    public function test_monitoring_cache_is_scoped_and_expires_when_source_tickets_change(): void
    {
        config()->set('incident-monitoring.aggregate_cache_seconds', 20);
        $service = app(TicketExcludeMonitoringService::class);
        $service->dashboard($this->super, []);
        $outside = Branch::create(['code' => 'OUT-FAST', 'name' => 'Outside', 'region' => 'REGION JATIM']);
        ServiceArea::create(['workzone' => 'OUT-FAST', 'name' => 'Outside', 'branch_id' => $outside->getKey()]);
        $admin = User::factory()->role('ADMIN')->create(['admin_scope_type' => 'branch', 'branch_id' => $outside->getKey()]);
        $this->assertSame(0, $service->dashboard($admin, [])['stats']['total']);

        DB::connection('mysql_dompis')->table('ticket')->insert(['incident' => 'INC-NEW', 'jenis_tiket_2' => 'PREMAN', 'workzone' => 'FAST', 'reported_date' => '2026-12-02']);
        $this->travel(21)->seconds();
        $this->assertSame(4, $service->dashboard($this->super, [])['stats']['total']);
    }

    public function test_cache_failure_does_not_hide_available_source_or_repeat_failed_source_reads(): void
    {
        config()->set('incident-monitoring.aggregate_cache_seconds', 20);
        Cache::shouldReceive('get')->once()->andThrow(new \RuntimeException('Cache temporarily unavailable'));
        $source = DB::connection('mysql_dompis');
        $source->enableQueryLog();
        $data = app(TicketExcludeMonitoringService::class)->dashboard($this->super, []);
        $this->assertFalse($data['sourceUnavailable']);
        $this->assertSame(3, $data['stats']['total']);
        $this->assertCount(2, $source->getQueryLog());
    }

    public function test_concurrent_refresh_reuses_bounded_snapshot_instead_of_starting_another_scan(): void
    {
        config()->set('incident-monitoring.aggregate_cache_seconds', 20);
        $snapshot = ['rows' => collect([(object) ['total' => 3]]), 'checked_at' => now()->subSeconds(25)->toIso8601String(), 'fresh_until' => now()->timestamp - 5];
        Cache::shouldReceive('get')->once()->andReturn($snapshot);
        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturnFalse();
        Cache::shouldReceive('lock')->once()->andReturn($lock);
        $source = DB::connection('mysql_dompis');
        $source->enableQueryLog();
        $data = app(TicketCoverageService::class)->groupedSnapshot($source->table('ticket')->selectRaw('COUNT(*) AS total'));
        $this->assertSame($snapshot['checked_at'], $data['checked_at']);
        $this->assertSame(3, $data['rows']->first()->total);
        $this->assertCount(0, $source->getQueryLog());
    }

    public function test_dashboard_incident_cache_never_shares_superadmin_counts_with_unscoped_admin(): void
    {
        $admin = User::factory()->role('ADMIN')->create(['admin_scope_type' => null, 'branch_id' => null]);
        $coverage = Mockery::mock(TicketCoverageService::class);
        $coverage->shouldReceive('withoutExcludeCountsByLocation')->once()->with(Mockery::on(fn ($user) => $user->is($this->super)))
            ->andReturn(['branch' => [$this->branch->getKey() => 13], 'service_area' => []]);
        $coverage->shouldReceive('withoutExcludeCountsByLocation')->once()->with(Mockery::on(fn ($user) => $user->is($admin)))
            ->andReturn(['branch' => [], 'service_area' => []]);
        $this->app->instance(TicketCoverageService::class, $coverage);
        $service = app(AdminDashboardService::class);
        $this->assertNotEmpty($service->incidentCoverage($this->super)['branch']);
        $this->assertSame([], $service->incidentCoverage($admin)['branch']);
    }

    public function test_matrix_detail_totals_match_filtered_rows_for_regions_groups_kinds_and_reasons(): void
    {
        foreach ([['INC-NULL', null, 'PREMAN'], ['INC-UNKNOWN', 'UNKNOWN', 'INFRACARE'], ['INC-SPACED', ' fast ', 'PREMAN']] as [$incident, $zone, $kind]) {
            DB::connection('mysql_dompis')->table('ticket')->insert(['incident' => $incident, 'workzone' => $zone, 'jenis_tiket_2' => $kind, 'reported_date' => '2026-12-02']);
        }
        $admin = User::factory()->role('ADMIN')->create(['admin_scope_type' => 'branch', 'branch_id' => $this->branch->getKey()]);
        foreach ([$this->super, $admin] as $user) {
            foreach (['', 'branch:'.$this->branch->getKey(), 'sto:FAST', 'unmapped', 'region:unmapped'] as $region) {
                foreach (['', 'Fast Area', 'STO BELUM TERDATA'] as $group) {
                    foreach (['all', 'included', 'excluded', 'not_excluded', 'mapping'] as $state) {
                        $data = app(TicketExcludeMonitoringService::class)->dashboard($user, [
                            'matrix_region' => $region, 'matrix_group' => $group, 'exclude_state' => $state,
                        ]);
                        $this->assertFalse($data['sourceUnavailable']);
                        $this->assertSame($data['tickets']->count(), $data['tickets']->total(), 'Every fixture fits on one page, so its pagination total must exactly match SQL-filtered rows.');
                    }
                }
            }
            foreach (['gamas', 'preman', 'infracare'] as $kind) {
                foreach (['', 'non_material', 'temporer'] as $reason) {
                    $data = app(TicketExcludeMonitoringService::class)->dashboard($user, ['detail_kind' => $kind, 'reason' => $reason]);
                    $this->assertFalse($data['sourceUnavailable']);
                    $this->assertSame($data['tickets']->count(), $data['tickets']->total());
                }
            }
        }
    }

    public function test_approval_list_uses_counts_without_loading_photo_records(): void
    {
        $lop = QeLop::firstOrFail();
        QeEvidence::create(['qe_lop_id' => $lop->getKey(), 'step' => 'PROGRESS', 'category' => 'progress', 'type' => 'PHOTO', 'file_path' => 'audit.jpg', 'uploaded_by' => $this->super->getKey(), 'status' => 'pending']);
        $data = app(EvidenceApprovalService::class)->indexData($this->super, []);
        $row = $data['lops']->first();
        $this->assertSame(1, $row->approval_summary['pending']);
        $this->assertFalse($row->relationLoaded('evidences'), 'Photo models belong on the review page, not the approval index.');
    }

    public function test_performance_audit_command_reads_metadata_without_writing_to_either_database(): void
    {
        $connections = [DB::connection(), DB::connection('mysql_dompis')];
        foreach ($connections as $connection) {
            $connection->enableQueryLog();
            $connection->flushQueryLog();
        }
        $this->artisan('dompis:audit-performance', ['--source' => true])->expectsOutputToContain('Audit read-only')->assertSuccessful();
        foreach ($connections as $connection) {
            foreach ($connection->getQueryLog() as $query) {
                $this->assertDoesNotMatchRegularExpression('/^\s*(insert|update|delete|alter|create|drop|truncate|replace)\b/i', $query['query']);
            }
        }
    }

    public function test_source_read_has_mysql_execution_budget_and_preserves_bindings_without_connecting(): void
    {
        config()->set('incident-monitoring.query_timeout_ms', 8000);
        $connection = new class(new \PDO('sqlite::memory:'), 'audit', '', ['driver' => 'mysql']) extends MySqlConnection
        {
            public function isMaria(): bool
            {
                return false;
            }
        };
        $log = $connection->pretend(fn () => app(TicketCoverageService::class)->readSource(
            $connection->table('ticket')->select('incident')->where('incident', 'INC-OPEN')->limit(25)
        ));
        $this->assertStringStartsWith('select /*+ MAX_EXECUTION_TIME(8000) */', $log[0]['query']);
        $this->assertSame(['INC-OPEN'], $log[0]['bindings']);
    }

    public function test_mariadb_limit_is_per_select_and_does_not_use_unsupported_mysql_hint(): void
    {
        config()->set('incident-monitoring.query_timeout_ms', 8500);
        $connection = new class(new \PDO('sqlite::memory:'), 'audit', '', ['driver' => 'mysql']) extends MySqlConnection
        {
            public function isMaria(): bool
            {
                return true;
            }
        };
        $log = $connection->pretend(fn () => app(TicketCoverageService::class)->readSource(
            $connection->table('ticket')->select('incident')->where('incident', 'INC-OPEN')->limit(25)
        ));
        $this->assertStringStartsWith('SET STATEMENT max_statement_time=8.500 FOR select ', $log[0]['query']);
        $this->assertSame(['INC-OPEN'], $log[0]['bindings']);
    }
}
