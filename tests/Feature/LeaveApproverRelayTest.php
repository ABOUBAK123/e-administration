<?php

namespace Tests\Feature;

use App\Models\AdministrationProfile;
use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeaveRequest;
use App\Models\PersonnelLeaveType;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use App\Services\Personnel\LeaveApproverRelayService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeaveApproverRelayTest extends TestCase
{
    use RefreshDatabase;

    private $adm;
    private $lt;
    private $profile;

    private function setupBase(): void
    {
        Mail::fake();
        $this->adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Admin R', 'code' => 'ADR', 'is_active' => true]);
        $this->lt = PersonnelLeaveType::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $this->adm->id, 'code' => 'ANNUEL', 'name' => 'Congé annuel', 'unit' => 'day']);
        $this->profile = AdministrationProfile::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Directeur', 'administration_id' => $this->adm->id]);
    }

    private function user(string $email, ?string $profileId = null): User
    {
        $u = User::factory()->create(['email' => $email, 'name' => $email]);
        if ($profileId) {
            $u->forceFill(['profile_id' => $profileId])->save();
            UserDirectionAssignment::create(['user_id' => $u->id, 'direction_scope_type' => 'emitter', 'direction_scope_id' => $this->adm->id, 'direction_label' => 'Direction']);
        }

        return $u;
    }

    private function employee(string $email, ?string $linked = null, ?string $superior = null): PersonnelEmployee
    {
        return PersonnelEmployee::forceCreate([
            'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
            'employee_number' => 'M-' . Str::random(5), 'first_name' => 'X', 'last_name' => $email, 'email' => $email,
            'linked_user_id' => $linked, 'user_id' => $superior,
        ]);
    }

    private function leave(PersonnelEmployee $emp, array $steps, array $wfExtra = []): PersonnelLeaveRequest
    {
        return PersonnelLeaveRequest::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $emp->id, 'leave_type_id' => $this->lt->id,
            'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
            'start_date' => '2027-03-01', 'end_date' => '2027-03-10', 'requested_days' => 8, 'status' => 'pending',
            'metadata' => ['approval_workflow' => array_merge([
                'type' => 'annual_hierarchical', 'steps' => $steps, 'current_step_index' => 0,
                'current_approver_user_id' => $steps[0]['user_id'], 'history' => [],
            ], $wfExtra)],
        ]);
    }

    private function absentLeave(PersonnelEmployee $emp): void
    {
        PersonnelLeaveRequest::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $emp->id, 'leave_type_id' => $this->lt->id,
            'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDays(5)->toDateString(),
            'requested_days' => 7, 'status' => 'approved',
        ]);
    }

    public function test_absent_approver_is_relayed_to_same_level_interim(): void
    {
        $this->setupBase();
        $dirA = $this->user('dira@example.test', $this->profile->id);
        $dirB = $this->user('dirb@example.test', $this->profile->id);
        $this->employee('dira@example.test', $dirA->id);
        $agent = $this->employee('agent@example.test');
        $this->absentLeave(PersonnelEmployee::where('email', 'dira@example.test')->first());

        $leave = $this->leave($agent, [['user_id' => $dirA->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']]);

        $svc = app(LeaveApproverRelayService::class);
        $this->assertTrue($svc->isAbsent($dirA->id));
        $this->assertFalse($svc->isAbsent($dirB->id));
        $this->assertTrue($svc->relayIfAbsent($leave));

        $wf = $leave->fresh()->metadata['approval_workflow'];
        $this->assertSame($dirB->id, $wf['current_approver_user_id']);
        $this->assertSame($dirB->id, $wf['steps'][0]['user_id']);
        $this->assertSame($dirA->id, $wf['steps'][0]['original_user_id']);
        $this->assertSame('relayed', $wf['events'][0]['event']);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $dirB->id, 'title' => 'Demande de congé à valider']);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $dirA->id, 'title' => 'Demande de congé transmise à votre intérimaire']);

        // Idempotent : le nouveau valideur est présent
        $this->assertFalse($svc->relayIfAbsent($leave->fresh()));
    }

    public function test_chosen_delegate_from_other_direction_takes_over_without_absence(): void
    {
        $this->setupBase();
        $dirA = $this->user('dira@example.test', $this->profile->id);
        $other = AdministrationProfile::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Autre profil', 'administration_id' => $this->adm->id]);
        $delegate = User::factory()->create(['email' => 'autre@example.test', 'name' => 'Autre']);
        $delegate->forceFill(['profile_id' => $other->id])->save();
        $this->employee('dira@example.test', $dirA->id);

        $leave = $this->leave($this->employee('agent@example.test'), [['user_id' => $dirA->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']]);
        $svc = app(LeaveApproverRelayService::class);

        // Pas de délégation, pas d'absence : rien ne bouge
        $this->assertFalse($svc->relayIfAbsent($leave));

        \App\Models\PersonnelApproverDelegation::create([
            'user_id' => $dirA->id, 'delegate_user_id' => $delegate->id,
            'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDays(3)->toDateString(), 'is_active' => true,
        ]);
        $this->assertSame(1, $svc->relayPendingFor((string) $dirA->id));

        $wf = $leave->fresh()->metadata['approval_workflow'];
        $this->assertSame($delegate->id, $wf['current_approver_user_id']);
        $this->assertSame('delegation', $wf['events'][0]['reason']);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $delegate->id, 'title' => 'Demande de congé à valider']);
    }

    public function test_delegation_ignored_when_expired_or_cancelled_or_delegate_is_requester(): void
    {
        $this->setupBase();
        $dirA = $this->user('dira@example.test', $this->profile->id);
        $other = User::factory()->create(['email' => 'autre@example.test']);
        $svc = app(LeaveApproverRelayService::class);

        $d = \App\Models\PersonnelApproverDelegation::create([
            'user_id' => $dirA->id, 'delegate_user_id' => $other->id,
            'start_date' => now()->subDays(10)->toDateString(), 'end_date' => now()->subDay()->toDateString(), 'is_active' => true,
        ]);
        $this->assertNull($svc->activeDelegate((string) $dirA->id));

        $d->update(['end_date' => now()->addDay()->toDateString(), 'is_active' => false]);
        $this->assertNull($svc->activeDelegate((string) $dirA->id));

        $d->update(['is_active' => true]);
        $this->assertSame($other->id, $svc->activeDelegate((string) $dirA->id)?->id);

        // Le demandeur ne peut pas être l'intérimaire de sa propre demande
        $leave = $this->leave($this->employee('autre@example.test', $other->id), [['user_id' => $dirA->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']]);
        $this->assertFalse($svc->relayIfAbsent($leave));
        $this->assertSame($dirA->id, $leave->fresh()->metadata['approval_workflow']['current_approver_user_id']);
    }

    public function test_absent_without_interim_alerts_once_per_day(): void
    {
        $this->setupBase();
        $dirA = $this->user('dira@example.test', $this->profile->id);
        $this->absentLeave($this->employee('dira@example.test', $dirA->id));
        $leave = $this->leave($this->employee('agent@example.test'), [['user_id' => $dirA->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']]);

        $svc = app(LeaveApproverRelayService::class);
        $this->assertFalse($svc->relayIfAbsent($leave));
        $this->assertSame($dirA->id, $leave->fresh()->metadata['approval_workflow']['current_approver_user_id']);
        $this->assertNotEmpty($leave->fresh()->metadata['approval_workflow']['last_absence_alert_at']);
        $this->assertSame(1, \DB::table('notifications')->where('recipient_id', $dirA->id)->count());

        $svc->relayIfAbsent($leave->fresh());
        $this->assertSame(1, \DB::table('notifications')->where('recipient_id', $dirA->id)->count());
    }

    public function test_reminder_after_delay_only_for_present_approver(): void
    {
        $this->setupBase();
        $dir = $this->user('dir@example.test', $this->profile->id);
        $leave = $this->leave($this->employee('agent@example.test'), [['user_id' => $dir->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']],
            ['step_assigned_at' => now()->subHours(10)->toDateTimeString()]);

        $svc = app(LeaveApproverRelayService::class);
        $this->assertFalse($svc->remindIfStale($leave));

        $meta = $leave->metadata;
        $meta['approval_workflow']['step_assigned_at'] = now()->subHours(60)->toDateTimeString();
        $leave->metadata = $meta;
        $leave->save();

        $this->assertTrue($svc->remindIfStale($leave->fresh()));
        $this->assertFalse($svc->remindIfStale($leave->fresh()), 'pas de second rappel immédiat');
        $this->assertDatabaseHas('notifications', ['recipient_id' => $dir->id]);
    }

    public function test_replace_chain_skips_already_approved_and_notifies_new_approver(): void
    {
        $this->setupBase();
        $old = $this->user('old@example.test', $this->profile->id);
        $new = $this->user('new@example.test', $this->profile->id);
        $leave = $this->leave($this->employee('agent@example.test'), [['user_id' => $old->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']]);

        $svc = app(LeaveApproverRelayService::class);
        $this->assertTrue($svc->replaceChain($leave, [['user_id' => $new->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']]));

        $wf = $leave->fresh()->metadata['approval_workflow'];
        $this->assertSame($new->id, $wf['current_approver_user_id']);
        $this->assertSame(0, $wf['current_step_index']);
        $this->assertSame('chain_replaced', $wf['events'][0]['event']);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $new->id, 'title' => 'Demande de congé à valider']);
        $this->assertDatabaseHas('notifications', ['recipient_id' => $old->id, 'title' => 'Demande de congé retirée de votre circuit']);

        // Même circuit : aucun changement
        $this->assertFalse($svc->replaceChain($leave->fresh(), [['user_id' => $new->id, 'profile' => 'Directeur', 'kind' => 'hierarchy']]));

        // Un valideur ayant déjà approuvé n'est pas resollicité
        $chef = $this->user('chef@example.test');
        $meta = $leave->fresh()->metadata;
        $meta['approval_workflow']['history'][] = ['acted_by_user_id' => $chef->id, 'status' => 'approved', 'step_index' => 0];
        $l2 = $leave->fresh();
        $l2->metadata = $meta;
        $l2->save();
        $this->assertTrue($svc->replaceChain($l2->fresh(), [
            ['user_id' => $chef->id, 'profile' => 'Chef', 'kind' => 'hierarchy'],
            ['user_id' => $new->id, 'profile' => 'Directeur', 'kind' => 'hierarchy'],
        ]));
        $this->assertSame(1, $l2->fresh()->metadata['approval_workflow']['current_step_index']);
    }
}
