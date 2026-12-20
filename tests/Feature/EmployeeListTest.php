<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\User;
use App\Services\PersonnelExtractService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class EmployeeListTest extends TestCase
{
    use RefreshDatabase;

    private $adm;

    private function emp(string $nom, array $meta, ?string $job): PersonnelEmployee
    {
        return PersonnelEmployee::forceCreate([
            'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
            'employee_number' => 'M-' . $nom, 'first_name' => 'P', 'last_name' => $nom, 'metadata' => $meta, 'job_title' => $job, 'employment_status' => 'active',
        ]);
    }

    private function seedData(): void
    {
        $this->adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm L', 'code' => 'AL', 'is_active' => true]);
        $this->emp('AMA', ['direction_centrale' => 'DAF', 'grade' => 'G1', 'categorie' => 'A'], 'Comptable');
        $this->emp('BOB', ['direction_centrale' => 'DSI', 'grade' => 'G2', 'categorie' => 'B'], 'Informaticien');
        $this->emp('CLA', ['direction_generale' => 'DAF', 'grade' => 'G1', 'categorie' => 'A'], 'Informaticien');
    }

    public function test_filters_by_direction_job_grade_category_and_search(): void
    {
        $this->seedData();
        $svc = new PersonnelExtractService(['type' => 'emitter', 'id' => $this->adm->id]);
        $f = fn (array $o) => PersonnelExtractService::filtersFromRequest($o);
        $names = fn ($rows) => $rows->pluck('nom')->sort()->values()->all();

        $this->assertSame(['AMA', 'CLA'], $names($svc->rows($f(['lf_direction' => 'DAF']))));
        $this->assertSame(['BOB', 'CLA'], $names($svc->rows($f(['lf_job' => 'Informaticien']))));
        $this->assertSame(['AMA', 'CLA'], $names($svc->rows($f(['lf_grade' => 'G1']))));
        $this->assertSame(['BOB'], $names($svc->rows($f(['lf_category' => 'B']))));
        $this->assertSame(['CLA'], $names($svc->rows($f(['lf_direction' => 'DAF', 'lf_job' => 'Informaticien']))));
        $this->assertSame(['BOB'], $names($svc->rows($f(['lf_q' => 'm-bob']))));
        $this->assertSame(['DAF', 'DSI'], $svc->options()['directions']);
    }

    public function test_exports_xlsx_csv_pdf_and_screen(): void
    {
        $this->seedData();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);

        $csv = $this->get(route('admin.personnel.employees.list.export', ['format' => 'csv', 'lf_direction' => 'DAF']));
        $csv->assertOk();
        $body = $csv->streamedContent();
        $this->assertStringContainsString('Direction', $body);
        $this->assertStringContainsString('AMA', $body);
        $this->assertStringContainsString('CLA', $body);
        $this->assertStringNotContainsString('BOB', $body);

        $xlsx = $this->get(route('admin.personnel.employees.list.export', ['format' => 'xlsx']));
        $xlsx->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->baseResponse->getFile()->getContent());

        $pdf = $this->get(route('admin.personnel.employees.list.export', ['format' => 'pdf', 'lf_grade' => 'G1']));
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        request()->replace(['lf_direction' => 'DSI']);
        $html = \Illuminate\Support\Facades\View::make('admin.partials.employees-list', ['adminScope' => null])->render();
        $this->assertStringContainsString('BOB', $html);
        $this->assertStringNotContainsString('AMA', $html);
        $this->assertStringContainsString('format=pdf', $html);
    }

    public function test_documents_tab_searches_agents_and_lists_their_documents_read_only(): void
    {
        $this->seedData();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $ama = PersonnelEmployee::where('last_name', 'AMA')->first();
        \App\Models\PersonnelEmployeeDocument::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $ama->id, 'category' => 'cv', 'label' => 'Mon CV',
            'disk' => 'local', 'path' => 'x/cv.pdf', 'original_name' => 'cv.pdf', 'mime_type' => 'application/pdf', 'size' => 2048,
            'uploaded_by_user_id' => $admin->id,
        ]);

        // Recherche sans agent sélectionné
        request()->replace(['doc_q' => 'ama']);
        $html = \Illuminate\Support\Facades\View::make('admin.partials.employee-documents-tab', ['adminScope' => null, 'editingPersonnel' => null])->render();
        $this->assertStringContainsString('Voir les documents', $html);
        $this->assertStringContainsString('M-AMA', $html);
        $this->assertStringNotContainsString('M-BOB', $html);

        // Agent sélectionné : tableau des documents, sans boutons de modification (lecture seule)
        request()->replace(['selected_employee' => $ama->id]);
        $html = \Illuminate\Support\Facades\View::make('admin.partials.employee-documents-tab', ['adminScope' => null, 'editingPersonnel' => $ama->load('documents')])->render();
        $this->assertStringContainsString('Mon CV', $html);
        $this->assertStringContainsString('Télécharger', $html);
        $this->assertStringNotContainsString('Supprimer', $html);
        $this->assertStringNotContainsString('adOpenEdit(', substr($html, strpos($html, '<tbody>'), 1500));
    }
}
