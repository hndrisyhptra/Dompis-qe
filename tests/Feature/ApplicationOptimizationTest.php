<?php

namespace Tests\Feature;

use App\Jobs\ProcessBoqImport;
use App\Models\Branch;
use App\Models\Designator;
use App\Models\DesignatorPackagePrice;
use App\Models\DesignatorType;
use App\Models\Package;
use App\Models\QeEvidence;
use App\Models\QeImportBatch;
use App\Models\QeLop;
use App\Models\QeMaterialReservationItem;
use App\Models\User;
use App\Services\BoqImportService;
use App\Services\BoqService;
use App\Services\DataBoqExportService;
use App\Services\EvidenceApprovalService;
use App\Services\MaterialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\TestCase;

class ApplicationOptimizationTest extends TestCase
{
    use RefreshDatabase;

    private function reportFixture(int $count = 35): array
    {
        $super = User::factory()->role('SUPER_ADMIN')->create();
        $branch = Branch::create(['code' => 'ALL-PERF', 'name' => 'ALL PERF', 'region' => 'REGION JATIM']);
        $tech = User::factory()->role('TEKNISI')->create();
        $type = DesignatorType::where('code', 'MATERIAL')->firstOrFail();
        $package = Package::create(['code' => 'Paket-5', 'name' => 'Performance package']);
        $items = collect(range(1, 3))->map(fn ($n) => Designator::create(['code' => 'M-ALL-PERF-'.$n, 'item_name' => 'Performance item '.$n, 'unit' => 'm', 'designator_type_id' => $type->getKey()]));
        DesignatorPackagePrice::create(['designator_id' => $items[0]->getKey(), 'package_id' => $package->getKey(), 'price' => 100]);
        DesignatorPackagePrice::create(['designator_id' => $items[1]->getKey(), 'package_id' => $package->getKey(), 'price' => 0]);
        foreach (range(1, $count) as $i) {
            $lop = QeLop::create(['incident' => 'ALL-PERF-'.$i, 'nama_lop' => sprintf('Performance %03d', $i), 'program_type' => 'recovery', 'status_lop' => 'completed', 'branch_id' => $branch->getKey(), 'branch' => $branch->name, 'package_id' => $package->getKey(), 'created_by' => $super->getKey()]);
            $reservation = $lop->materialReservation()->create(['technician_id' => $tech->getKey(), 'status' => 'submitted', 'submitted_at' => now()]);
            foreach ($items as $j => $item) {
                $reservation->items()->create(['designator_id' => $item->getKey(), 'qty' => 10, 'qty_actual' => [null, 0, 12][$j]]);
            }
        }
        $service = app(MaterialReportService::class);
        $filters = $service->normalizeFilters(Request::create('/reports', 'GET', ['package' => $package->getKey()]));

        return [$super, $service, $filters];
    }

    public function test_report_paginates_lops_before_loading_items_and_preserves_grand_totals(): void
    {
        [$user, $service, $filters] = $this->reportFixture();
        $all = $service->perLop($filters, $user, null);
        $retrieved = 0;
        QeMaterialReservationItem::retrieved(function () use (&$retrieved) {
            $retrieved++;
        });
        $paged = $service->perLop($filters, $user, 5);
        $this->assertSame($all['grand'], $paged['grand']);
        $this->assertSame(35, $paged['groups']->total());
        $this->assertCount(5, $paged['groups']);
        $this->assertSame(array_slice($all['groups'], 0, 5), $paged['groups']->items());
        $this->assertSame(15, $retrieved, 'Only items belonging to the visible LOP page may be hydrated.');
    }

    public function test_rekap_aggregates_in_sql_without_hydrating_all_reservation_models(): void
    {
        [$user, $service, $filters] = $this->reportFixture();
        $all = $service->rekap($filters, $user, null);
        $retrieved = 0;
        QeMaterialReservationItem::retrieved(function () use (&$retrieved) {
            $retrieved++;
        });
        $paged = $service->rekap($filters, $user, 2);
        $this->assertSame($all['grand'], $paged['grand']);
        $this->assertSame(3, $paged['rows']->total());
        $this->assertSame(array_slice($all['rows'], 0, 2), $paged['rows']->items());
        $this->assertSame(0, $retrieved, 'Rekap must aggregate quantities in SQL instead of loading every item model.');
    }

    public function test_data_boq_export_batches_prices_instead_of_fetching_them_for_every_lop(): void
    {
        [$user] = $this->reportFixture();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $rows = iterator_to_array(app(DataBoqExportService::class)->rows($user));
        $priceReads = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "designator_package_prices"'))->count();
        $this->assertCount(105, $rows);
        $this->assertLessThanOrEqual(2, $priceReads, 'One export chunk must reuse one price batch, not issue a price query per LOP/item.');
    }

