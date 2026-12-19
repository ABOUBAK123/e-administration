<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeaveRequest;
use App\Models\PersonnelLeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentDocumentsTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_table_lists_all_agent_documents_and_leave_attachments(): void
    {
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm T', 'code' => 'AT', 'is_active' => true]);
        $emp = PersonnelEmployee::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'employee_number' => 'M-1', 'first_name' => 'A', 'last_name' => 'B']);
        $emp->documents()->create(['category' => 'cv', 'label' => 'CV Agent', 'disk' => 'local', 'path' => 'x/cv.pdf', 'original_name' => 'cv.pdf', 'mime_type' => 'application/pdf', 'size' => 2048]);
        $emp->documents()->create(['category' => 'certificate', 'label' => 'Titre de congé - Annuel', 'disk' => 'local', 'path' => 'x/t.docx', 'original_name' => 't.docx', 'mime_type' => 'x', 'size' => 5 * 1048576]);
        $lt = PersonnelLeaveType::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'code' => 'MAL', 'name' => 'Maladie', 'unit' => 'day']);
        PersonnelLeaveRequest::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $emp->id, 'leave_type_id' => $lt->id, 'administration_type' => 'emitter', 'administration_id' => $adm->id,
            'start_date' => '2027-01-05', 'end_date' => '2027-01-07', 'requested_days' => 3, 'status' => 'pending',
            'attachment_disk' => 'local', 'attachment_path' => 'p/cert.pdf', 'attachment_original_name' => 'certificat-medical.pdf', 'attachment_size' => 1500,
        ]);

        $html = view('admin.partials.agent-documents-table', ['agentSpaceEmployee' => $emp->load('documents')])->render();

        $this->assertStringContainsString('3 document(s)', $html);
        $this->assertStringContainsString('CV Agent', $html);
        $this->assertStringContainsString('Titre de congé - Annuel', $html);
        $this->assertStringContainsString('5,0 Mo', $html);
        $this->assertStringContainsString('2 Ko', $html);
        $this->assertStringContainsString('certificat-medical.pdf', $html);
        $this->assertStringContainsString('Justificatif de congé', $html);
        $this->assertStringContainsString('/personnel/documents/', $html);
        $this->assertStringContainsString('/attachment', $html);
    }

    public function test_empty_state(): void
    {
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm T', 'code' => 'AT', 'is_active' => true]);
        $emp = PersonnelEmployee::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'employee_number' => 'M-2', 'first_name' => 'A', 'last_name' => 'B']);
        $html = view('admin.partials.agent-documents-table', ['agentSpaceEmployee' => $emp->load('documents')])->render();
        $this->assertStringContainsString('Aucun document lié', $html);
    }
}
