<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Area;
use App\Models\Branch;
use App\Models\QeLop;
use App\Models\Region;
use App\Models\ServiceArea;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithIncidentTickets;
use Tests\TestCase;

class LopPermissionTest extends TestCase
{
    use InteractsWithIncidentTickets, RefreshDatabase;

    private function seedAreaBranchServiceArea(string $code = 'SDA', string $name = 'SIDOARJO'): void
    {
        $area = Area::updateOrCreate(['code' => '3'], ['name' => 'Area 3', 'is_active' => true]);
        $region = Region::updateOrCreate(['code' => 'JATIM'], ['name' => 'REGION JATIM', 'is_active' => true]);
        $region->update(['area_id' => $area->id_area]);
        $branch = Branch::updateOrCreate(['code' => $code], ['name' => $name, 'region' => 'REGION JATIM', 'region_id' => $region->id_region, 'is_active' => true]);
        ServiceArea::updateOrCreate(['workzone' => $code], ['name' => $name, 'branch_id' => $branch->id_branch, 'region_id' => $region->id_region, 'is_active' => true]);
        // also ensure SBY for other tests
        $branchSby = Branch::updateOrCreate(['code' => 'SBY'], ['name' => 'SURABAYA', 'region' => 'REGION JATIM', 'region_id' => $region->id_region, 'is_active' => true]);
        ServiceArea::updateOrCreate(['workzone' => 'SBY'], ['name' => 'SURABAYA', 'branch_id' => $branchSby->id_branch, 'region_id' => $region->id_region, 'is_active' => true]);
    }

    private function scopedAdmin(string $code = 'SDA', string $name = 'SIDOARJO'): User
    {
        $this->seedAreaBranchServiceArea($code, $name);
        $branch = Branch::query()->where('code', $code)->firstOrFail();

        return User::factory()->role(UserRole::ADMIN->value)->create([
            'admin_scope_type' => 'branch',
            'branch_id' => $branch->id_branch,
        ]);
    }