    public function test_finished_boq_job_is_idempotent_and_queue_visibility_outlives_job_timeout(): void
    {
        $user = User::factory()->role('SUPER_ADMIN')->create();
        $batch = QeImportBatch::create(['uuid' => 'done-boq-perf', 'type' => 'boq', 'status' => 'completed', 'disk' => 'local', 'file_path' => 'missing.xlsx', 'original_name' => 'missing.xlsx', 'uploaded_by' => $user->getKey()]);
        $service = Mockery::mock(BoqImportService::class);
        $service->shouldNotReceive('process');
        $job = new ProcessBoqImport($batch->getKey());
        $job->handle($service);
        $this->assertTrue($job->failOnTimeout);
        $this->assertGreaterThan($job->timeout, config('queue.connections.database.retry_after'));
        $this->assertGreaterThan($job->timeout, config('queue.connections.redis.retry_after'));
        $this->assertSame('completed', $batch->fresh()->status);
    }

    public function test_edit_boq_preserves_complete_legacy_service_snapshot_without_repricing_or_retry_failure(): void
    {
        [$user] = $this->reportFixture(1);
        $lop = QeLop::firstOrFail();
        $lop->update(['status_lop' => 'progress', 'budget_type' => 'OPEX']);
        $material = Designator::where('code', 'M-ALL-PERF-1')->firstOrFail();
        $service = Designator::create(['code' => 'J-CO-OF', 'item_name' => 'Master name changed', 'unit' => 'unit', 'designator_type_id' => DesignatorType::where('code', 'JASA')->value('id_designator_type')]);
        $boq = $lop->boq()->create(['source' => 'import', 'status' => 'ready', 'item_count' => 2, 'grand_total' => 125, 'created_by' => $user->getKey()]);
        foreach ([[$material, 'MATERIAL', 'Stored material', 1, 100, 100], [$service, 'JASA', 'Historical service description', 2.5, 10, 25]] as [$item, $type, $name, $qty, $price, $total]) {
            $boq->items()->create(['designator_id' => $item->getKey(), 'designator_code' => $item->code, 'item_name' => $name, 'unit' => 'old-unit', 'type' => $type, 'qty' => $qty, 'unit_price' => $price, 'total_price' => $total]);
        }
        app(BoqService::class)->save($lop->fresh(), [['designator_id' => $material->getKey(), 'qty' => 2, 'unit_price' => 100]], null, $user);
        $legacy = $boq->fresh()->items()->where('designator_id', $service->getKey())->firstOrFail();
        $this->assertSame('Historical service description', $legacy->item_name);
        $this->assertSame('old-unit', $legacy->unit);
        $this->assertSame('2.500', $legacy->qty);
        $this->assertSame(25.0, (float) $legacy->total_price);
        $this->assertSame(225.0, (float) $boq->fresh()->grand_total);
        $this->assertSame(2, $boq->fresh()->items()->count());
    }

    public function test_lop_and_user_dialogs_load_on_demand_and_keep_backend_authorization(): void
    {
        [$super] = $this->reportFixture(2);
        $lop = QeLop::firstOrFail();
        $admin = User::factory()->role('ADMIN')->create(['admin_scope_type' => 'branch', 'branch_id' => $lop->branch_id]);
        $lop->update(['status_lop' => 'progress', 'created_by' => $admin->getKey()]);
        $response = $this->actingAs($admin)->get(route('lop.index'))->assertOk();
        $response->assertSee('data-lazy-modal-url', false)->assertDontSee('id="lop-tracking-'.$lop->getKey().'"', false);
        $this->get(route('lop.modal', [$lop, 'tracking']))->assertOk()->assertSee('id="lop-tracking-'.$lop->getKey().'"', false);
        $this->get(route('lop.modal', [$lop, 'assign', 'return_url' => route('lop.index', ['q' => 'ALL-PERF'])]))->assertOk()
            ->assertSee(route('lop.index', ['q' => 'ALL-PERF']), false);
        $outside = User::factory()->role('ADMIN')->create(['admin_scope_type' => null, 'branch_id' => null]);
        foreach (['detail', 'tracking', 'assign', 'request-letter'] as $kind) {
            $this->actingAs($outside)->get(route('lop.modal', [$lop, $kind]))->assertForbidden();
        }
        $this->actingAs($super)->get(route('users.index'))->assertOk()
            ->assertDontSee('id="edit-user-modal-'.$admin->getKey().'"', false);
        $this->get(route('users.edit-modal', $admin))->assertOk()->assertSee('id="edit-user-modal-'.$admin->getKey().'"', false);
        $this->actingAs($outside)->get(route('users.edit-modal', $super))->assertForbidden();
    }

