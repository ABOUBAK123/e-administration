<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\PersonnelStaffingRequestController;
use App\Models\PersonnelStaffingRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StaffingRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_submits_and_hr_processes_request(): void
    {
        // Rôle admin sans profil = super admin : peut déposer et traiter.
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        $this->post(route('admin.personnel.staffing-requests.store'), [
            'job_title' => 'Ingénieur informaticien',
            'requested_count' => 3,
            'priority' => 'urgent',
            'desired_date' => now()->addMonth()->toDateString(),
            'justification' => 'Nouveaux projets',
        ])->assertRedirect();

        $req = PersonnelStaffingRequest::first();
        $this->assertSame('pending', $req->status);
        $this->assertSame(3, $req->requested_count);

        // Validation des champs
        $this->post(route('admin.personnel.staffing-requests.store'), ['job_title' => '', 'requested_count' => 0, 'priority' => 'x'])
            ->assertSessionHasErrors(['job_title', 'requested_count', 'priority']);

        // Écran
        $html = $this->get(route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'career', 'career_subtab' => 'staffing']))->assertOk()->getContent();
        $this->assertStringContainsString('Demande de personnel', $html);
        $this->assertStringContainsString('Ingénieur informaticien', $html);

        \App\Models\PersonnelJobReference::create(["administration_type"=>"emitter","administration_id"=>"adm1","reference_type"=>"employment","label"=>"Archiviste","is_active"=>true]);
        $html2 = $this->get(route("admin.index", ["tab"=>"personnel","personnel_tab"=>"career","career_subtab"=>"staffing"]))->getContent();
        $this->assertStringContainsString("<option value=\"Archiviste\"", $html2);

        // Traitement RH
        $this->patch(route('admin.personnel.staffing-requests.status', $req), ['status' => 'accepted'])->assertRedirect();
        $this->assertSame('accepted', $req->fresh()->status);
        $this->assertDatabaseHas('notifications', ['recipient_id' => (string) $admin->id]);

        // Une demande déjà traitée ne peut plus être annulée
        $this->delete(route('admin.personnel.staffing-requests.cancel', $req))->assertStatus(422);
    }

    public function test_pending_request_can_be_cancelled_and_plain_user_refused(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $req = PersonnelStaffingRequest::create([
            'administration_type' => 'emitter', 'job_title' => 'Comptable', 'requested_count' => 1,
            'priority' => 'normal', 'status' => 'pending', 'requested_by_user_id' => (string) $admin->id,
        ]);
        $this->actingAs($admin)->delete(route('admin.personnel.staffing-requests.cancel', $req))->assertRedirect();
        $this->assertSame('cancelled', $req->fresh()->status);

        $plain = User::factory()->create();
        $this->assertFalse(PersonnelStaffingRequestController::canRequest($plain));
        $this->assertFalse(PersonnelStaffingRequestController::canReview($plain));
        $this->assertCount(0, PersonnelStaffingRequestController::listFor($plain));
    }
}