    public function test_admin_can_create_lop(): void
    {
        $this->fakeIncidentTickets(['LOP-100' => 'GAMAS ODP']);
        $admin = $this->scopedAdmin();

        $response = $this->actingAs($admin)->post(route('lop.store'), [
            'incident' => 'LOP-100',
            'nama_lop' => 'Recovery Jl. Merdeka',
            'program_type' => 'recovery',
            'sto' => 'SDA',
            'branch' => 'SIDOARJO',
            'area' => '3',
            'segment' => 'odp',
            'job_description' => 'Recovery Jl. Merdeka',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('qe_lops', ['incident' => 'LOP-100']);
    }

    public function test_teknisi_cannot_create_lop(): void
    {
        $teknisi = User::factory()->role(UserRole::TEKNISI->value)->create();

        $response = $this->actingAs($teknisi)->post(route('lop.store'), [
            'incident' => 'LOP-101',
            'nama_lop' => 'Recovery Jl. Sudirman',
            'program_type' => 'recovery',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseMissing('qe_lops', ['incident' => 'LOP-101']);
    }

    /**
     * Regression: AssignLopRequest sempat mengecek kolom lama users.id/role
     * (sebelum rename ke id_user/role_id) - lolos lewat LopService langsung
     * (LopWorkflowTest) tapi gagal 500 lewat HTTP karena tidak ada test yang
     * benar-benar submit assign lewat route sampai ditemukan manual.
     */
    public function test_admin_can_assign_technician_via_http(): void
    {
        $admin = $this->scopedAdmin();
        $teknisi = User::factory()->role(UserRole::TEKNISI->value)->create();

        $lop = QeLop::create([
            'incident' => 'LOP-104',
            'nama_lop' => 'Recovery Jl. Braga',
            'program_type' => 'recovery',
            'branch' => 'SIDOARJO',
            'status_lop' => 'draft',
            'created_by' => $admin->id_user,
        ]);

        $response = $this->actingAs($admin)->post(route('lop.assign', $lop), [
            'technician_id' => $teknisi->id_user,
        ]);

        $response->assertRedirect(route('lop.show', $lop));
        $this->assertDatabaseHas('qe_lop_assignments', [
            'qe_lop_id' => $lop->id_qe_lops,
            'technician_id' => $teknisi->id_user,
            'status' => 'active',
        ]);
    }

    public function test_manager_cannot_assign_technician(): void
    {
        // MANAGER hanya broad-visibility (read), bukan admin-level - tidak
        // boleh melakukan aksi assign teknisi (lihat QeLopPolicy::assign()).
        $admin = User::factory()->role(UserRole::ADMIN->value)->create();
        $manager = User::factory()->role(UserRole::MANAGER->value)->create();
        $teknisi = User::factory()->role(UserRole::TEKNISI->value)->create();

        $lop = QeLop::create([
            'incident' => 'LOP-102',
            'nama_lop' => 'Preventive Jl. Thamrin',
            'program_type' => 'preventive',
            'status_lop' => 'draft',
            'created_by' => $admin->id_user,
        ]);

        $response = $this->actingAs($manager)->post(route('lop.assign', $lop), [
            'technician_id' => $teknisi->id_user,
        ]);

        $response->assertForbidden();
    }

    public function test_teknisi_cannot_transition_status_of_lop_not_assigned_to_them(): void
    {
        $admin = User::factory()->role(UserRole::ADMIN->value)->create();
        $teknisi = User::factory()->role(UserRole::TEKNISI->value)->create();

        $lop = QeLop::create([
            'incident' => 'LOP-103',
            'nama_lop' => 'Relok Utilitas Jl. Gatot Subroto',
            'program_type' => 'relok_utilitas',
            'status_lop' => 'assigned',
            'created_by' => $admin->id_user,
        ]);

        $response = $this->actingAs($teknisi)->post(route('lop.transition', $lop), [
            'status' => 'picked_up',
        ]);

        $response->assertForbidden();
    }

    public function test_admin_inbox_only_contains_lops_inside_admin_location_scope(): void
    {
        $adminA = $this->scopedAdmin('SDA', 'SIDOARJO');
        $adminB = $this->scopedAdmin('SBY', 'SURABAYA');
        $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN->value)->create();
        $sdaBranch = Branch::query()->where('code', 'SDA')->firstOrFail();
        $technician = User::factory()->role(UserRole::TEKNISI->value)->create([
            'name' => 'Teknisi Modal Test',
            'branch_id' => $sdaBranch->id_branch,
        ]);

        $lopAdminA = QeLop::create([
            'incident' => 'LOP-ADMIN-A', 'nama_lop' => 'Project Admin A',
            'program_type' => 'recovery', 'status_lop' => 'draft', 'branch' => 'SIDOARJO',
            'created_by' => $adminA->id_user,
        ]);

        $lopAdminB = QeLop::create([
            'incident' => 'LOP-ADMIN-B', 'nama_lop' => 'Project Admin B',
            'program_type' => 'recovery', 'status_lop' => 'assigned', 'branch' => 'SURABAYA',
            'created_by' => $adminB->id_user,
        ]);
        $lopAdminB->assignments()->create([
            'technician_id' => $technician->id_user,
            'assigned_by' => $adminA->id_user,
            'assigned_at' => now(),
            'status' => 'active',
        ]);

        $this->actingAs($adminA)
            ->get(route('lop.index'))
            ->assertOk()
            ->assertSee('LOP-ADMIN-A')
            ->assertDontSee('LOP-ADMIN-B')
            ->assertSee('Assign')
            ->assertSee('Input LOP Baru');

        $this->get(route('lop.modal', [$lopAdminA, 'assign']))->assertOk()->assertSee('Teknisi Modal Test');

        $this->actingAs($superAdmin)
            ->get(route('lop.index'))
            ->assertRedirect(route('data-lops.index'));
    }

    public function test_assign_from_inbox_redirects_back_to_inbox(): void
    {
        $admin = $this->scopedAdmin();
        $technician = User::factory()->role(UserRole::TEKNISI->value)->create();
        $lop = QeLop::create([
            'incident' => 'LOP-ASSIGN-INBOX', 'nama_lop' => 'Assign dari Inbox',
            'program_type' => 'recovery', 'status_lop' => 'draft', 'branch' => 'SIDOARJO',
            'created_by' => $admin->id_user,
        ]);

        $this->actingAs($admin)->post(route('lop.assign', $lop), [
            'technician_id' => $technician->id_user,
            'return_to' => 'index',
        ])->assertRedirect(route('lop.index'));

        $this->assertDatabaseHas('qe_lop_assignments', [
            'qe_lop_id' => $lop->id_qe_lops,
            'technician_id' => $technician->id_user,
            'status' => 'active',
        ]);

        $this->actingAs($admin)->get(route('lop.index'))
            ->assertOk()
            ->assertSee('Detail LOP')
            ->assertSee('Reassign Teknisi')
            ->assertSee('Tracking Riwayat')
            ->assertSee('Review Evidence');
        $this->get(route('lop.modal', [$lop, 'assign']))->assertOk()->assertSee('Hapus Assignment');
    }

    public function test_super_admin_can_assign_any_lop_and_admin_can_assign_within_branch(): void
    {
        $creator = $this->scopedAdmin('SDA', 'SIDOARJO');
        $superAdmin = User::factory()->role(UserRole::SUPER_ADMIN->value)->create();
        $branchAdmin = $this->scopedAdmin('SBY', 'SURABAYA');
        $outsideAdmin = User::factory()->role(UserRole::ADMIN->value)->create();
        $teknisi = User::factory()->role(UserRole::TEKNISI->value)->create();

        $lop = QeLop::create([
            'incident' => 'LOP-POLICY', 'nama_lop' => 'Policy check',
            'program_type' => 'recovery', 'status_lop' => 'draft', 'branch' => 'SURABAYA',
            'created_by' => $creator->id_user,
        ]);

        $this->assertTrue($superAdmin->can('assign', $lop));   // super admin: LOP apa pun
        $this->assertTrue($branchAdmin->can('assign', $lop));  // admin: LOP di branch-nya
        $this->assertFalse($creator->can('assign', $lop));     // pembuat di luar scope tidak memperoleh akses khusus
        $this->assertFalse($outsideAdmin->can('assign', $lop)); // admin lain, beda branch

        $this->actingAs($superAdmin)->post(route('lop.assign', $lop), [
            'technician_id' => $teknisi->id_user,
            'return_to' => 'program:recovery',
        ])->assertRedirect(route('program.show', 'recovery'));

        $this->assertDatabaseHas('qe_lop_assignments', [
            'qe_lop_id' => $lop->id_qe_lops, 'technician_id' => $teknisi->id_user, 'status' => 'active',
        ]);
    }

    public function test_admin_can_remove_wrong_assignment_before_pickup(): void
    {
        $admin = $this->scopedAdmin('SDA', 'SIDOARJO');
        $otherAdmin = $this->scopedAdmin('SBY', 'SURABAYA');
        $technician = User::factory()->role(UserRole::TEKNISI->value)->create();
        $lop = QeLop::create([
            'incident' => 'LOP-UNASSIGN', 'nama_lop' => 'Salah Teknisi',
            'program_type' => 'recovery', 'status_lop' => 'assigned', 'branch' => 'SIDOARJO',
            'created_by' => $admin->id_user,
        ]);
        $assignment = $lop->assignments()->create([
            'technician_id' => $technician->id_user,
            'assigned_by' => $admin->id_user,
            'assigned_at' => now(),
            'status' => 'active',
        ]);

        $this->actingAs($otherAdmin)
            ->delete(route('lop.unassign', $lop))
            ->assertForbidden();

        $this->actingAs($admin)
            ->delete(route('lop.unassign', $lop))
            ->assertRedirect(route('lop.index'));

        $this->assertDatabaseHas('qe_lop_assignments', [
            'id_qe_lop_assignments' => $assignment->id_qe_lop_assignments,
            'status' => 'replaced',
        ]);
        $this->assertDatabaseHas('qe_lops', [
            'id_qe_lops' => $lop->id_qe_lops,
            'status_lop' => 'draft',
        ]);
        $this->assertDatabaseHas('qe_lop_histories', [
            'qe_lop_id' => $lop->id_qe_lops,
            'status_before' => 'assigned',
            'status_after' => 'draft',
        ]);
    }
}