    public function test_data_lop_index_loads_supporting_documents_without_loading_work_photo_records_or_material_models(): void
    {
        [$super] = $this->reportFixture(1);
        $lop = QeLop::firstOrFail();
        foreach (['progress', 'after', 'insera'] as $category) {
            QeEvidence::create(['qe_lop_id' => $lop->getKey(), 'step' => $category === 'insera' ? 'BEFORE' : strtoupper($category), 'category' => $category, 'type' => 'PHOTO', 'file_path' => 'performance.jpg', 'uploaded_by' => $super->getKey(), 'status' => 'pending']);
        }
        $row = $this->actingAs($super)->get(route('data-lops.index'))->assertOk()->viewData('lops')->first();
        $this->assertSame(3, (int) $row->materialReservation->items_count);
        $this->assertFalse($row->materialReservation->relationLoaded('items'));
        $this->assertSame(['insera'], $row->evidences->map(fn ($evidence) => $evidence->category->value)->all());
    }

    public function test_sql_report_totals_preserve_date_boundaries_missing_prices_and_archived_designators(): void
    {
        [$user, $service, $filters] = $this->reportFixture(4);
        foreach (QeLop::orderBy('id_qe_lops')->get() as $i => $lop) {
            $lop->materialReservation->update(['submitted_at' => ['2026-11-30 23:59:59', '2026-12-01 00:00:00', '2026-12-01 23:59:59', '2026-12-02 00:00:00'][$i]]);
        }
        Designator::where('code', 'M-ALL-PERF-1')->firstOrFail()->delete();
        $filters['date_from'] = $filters['date_to'] = '2026-12-01';
        foreach ([true, false] as $priced) {
            if (! $priced) {
                $filters['package'] = null;
            }
            $all = $service->perLop($filters, $user, null);
            $paged = $service->perLop($filters, $user, 1);
            $rekap = $service->rekap($filters, $user, null);
            $this->assertSame(2, $all['grand']['lop_count']);
            $this->assertSame($all['grand'], $paged['grand']);
            $this->assertSame($all['grand'], $rekap['grand']);
            $this->assertSame(2, $all['grand']['not_recapped_count']);
            $this->assertSame($priced ? 1 : 0, $all['grand']['price_missing_count']);
            $this->assertSame(0.0, $rekap['rows'][1]['price'] ?? 0.0);
            $this->assertSame($service->flatten($all, 'boq', 'per_lop'), iterator_to_array($service->flattenRows($all, 'boq', 'per_lop'), false));
        }
    }

    public function test_approval_widget_uses_one_grouped_scan_and_excludes_request_letters(): void
    {
        [$user] = $this->reportFixture(4);
        $lops = QeLop::orderBy('id_qe_lops')->get();
        foreach ([['pending', 'approved'], ['approved', 'approved'], ['rejected', 'approved'], []] as $i => $statuses) {
            foreach ($statuses as $status) {
                $lops[$i]->evidences()->create(['step' => 'AFTER', 'type' => 'PHOTO', 'category' => 'after', 'file_path' => 'test.jpg', 'uploaded_by' => $user->getKey(), 'status' => $status]);
            }
            $lops[$i]->evidences()->create(['step' => 'BEFORE', 'type' => 'DOCUMENT', 'category' => 'request_letter', 'file_path' => 'test.pdf', 'uploaded_by' => $user->getKey(), 'status' => 'pending']);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $method = new \ReflectionMethod(EvidenceApprovalService::class, 'stats');
        $stats = $method->invoke(app(EvidenceApprovalService::class), QeLop::query());
        $this->assertSame(['lop_pending' => 1, 'evidence_pending' => 1, 'lop_approved' => 1, 'evidence_rejected' => 1], $stats);
        $this->assertCount(1, DB::getQueryLog());
    }

    public function test_revoked_boq_uploader_fails_batch_and_late_failure_does_not_replace_completed_result(): void
    {
        $actor = User::factory()->role('TEKNISI')->create();
        $batch = QeImportBatch::create(['uuid' => 'revoked-boq-perf', 'type' => 'boq', 'status' => 'queued', 'disk' => 'local', 'file_path' => 'test.xlsx', 'original_name' => 'test.xlsx', 'uploaded_by' => $actor->getKey()]);
        $service = Mockery::mock(BoqImportService::class);
        $service->shouldNotReceive('process');
        $job = new ProcessBoqImport($batch->getKey());
        try {
            $job->handle($service);
            $this->fail('Revoked actor must not process BOQ.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('izin import BOQ', $exception->getMessage());
        }
        $this->assertSame('failed', $batch->fresh()->status);
        $batch->update(['status' => 'completed', 'error_message' => null]);
        $job->failed(new \RuntimeException('Late failure callback'));
        $this->assertSame('completed', $batch->fresh()->status);
        $this->assertNull($batch->fresh()->error_message);
    }
}
