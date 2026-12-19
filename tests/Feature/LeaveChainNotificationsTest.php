<?php

namespace Tests\Feature;

use App\Mail\WorkflowNotificationMail;
use App\Models\AdministrationSmtpSetting;
use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeaveRequest;
use App\Models\PersonnelLeaveType;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeaveChainNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function sent(string $email): int
    {
        return Mail::sent(WorkflowNotificationMail::class, fn ($m) => $m->hasTo($email))->count();
    }

    public function test_leave_chain_notifies_approvers_and_employee_with_administration_smtp(): void
    {
        Mail::fake();

        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Admin L', 'code' => 'ADL', 'is_active' => true]);
        AdministrationSmtpSetting::create([
            'id' => (string) Str::uuid(), 'administration_id' => $adm->id, 'administration_type' => 'emitter',
            'mail_host' => 'smtp.admin-l.test', 'mail_port' => 587, 'mail_username' => 'u', 'mail_password' => 'p',
            'mail_encryption' => 'tls', 'mail_from_address' => 'rh@admin-l.test', 'mail_from_name' => 'RH Admin L',
        ]);

        $chef = User::factory()->create(['email' => 'chef@example.test', 'name' => 'Chef Service']);
        $dir = User::factory()->create(['email' => 'dir@example.test', 'name' => 'Directeur']);

        $emp = PersonnelEmployee::forceCreate([
            'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id,
            'employee_number' => 'M-1', 'first_name' => 'Awa', 'last_name' => 'Kone', 'email' => 'awa@example.test',
        ]);
        $lt = PersonnelLeaveType::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'code' => 'ANNUEL', 'name' => 'Congé annuel', 'unit' => 'day']);

        $leave = PersonnelLeaveRequest::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $emp->id, 'leave_type_id' => $lt->id,
            'administration_type' => 'emitter', 'administration_id' => $adm->id,
            'start_date' => '2027-01-04', 'end_date' => '2027-01-15', 'requested_days' => 10, 'status' => 'pending',
            'metadata' => ['approval_workflow' => ['current_step_index' => 0, 'current_approver_user_id' => $chef->id, 'steps' => []]],
        ]);

        // 1. Dépôt : premier valideur + accusé à l'agent
        NotificationService::leaveRequestSubmitted($leave);
        $this->assertSame(1, $this->sent('chef@example.test'));
        $this->assertSame(1, $this->sent('awa@example.test'));
        $this->assertDatabaseHas('notifications', ['recipient_id' => $chef->id, 'title' => 'Demande de congé à valider']);
        $this->assertSame('smtp.admin-l.test', config('mail.mailers.smtp.host'));

        // 2. Étape intermédiaire validée : valideur suivant + agent
        $meta = $leave->metadata;
        $meta['approval_workflow']['current_step_index'] = 1;
        $meta['approval_workflow']['current_approver_user_id'] = $dir->id;
        $leave->metadata = $meta;
        $leave->save();
        NotificationService::leaveStepAdvanced($leave->fresh(), 'Chef Service', 'OK pour moi');
        $this->assertSame(1, $this->sent('dir@example.test'));
        $this->assertSame(2, $this->sent('awa@example.test'));

        // 3. Décision finale : agent seulement
        $leave->status = 'approved';
        $leave->save();
        NotificationService::leaveDecided($leave->fresh(), 'Directeur');
        $this->assertSame(3, $this->sent('awa@example.test'));
        $this->assertSame(1, $this->sent('dir@example.test'));
        $this->assertSame(1, $this->sent('chef@example.test'));
    }
}
