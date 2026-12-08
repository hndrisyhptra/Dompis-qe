<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Branch;
use App\Models\IncidentExclude;
use App\Models\QeEvidence;
use App\Models\QeLop;
use App\Models\ServiceArea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\InteractsWithIncidentTickets;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use InteractsWithIncidentTickets, RefreshDatabase;

    public function test_dashboard_is_only_available_to_admin_and_super_admin(): void
    {
        $admin = User::factory()->role(UserRole::ADMIN->value)->create();
        $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN->value)->create();
        $technician = User::factory()->role(UserRole::TEKNISI->value)->create();
        $manager = User::factory()->role(UserRole::MANAGER->value)->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        $this->actingAs($superAdmin)->get(route('dashboard'))->assertOk();
        $this->actingAs($technician)->get(route('dashboard'))->assertForbidden();
        $this->actingAs($manager)->get(route('dashboard'))->assertForbidden();

        $this->actingAs($technician)->getJson(route('dashboard.incident-coverage'))->assertForbidden();
        $this->actingAs($manager)->getJson(route('dashboard.incident-coverage'))->assertForbidden();
        $this->actingAs($admin)->getJson(route('dashboard.incident-coverage'))->assertOk();
        $this->actingAs($superAdmin)->getJson(route('dashboard.incident-coverage'))->assertOk();
    }

    public function test_admin_dashboard_contains_all_lops_from_their_branch_only(): void
    {
        $sidoarjo = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'SURABAYA', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $sidoarjo->id_branch]);
        $otherAdmin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $surabaya->id_branch]);

        $this->makeLop($otherAdmin, 'DASH-SDA', 'SIDOARJO', ihldId: null);
        $this->makeLop($admin, 'DASH-SBY', 'SURABAYA', ihldId: 'IHLD-SBY');

        $this->actingAs($admin)
            ->get(route('dashboard', ['region' => 'REGION BALNUS']))
            ->assertOk()
            ->assertSee('Memuat ringkasan aktivitas…')
            ->assertViewHas('stats', fn (array $stats) => $stats['total'] === 1
                && $stats['missing_ihld'] === 1);

        $this->get(route('dashboard.monitoring-summary', ['region' => 'REGION BALNUS']))
            ->assertOk()
            ->assertViewHas('monitoring', fn (array $monitoring) => $monitoring['rows']->count() === 1
                && $monitoring['rows']->first()['name'] === 'SIDOARJO'
                && $monitoring['rows']->first()['total_lops'] === 1);
    }

    public function test_admin_dashboard_exposes_capture_control_next_to_program_filter(): void
    {
        $sidoarjo = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $sidoarjo->id_branch]);
        $this->makeLop($admin, 'CAPTURE-SDA', 'SIDOARJO');

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee("dashboardRegionCapture('SIDOARJO', '#dashboard-program-matrix')", false)
            ->assertSeeInOrder(['Monitoring Wilayah', 'dashboard-program-image-format', 'Pilih Program'], false)
            ->assertSee('id="dashboard-program-matrix"', false)
            ->assertSee('dashboard-program-image-format', false)
            ->assertSee('Capture', false);
    }

    public function test_admin_without_branch_sees_safe_empty_dashboard(): void
    {
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => null]);
        $this->makeLop($admin, 'DASH-NO-BRANCH', 'SIDOARJO');

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Scope akun belum dikonfigurasi')
            ->assertViewHas('scopeWarning', true)
            ->assertViewHas('stats', fn (array $stats) => $stats['total'] === 0);
    }

    public function test_super_admin_filters_update_all_dashboard_totals(): void
    {
        Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        Branch::create(['code' => 'SBY', 'name' => 'SURABAYA', 'region' => 'REGION JATIM']);
        Branch::create(['code' => 'DPS', 'name' => 'DENPASAR', 'region' => 'REGION BALNUS']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create();
        $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN->value)->create();

        $target = $this->makeLop($admin, 'DASH-TARGET', 'SIDOARJO', 'recovery', 'draft', null);
        $this->makeLop($admin, 'DASH-JATIM-OTHER', 'SURABAYA', 'preventive', 'completed', 'IHLD-1');
        $this->makeLop($admin, 'DASH-BALNUS', 'DENPASAR', 'recovery', 'draft', null);

        QeEvidence::create([
            'qe_lop_id' => $target->id_qe_lops,
            'uploaded_by' => $admin->id_user,
            'step' => 'PROGRESS',
            'type' => 'PHOTO',
            'category' => 'progress',
            'file_path' => 'evidences/dashboard.jpg',
            'status' => 'pending',
        ]);

        $this->actingAs($superAdmin)
            ->get(route('dashboard', ['region' => 'REGION JATIM']))
            ->assertOk()
            ->assertViewHas('stats', fn (array $stats) => $stats['total'] === 2
                && $stats['missing_ihld'] === 1);

        $this->get(route('dashboard.monitoring-summary', ['region' => 'REGION JATIM']))
            ->assertOk()
            ->assertViewHas('monitoring', fn (array $monitoring) => $monitoring['rows']->sum('total_lops') === 2
                && ! $monitoring['rows']->contains('name', 'DENPASAR'));

        $this->get(route('dashboard', [
            'region' => 'REGION JATIM',
            'branch' => 'SIDOARJO',
            'program' => 'recovery',
            'status' => 'draft',
        ]))
            ->assertOk()
            ->assertViewHas('stats', fn (array $stats) => $stats['total'] === 1
                && $stats['active'] === 1
                && $stats['missing_ihld'] === 1);

        $this->get(route('dashboard.monitoring-summary', [
            'region' => 'REGION JATIM',
            'branch' => 'SIDOARJO',
            'program' => 'recovery',
            'status' => 'draft',
        ]))->assertOk()->assertViewHas('monitoring', fn (array $monitoring) => $monitoring['rows']->sum('total_lops') === 1
                && $monitoring['stats']['activities'] === 2);
    }

    public function test_matrix_breaks_down_region_branch_program_and_pipeline_values(): void
    {
        $sidoarjo = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        Branch::create(['code' => 'SBY', 'name' => 'SURABAYA', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $sidoarjo->id_branch]);
        $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN->value)->create();
        $technician = User::factory()->role(UserRole::TEKNISI->value)->create();

        $assigned = $this->makeLop($admin, 'MATRIX-ASSIGNED', 'SIDOARJO', 'recovery', 'assigned');
        $assigned->assignments()->create([
            'technician_id' => $technician->id_user,
            'assigned_by' => $admin->id_user,
            'assigned_at' => now(),
            'status' => 'active',
        ]);
        $this->makeLop($admin, 'MATRIX-REVIEW', 'SIDOARJO', 'recovery', 'waiting_approval');
        $completed = $this->makeLop($admin, 'MATRIX-COMPLETE', 'SIDOARJO', 'preventive', 'completed');
        $completed->assignments()->create([
            'technician_id' => $technician->id_user,
            'assigned_by' => $admin->id_user,
            'assigned_at' => now(),
            'status' => 'active',
        ]);
        $this->makeLop($admin, 'MATRIX-DRAFT', 'SIDOARJO', 'relok_utilitas', 'draft');
        $this->makeLop($admin, 'MATRIX-SBY', 'SURABAYA', 'preventive', 'completed');

        $assertMatrix = function (array $regions, bool $includeSurabaya): bool {
            $jatim = collect($regions)->firstWhere('name', 'REGION JATIM');
            $sidoarjo = collect($jatim['branches'])->firstWhere('name', 'SIDOARJO');
            $recovery = collect($sidoarjo['program'])->firstWhere('value', 'recovery');

            return $sidoarjo['summary']['total'] === 4
                && $sidoarjo['summary']['assigned'] === 1
                && $sidoarjo['summary']['in_review'] === 1
                && $sidoarjo['summary']['complete'] === 1
                && $sidoarjo['summary']['sdh_close'] === 1
                && $sidoarjo['summary']['blm_close'] === 3
                && $sidoarjo['summary']['percentage'] === 25
                && $sidoarjo['summary']['pipeline']['draft'] === 1
                && $sidoarjo['summary']['pipeline']['assigned'] === 1
                && $recovery['total'] === 2
                && $recovery['assigned'] === 1
                && $recovery['in_review'] === 1
                && $recovery['sdh_close'] === 0
                && $recovery['blm_close'] === 2
                && $includeSurabaya === collect($jatim['branches'])->contains('name', 'SURABAYA');
        };

        $this->actingAs($superAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Monitoring Wilayah')
            ->assertSee('Ringkasan performa', false)
            ->assertSee('Branch / Program', false)
            ->assertSee('BLM MAPPING', false)
            ->assertSee('SDH MAPPING', false)
            ->assertSee('SDH Close', false)
            ->assertSee('BLM Close', false)
            ->assertSee('bg-sky-50 px-2 py-2', false)
            ->assertSee('bg-ink-100 px-2 py-2', false)
            ->assertSee('rowspan="2" class="sticky left-0 z-10 whitespace-nowrap', false)
            ->assertSee('>CLOSE</th>', false)
            ->assertSee('>TOTAL</th>', false)
            ->assertDontSee('border-t-4 border-t-amber-500 border-r-2 border-r-amber-200')
            ->assertDontSee('border-t-4 border-t-blue-500 border-r-2 border-r-blue-200')
            ->assertDontSee('border-t-4 border-t-violet-500 border-r-2 border-r-violet-200')
            ->assertDontSee('border-t-4 border-t-emerald-500 border-r-2 border-r-emerald-200')
            ->assertViewHas('pipelineStatuses', function ($statuses): bool {
                $labels = collect($statuses)->pluck('label')->all();

                return array_search('Rejected', $labels, true) === array_search('Completed', $labels, true) - 1;
            })
            ->assertViewHas('blmCloseStatuses', fn ($statuses) => collect($statuses)->count() === 7
                && collect($statuses)->doesntContain('value', 'completed'))
            ->assertViewHas('closeStatus', fn (array $status) => $status['value'] === 'completed')
            ->assertSee('branchOpen', false)
            ->assertViewHas('matrixRegions', fn (array $regions) => $assertMatrix($regions, true));

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('matrixRegions', [])
            ->assertViewHas('serviceAreaStatusGroups', fn (array $groups) => collect($groups)->sum('unmapped_lops') === 4);
    }

    public function test_service_area_matrix_groups_sto_rows_by_name_and_stays_collapseable(): void
    {
        $surabaya = Branch::create(['code' => 'SBY', 'name' => 'SURABAYA', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $surabaya->id_branch]);

        ServiceArea::create(['workzone' => 'ABT', 'name' => 'SUMENEP', 'branch_id' => $surabaya->id_branch]);
        ServiceArea::create(['workzone' => 'ABU', 'name' => 'SUMENEP', 'branch_id' => $surabaya->id_branch]);
        $sampang = ServiceArea::create(['workzone' => 'KPP', 'name' => 'SAMPANG', 'branch_id' => $surabaya->id_branch]);
        ServiceArea::create(['workzone' => 'ZZZ', 'name' => '', 'branch_id' => $surabaya->id_branch]);

        // STO legacy lewat kolom sto dan FK service_area_id harus masuk kelompok yang sama.
        $this->makeLop($admin, 'GROUP-ABT', 'SURABAYA', 'recovery', 'draft')->update(['sto' => 'ABT']);
        $this->makeLop($admin, 'GROUP-ABU', 'SURABAYA', 'preventive', 'completed')->update(['sto' => 'ABU']);
        $this->makeLop($admin, 'GROUP-KPP', 'SURABAYA', 'recovery', 'assigned')->update(['service_area_id' => $sampang->id_service_area]);
        $this->makeLop($admin, 'GROUP-ZZZ', 'SURABAYA', 'recovery', 'waiting_approval')->update(['sto' => 'ZZZ']);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('openGroups', false)
            ->assertSee('Lipat semua', false)
            ->assertSee('data-capture-expand', false)
            ->assertSee('Pengelompokan berdasarkan nama Service Area')
            ->assertViewHas('isBranchAdmin', true)
            ->assertViewHas('serviceAreaStatusGroups', function (array $groups): bool {
                $sumenep = collect($groups)->firstWhere('name', 'SUMENEP');

                return $sumenep['summary']['total'] === 2
                    && $sumenep['count'] === count($sumenep['rows'])
                    && count($sumenep['rows']) === 2
                    && collect($groups)->sum(fn (array $group) => $group['summary']['total']) === 4;
            })
            ->assertViewHas('programMatrix', function (array $matrix): bool {
                $groups = collect($matrix['groups'])->keyBy('name');

                return $matrix['dimension'] === 'service_area'
                    && collect($matrix['rows'])->every(fn (array $row) => $row['group'] !== null)
                    && count($matrix['rows']) === 4
                    // SAMPANG harus mendahului SUMENEP agar satu kelompok selalu berdekatan.
                    && collect($matrix['groups'])->pluck('name')->search('SAMPANG')
                        < collect($matrix['groups'])->pluck('name')->search('SUMENEP')
                    && $groups['SUMENEP']['count'] === 2
                    && $groups['SUMENEP']['summary']['total'] === 2
                    && $groups['SUMENEP']['summary']['complete'] === 1
                    && $groups['SUMENEP']['summary']['percentage'] === 50
                    && count($groups['SUMENEP']['rows']) === 2
                    && $groups['SAMPANG']['count'] === 1
                    && $groups['SAMPANG']['summary']['assigned'] === 1
                    && $groups['STO TANPA NAMA']['count'] === 1
                    && collect($matrix['groups'])->sum(fn (array $group) => $group['summary']['total']) === $matrix['summary']['total'];
            });
    }

    public function test_matrix_drill_down_returns_matching_lops_without_leaking_other_admin_scope(): void
    {
        $sidoarjo = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        Branch::create(['code' => 'SBY', 'name' => 'SURABAYA', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $sidoarjo->id_branch]);

        $target = $this->makeLop($admin, 'DRILL-SDA', 'SIDOARJO', 'recovery', 'waiting_approval');
        $this->makeLop($admin, 'DRILL-SBY', 'SURABAYA', 'recovery', 'waiting_approval');
        $this->makeLop($admin, 'DRILL-OTHER', 'SIDOARJO', 'preventive', 'draft');

        $this->actingAs($admin)
            ->getJson(route('dashboard.matrix-lops', [
                'branch' => 'SIDOARJO',
                'program' => 'recovery',
                'status' => 'waiting_approval',
            ]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.incident', 'DRILL-SDA')
            ->assertJsonPath('data.0.detail_url', route('lop.detail', $target, false))
            ->assertJsonMissing(['incident' => 'DRILL-SBY']);
        $this->get(route('lop.detail', $target))->assertOk()->assertViewIs('lop.detail')
            ->assertSee('Project DRILL-SDA')->assertDontSee('Project DRILL-SBY');
    }

    public function test_matrix_drill_down_not_complete_metric_returns_only_unclosed_lops(): void
    {
        $sidoarjo = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $sidoarjo->id_branch]);

        $this->makeLop($admin, 'DRILL-CLOSED', 'SIDOARJO', 'preventive', 'completed');
        $this->makeLop($admin, 'DRILL-OPEN-DRAFT', 'SIDOARJO', 'preventive', 'draft');
        $this->makeLop($admin, 'DRILL-OPEN-REVIEW', 'SIDOARJO', 'preventive', 'waiting_approval');

        $this->actingAs($admin)
            ->getJson(route('dashboard.matrix-lops', [
                'branch' => 'SIDOARJO',
                'program' => 'preventive',
                'metric' => 'not_complete',
            ]))
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonMissing(['incident' => 'DRILL-CLOSED']);

        $this->getJson(route('dashboard.matrix-lops', [
            'branch' => 'SIDOARJO',
            'program' => 'preventive',
            'metric' => 'complete',
        ]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.incident', 'DRILL-CLOSED');
    }

    public function test_dashboard_date_period_filters_summary_and_matrix_details_by_reported_date(): void
    {
        $branch = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $branch->id_branch]);
        $inside = $this->makeLop($admin, 'DATE-IN', 'SIDOARJO');
        $outside = $this->makeLop($admin, 'DATE-OUT', 'SIDOARJO');
        $inside->update(['reported_date' => '2026-12-05']);
        $outside->update(['reported_date' => '2026-11-30']);

        $this->actingAs($admin)
            ->get(route('dashboard', ['period' => 'range', 'date_from' => '2026-12-01', 'date_to' => '2026-12-08']))
            ->assertOk()
            ->assertSee('Filter Dashboard')
            ->assertSee('Tanggal laporan dari')
            ->assertSee('Tanggal laporan sampai')
            ->assertDontSee('Periode laporan</h2>')
            ->assertViewHas('stats', fn (array $stats) => $stats['total'] === 1)
            ->assertViewHas('filters', fn (array $filters) => $filters['period'] === 'range'
                && $filters['date_from'] === '2026-12-01'
                && $filters['date_to'] === '2026-12-08');

        $this->getJson(route('dashboard.matrix-lops', [
            'period' => 'range', 'date_from' => '2026-12-01', 'date_to' => '2026-12-08',
            'branch' => 'SIDOARJO', 'program' => 'recovery',
        ]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.incident', 'DATE-IN');
    }

    public function test_application_hides_lops_before_reported_date_floor_and_without_reported_date(): void
    {
        config()->set('incident-monitoring.reported_from', '2026-09-01');
        $branch = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $branch->id_branch]);
        $recent = $this->makeLop($admin, 'FLOOR-RECENT', 'SIDOARJO');
        $old = $this->makeLop($admin, 'FLOOR-OLD', 'SIDOARJO');
        $unknown = $this->makeLop($admin, 'FLOOR-UNKNOWN', 'SIDOARJO');
        DB::table('qe_lops')->where('id_qe_lops', $recent->getKey())->update(['reported_date' => '2026-09-01']);
        DB::table('qe_lops')->where('id_qe_lops', $old->getKey())->update(['reported_date' => '2026-08-31']);
        DB::table('qe_lops')->where('id_qe_lops', $unknown->getKey())->update(['reported_date' => null]);

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('stats', fn (array $stats) => $stats['total'] === 1);

        $this->get(route('lop.detail', $old))->assertNotFound();
        $this->get(route('lop.detail', $unknown))->assertNotFound();
        $this->assertSame(3, QeLop::withoutGlobalScope(QeLop::REPORTED_DATE_SCOPE)->count());
    }

    public function test_matrix_number_mutes_zero_only_when_requested(): void
    {
        $zero = Blade::render('<x-matrix-number :value="0" title="Zero" mute-zero />');
        $positive = Blade::render('<x-matrix-number :value="3" title="Three" mute-zero />');
        $plain = Blade::render('<x-matrix-number :value="0" title="Plain" />');

        $this->assertStringContainsString('text-slate-400', $zero);
        $this->assertStringNotContainsString('<button', $zero);
        $this->assertStringContainsString('Tidak ada LOP', $zero);
        $this->assertStringContainsString('text-slate-900', $positive);
        $this->assertStringContainsString('<button', $positive);
        $this->assertStringNotContainsString('text-slate-400', $plain);
        $this->assertStringContainsString('<button', $plain);
        $this->assertStringContainsString('tabular-nums', $zero);
    }

    public function test_super_admin_dashboard_exposes_region_image_capture(): void
    {
        Branch::create(['code' => 'DPS', 'name' => 'DENPASAR', 'region' => 'REGION BALNUS']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create();
        $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN->value)->create();
        $this->makeLop($admin, 'CAPTURE-BALNUS', 'DENPASAR');

        $this->actingAs($superAdmin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee("dashboardRegionCapture('REGION BALNUS')", false)
            ->assertSee('data-capture-ignore', false)
            ->assertSee('data-capture-full-label', false)
            ->assertSee('mt-0.5 text-[9px] font-semibold text-emerald-600 dark:text-emerald-400', false)
            ->assertSeeInOrder(['Ringkasan performa', 'region-image-format-0'], false)
            ->assertSee('Capture', false)
            ->assertSee('JPG / JPEG', false);
    }

    public function test_status_tab_exposes_capture_controls_for_each_region_matrix(): void
    {
        Branch::create(['code' => 'DPS', 'name' => 'DENPASAR', 'region' => 'REGION BALNUS']);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create();
        $this->makeLop($admin, 'CAPTURE-STATUS', 'DENPASAR');

        $this->actingAs($admin)->get(route('dashboard', ['tab' => 'status']))
            ->assertOk()
            ->assertSee('dashboardRegionCapture(', false)
            ->assertSee('Capture', false)
            ->assertSee('JPG / JPEG', false);
    }

    public function test_status_matrix_shows_only_without_exclude_incidents_by_branch(): void
    {
        $this->fakeIncidentTickets([]);
        $branch = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        $serviceArea = ServiceArea::create(['workzone' => 'SDA-AREA', 'name' => 'SDA-AREA', 'branch_id' => $branch->id_branch]);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $branch->id_branch]);

        foreach (['INC-OPEN', 'INC-USED', 'INC-EXCLUDED'] as $incident) {
            DB::connection('mysql_dompis')->table('ticket')->insert([
                'incident' => $incident,
                'jenis_tiket_2' => 'GAMAS GPON',
                'workzone' => 'SDA-AREA',
                'reported_date' => now('Asia/Jakarta')->toDateString(),
            ]);
        }
        $this->makeLop($admin, 'INC-USED', 'SIDOARJO');
        IncidentExclude::create([
            'incident' => 'INC-EXCLUDED',
            'keterangan_exclude' => 'non_material',
            'created_by' => $admin->id_user,
        ]);

        $this->actingAs($admin)->get(route('dashboard', ['tab' => 'status']))
            ->assertOk()
            ->assertSee('BLM MAPPING', false)
            ->assertSee('SDH MAPPING', false)
            ->assertSee('SDH Close', false)
            ->assertSee('BLM Close', false)
            ->assertSee('>CLOSE</th>', false)
            ->assertSee('>TOTAL</th>', false)
            ->assertDontSee('border-t-4 border-t-amber-500 border-r-2 border-r-amber-200')
            ->assertDontSee('border-t-4 border-t-blue-500 border-r-2 border-r-blue-200')
            ->assertDontSee('border-t-4 border-t-violet-500 border-r-2 border-r-violet-200')
            ->assertDontSee('border-t-4 border-t-emerald-500 border-r-2 border-r-emerald-200')
            ->assertSee('href="'.str_replace('&', '&amp;', route('incident-monitoring.tickets', ['branch' => $branch->id_branch, 'service_area' => $serviceArea->id_service_area, 'usage' => 'without_lop'])).'"', false)
            ->assertSee('data-incident-count-service-area="'.$serviceArea->id_service_area.'"', false)
            ->assertSee('data-incident-count-group', false)
            ->assertViewHas('incidentCountsAvailable', true)
            ->assertViewHas('incidentCoverageEndpoint', route('dashboard.incident-coverage', [], false))
            ->assertViewHas('serviceAreaStatusGroups', function (array $groups): bool {
                $unmapped = collect($groups)->firstWhere('name', 'STO BELUM TERDATA');
                $sdaArea = collect($groups)->firstWhere('name', 'SDA-AREA');

                return $sdaArea['without_exclude'] === null
                    && $sdaArea['summary']['sdh_close'] === 0
                    && $sdaArea['summary']['blm_close'] === 0
                    && $unmapped['count'] === 0
                    && $unmapped['unmapped_lops'] === 1;
            })
            ->assertViewHas('matrixRegions', []);
    }

    public function test_incident_coverage_endpoint_returns_without_exclude_counts_by_branch_and_service_area(): void
    {
        $this->fakeIncidentTickets([]);
        $branch = Branch::create(['code' => 'SDA', 'name' => 'SIDOARJO', 'region' => 'REGION JATIM']);
        $serviceArea = ServiceArea::create(['workzone' => 'SDA-AREA', 'name' => 'SDA-AREA', 'branch_id' => $branch->id_branch]);
        $admin = User::factory()->role(UserRole::ADMIN->value)->create(['branch_id' => $branch->id_branch]);

        foreach (['INC-OPEN', 'INC-USED', 'INC-EXCLUDED'] as $incident) {
            DB::connection('mysql_dompis')->table('ticket')->insert([
                'incident' => $incident,
                'jenis_tiket_2' => 'GAMAS GPON',
                'workzone' => 'SDA-AREA',
                'reported_date' => now('Asia/Jakarta')->toDateString(),
            ]);
        }
        DB::connection('mysql_dompis')->table('ticket')->insert([
            'incident' => 'INC-OLD',
            'jenis_tiket_2' => 'GAMAS GPON',
            'workzone' => 'SDA-AREA',
            'reported_date' => now('Asia/Jakarta')->subDay()->toDateString(),
        ]);
        $this->makeLop($admin, 'INC-USED', 'SIDOARJO');
        IncidentExclude::create([
            'incident' => 'INC-EXCLUDED',
            'keterangan_exclude' => 'non_material',
            'created_by' => $admin->id_user,
        ]);

        $this->actingAs($admin)->getJson(route('dashboard.incident-coverage', [
            'period' => 'range',
            'date_from' => now('Asia/Jakarta')->toDateString(),
            'date_to' => now('Asia/Jakarta')->toDateString(),
        ]))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('branch.'.$branch->id_branch, 1)
            ->assertJsonPath('service_area.'.$serviceArea->id_service_area, 1);

        $this->getJson(route('dashboard.incident-coverage', ['period' => 'all']))
            ->assertOk()
            ->assertJsonPath('branch.'.$branch->id_branch, 2)
            ->assertJsonPath('service_area.'.$serviceArea->id_service_area, 2);
    }

    private function makeLop(
        User $creator,
        string $incident,
        string $branch,
        string $program = 'recovery',
        string $status = 'draft',
        ?string $ihldId = 'IHLD-TEST',
    ): QeLop {
        return QeLop::create([
            'incident' => $incident,
            'nama_lop' => "Project {$incident}",
            'program_type' => $program,
            'branch' => $branch,
            'status_lop' => $status,
            'ihld_id' => $ihldId,
            'created_by' => $creator->id_user,
        ]);
    }
}
