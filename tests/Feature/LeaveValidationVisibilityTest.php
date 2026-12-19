<?php

namespace Tests\Feature;

use App\Models\AdministrationProfile;
use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeaveRequest;
use App\Models\PersonnelLeaveType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeaveValidationVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_superior_can_process_a_leave_without_chain(): void
    {
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm V', 'code' => 'AV', 'is_active' => true]);
        $profile = AdministrationProfile::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Directeur', 'administration_id' => $adm->id]);
        $sup = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'admin']);
        $sup->forceFill(['profile_id' => $profile->id])->save();
        $other->forceFill(['profile_id' => $profile->id])->save();

        $emp = PersonnelEmployee::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'employee_number' => 'M-1', 'first_name' => 'A', 'last_name' => 'B', 'user_id' => $sup->id]);
        $lt = PersonnelLeaveType::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'code' => 'MAL', 'name' => 'Maladie', 'unit' => 'day']);
        $leave = PersonnelLeaveRequest::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $emp->id, 'leave_type_id' => $lt->id, 'administration_type' => 'emitter', 'administration_id' => $adm->id,
            'start_date' => '2027-01-05', 'end_date' => '2027-01-07', 'requested_days' => 3, 'status' => 'pending',
        ]);

        $url = route('admin.personnel.leave-requests.status', $leave);

        $this->actingAs($other)->patch($url, ['status' => 'approved'])->assertSessionHasErrors('status');
        $this->assertSame('pending', $leave->fresh()->status);

        $this->actingAs($sup)->patch($url, ['status' => 'approved'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $leave->fresh()->status);
    }
}
