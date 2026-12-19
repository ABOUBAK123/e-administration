<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeaveRequest;
use App\Models\PersonnelLeaveType;
use App\Services\Personnel\PersonnelLeaveDocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class LeaveDocumentGatingTest extends TestCase
{
    use RefreshDatabase;

    private function leave(string $status, array $wf): PersonnelLeaveRequest
    {
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm ' . Str::random(6), 'code' => 'A' . Str::random(3), 'is_active' => true]);
        $emp = PersonnelEmployee::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'employee_number' => 'M-' . Str::random(4), 'first_name' => 'A', 'last_name' => 'B']);
        $lt = PersonnelLeaveType::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'code' => 'ANNUEL', 'name' => 'Annuel', 'unit' => 'day']);

        return PersonnelLeaveRequest::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $emp->id, 'leave_type_id' => $lt->id,
            'administration_type' => 'emitter', 'administration_id' => $adm->id,
            'start_date' => '2027-02-01', 'end_date' => '2027-02-12', 'requested_days' => 10, 'status' => $status,
            'metadata' => ['approval_workflow' => $wf],
        ]);
    }

    public function test_documents_only_after_final_step_validated(): void
    {
        $svc = app(PersonnelLeaveDocumentService::class);
        $steps = [['user_id' => 'u1'], ['user_id' => 'u2']];

        $this->assertFalse($svc->isFinalized($this->leave('pending', ['steps' => $steps, 'certificate_status' => 'pending_validation', 'history' => []])));
        $this->assertFalse($svc->isFinalized($this->leave('approved', ['steps' => $steps, 'certificate_status' => 'pending_validation', 'history' => [['status' => 'approved', 'step_index' => 0]]])));
        $this->assertFalse($svc->isFinalized($this->leave('rejected', ['steps' => $steps, 'certificate_status' => 'not_applicable', 'history' => [['status' => 'rejected', 'step_index' => 1]]])));
        $this->assertTrue($svc->isFinalized($this->leave('approved', ['steps' => $steps, 'certificate_status' => 'pending_generation', 'history' => [['status' => 'approved', 'step_index' => 0], ['status' => 'approved', 'step_index' => 1]]])));

        $notFinal = $this->leave('pending', ['steps' => $steps, 'history' => []]);
        $this->assertSame('error', $svc->generateAll($notFinal) === [] ? 'error' : 'x');
        $this->assertSame('error', $svc->generate($notFinal, 'leave_certificate')['status']);
    }

    public function test_return_date_defaults_to_next_working_day_and_variables_resolve(): void
    {
        $svc = app(PersonnelLeaveDocumentService::class);
        $leave = $this->leave('approved', ['steps' => [['user_id' => 'u1']], 'certificate_status' => 'pending_generation', 'history' => [['status' => 'approved', 'step_index' => 0]]]);
        $leave->end_date = '2027-02-12'; // vendredi -> reprise lundi 15 février 2027
        $leave->save();
        $leave->load(['employee.subEntity', 'leaveType']);

        $ref = new \ReflectionMethod($svc, 'buildData');
        $ref->setAccessible(true);
        $data = $ref->invoke($svc, $leave->fresh(['employee.subEntity', 'leaveType']), 'N1');
        $this->assertSame('15 février 2027', $data['date_reprise']);
        $this->assertSame('1 février 2027', $data['date_debut']);
        $this->assertSame('10', $data['jours_accordes']);

        $look = new \ReflectionMethod($svc, 'lookup');
        $look->setAccessible(true);
        $this->assertSame('15 février 2027', $look->invoke($svc, $data, 'date_retour'));
        $this->assertSame('15 février 2027', $look->invoke($svc, $data, 'date_de_retour_en_service'));
        $this->assertSame('1 février 2027', $look->invoke($svc, $data, 'date_depart'));
        $this->assertSame('10', $look->invoke($svc, $data, 'nombre_jours_pris'));
        $this->assertNull($look->invoke($svc, $data, 'variable_inconnue'));

        // Noms saisis tels quels dans le modele : {{Direction de l'agent}} / {{ Date de depart}}
        $core = app(\App\Services\Templates\TemplateGenerationCoreService::class);
        $emp = $leave->employee;
        $emp->metadata = ['direction_generale' => 'DGTSP', 'direction_centrale' => 'DIRECTION DES RESSOURCES HUMAINES', 'service' => 'SDP'];
        $emp->save();
        $data = $ref->invoke($svc, $leave->fresh(['employee.subEntity', 'leaveType']), 'N1');
        $this->assertSame('DIRECTION DES RESSOURCES HUMAINES', $look->invoke($svc, $data, $core->slugify("Direction de l'agent")));
        $this->assertSame('1 février 2027', $look->invoke($svc, $data, $core->slugify(' Date de depart')));
        $this->assertSame('DGTSP', $look->invoke($svc, $data, 'direction_generale'));
        $this->assertSame('SDP', $look->invoke($svc, $data, 'service'));
    }
}
