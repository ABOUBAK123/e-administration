<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelJobReference;
use App\Models\User;
use App\Services\PersonnelExtractService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonnelReferencesTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_and_delete_grade_category_employment_function(): void
    {
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm R', 'code' => 'AR', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $base = ['administration_type' => 'emitter', 'administration_id' => $adm->id];

        foreach (['grade' => 'A3', 'category' => 'E', 'employment' => 'Inspecteur', 'function' => 'Chef de service'] as $type => $label) {
            $this->post(route('admin.personnel.references.store'), $base + ['reference_type' => $type, 'label' => $label])->assertRedirect();
            $this->assertDatabaseHas('personnel_job_references', ['reference_type' => $type, 'label' => $label, 'administration_id' => $adm->id]);
        }

        // Doublon (casse / espaces ignorés)
        $this->post(route('admin.personnel.references.store'), $base + ['reference_type' => 'grade', 'label' => '  a3 '])->assertSessionHasErrors('label');
        $this->assertSame(1, PersonnelJobReference::where('reference_type', 'grade')->count());

        // Utilisée dans les filtres de la liste (catégorie configurée + A-D)
        $opt = (new PersonnelExtractService(['type' => 'emitter', 'id' => $adm->id]))->options();
        $this->assertContains('E', $opt['categories']);
        $this->assertContains('A', $opt['categories']);
        $this->assertContains('A3', $opt['grades']);
        $this->assertContains('Inspecteur', $opt['jobs']);

        // Écran
        request()->replace(['ref_admin' => 'emitter:' . $adm->id]);
        $html = \Illuminate\Support\Facades\View::make('admin.partials.employee-references', ['adminScope' => null, 'emitters' => collect([$adm]), 'recipients' => collect()])->render();
        $this->assertStringContainsString('Catégories', $html);
        $this->assertStringContainsString('Chef de service', $html);

        // Suppression
        $ref = PersonnelJobReference::where('reference_type', 'category')->first();
        $this->delete(route('admin.personnel.references.destroy', $ref))->assertRedirect();
        $this->assertDatabaseMissing('personnel_job_references', ['id' => $ref->id]);
    }

    public function test_plain_user_is_refused(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('admin.personnel.references.store'), ['reference_type' => 'grade', 'label' => 'X', 'administration_type' => 'emitter', 'administration_id' => 'a'])
            ->assertForbidden();
    }

    public function test_import_employment_list_from_csv_and_xlsx(): void
    {
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm I', 'code' => 'AI', 'is_active' => true]);
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $base = ['administration_type' => 'emitter', 'administration_id' => $adm->id, 'reference_type' => 'employment'];
        PersonnelJobReference::create(['administration_type' => 'emitter', 'administration_id' => $adm->id, 'reference_type' => 'employment', 'label' => 'Comptable', 'is_active' => true]);

        $csv = "\xEF\xBB\xBFEmploi\r\nInformaticien\r\n  comptable \r\nChef; de bureau\r\n\r\nInformaticien\r\n";
        $res = $this->post(route('admin.personnel.references.import'), $base + [
            'list_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('emplois.csv', $csv),
        ]);
        $res->assertRedirect();
        $labels = PersonnelJobReference::where('reference_type', 'employment')->pluck('label')->sort()->values()->all();
        $this->assertSame(['Chef', 'Comptable', 'Informaticien'], $labels); // en-tête ignoré, doublons/existant ignorés, 1re colonne seulement
        $this->assertStringContainsString('2 valeur(s) importée(s)', session('success'));

        $xlsx = \Maatwebsite\Excel\Facades\Excel::raw(new \App\Exports\PersonnelExtractExport([['Ingénieur'], ['Médecin']], ['Emploi']), \Maatwebsite\Excel\Excel::XLSX);
        $this->post(route('admin.personnel.references.import'), $base + [
            'list_file' => \Illuminate\Http\UploadedFile::fake()->createWithContent('emplois.xlsx', $xlsx),
        ])->assertRedirect();
        $this->assertDatabaseHas('personnel_job_references', ['label' => 'Ingénieur', 'reference_type' => 'employment']);
        $this->assertDatabaseHas('personnel_job_references', ['label' => 'Médecin', 'reference_type' => 'employment']);

        $tpl = $this->get(route('admin.personnel.references.template', ['type' => 'employment']));
        $tpl->assertOk();
        $this->assertStringContainsString('Emploi', $tpl->streamedContent());
    }
}
