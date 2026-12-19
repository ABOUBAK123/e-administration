<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class AgentDocumentsManageTest extends TestCase
{
    use RefreshDatabase;

    private function setupEmployee(User $user): PersonnelEmployee
    {
        $adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Adm D', 'code' => 'AD', 'is_active' => true]);

        return PersonnelEmployee::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $adm->id, 'employee_number' => 'M-1', 'first_name' => 'A', 'last_name' => 'B', 'linked_user_id' => $user->id]);
    }

    private function doc(PersonnelEmployee $emp, string $category, ?string $uploader, string $label = 'Doc')
    {
        Storage::disk('local')->put("personnel-documents/{$emp->id}/{$label}.pdf", 'x');

        return $emp->documents()->create(['category' => $category, 'label' => $label, 'disk' => 'local', 'path' => "personnel-documents/{$emp->id}/{$label}.pdf", 'original_name' => "{$label}.pdf", 'mime_type' => 'application/pdf', 'size' => 1, 'uploaded_by_user_id' => $uploader]);
    }

    public function test_only_own_uploaded_documents_can_be_edited_or_deleted(): void
    {
        Storage::fake('local');
        $me = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'admin']);
        $emp = $this->setupEmployee($me);

        $mine = $this->doc($emp, 'cv', $me->id, 'Mon CV');
        $legacyCv = $this->doc($emp, 'cv', null, 'Ancien CV');
        $generated = $this->doc($emp, 'certificate', null, 'Titre');
        $card = $this->doc($emp, 'virtual_card_signed', $me->id, 'Carte');
        $byOther = $this->doc($emp, 'other', $other->id, 'Depose par RH');

        $this->assertTrue($mine->isManageableBy($me));
        $this->assertTrue($legacyCv->isManageableBy($me));
        $this->assertFalse($generated->isManageableBy($me));
        $this->assertFalse($card->isManageableBy($me));
        $this->assertFalse($byOther->isManageableBy($me));

        // Modification : libellé + remplacement du fichier
        $oldPath = $mine->path;
        $this->actingAs($me)->put(route('admin.personnel.documents.update', $mine), [
            'label' => 'CV 2027', 'document' => UploadedFile::fake()->create('nouveau.pdf', 10, 'application/pdf'),
        ])->assertRedirect();
        $mine->refresh();
        $this->assertSame('CV 2027', $mine->label);
        $this->assertSame('nouveau.pdf', $mine->original_name);
        $this->assertNotSame($oldPath, $mine->path);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($mine->path);

        // Documents générés / déposés par un tiers : refusés
        $this->actingAs($me)->put(route('admin.personnel.documents.update', $generated), ['label' => 'x'])->assertForbidden();
        $this->actingAs($me)->delete(route('admin.personnel.documents.destroy', $generated))->assertForbidden();
        $this->actingAs($me)->delete(route('admin.personnel.documents.destroy', $card))->assertForbidden();
        $this->actingAs($me)->delete(route('admin.personnel.documents.destroy', $byOther))->assertForbidden();
        // Un autre utilisateur ne peut pas toucher mon document
        $this->actingAs($other)->delete(route('admin.personnel.documents.destroy', $mine))->assertForbidden();

        // Suppression
        $path = $mine->path;
        $this->actingAs($me)->delete(route('admin.personnel.documents.destroy', $mine))->assertRedirect();
        $this->assertDatabaseMissing('personnel_employee_documents', ['id' => $mine->id]);
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseHas('personnel_employee_documents', ['id' => $generated->id]);
    }

    public function test_duplicate_label_is_refused_on_upload_and_rename(): void
    {
        Storage::fake('local');
        $me = User::factory()->create(['role' => 'admin']);
        $emp = $this->setupEmployee($me);
        $cv = $this->doc($emp, 'cv', $me->id, 'CV Agent');
        $other = $this->doc($emp, 'cv', $me->id, 'Diplome');
        $msg = 'Ce document est déjà uploadé, vous pouvez le modifier.';

        // Même libellé (casse / espaces différents) : refusé
        $this->actingAs($me)->post(route('admin.personnel.employees.documents.store', $emp), [
            'personnel_tab' => 'agent-space', 'category' => 'cv', 'label' => '  cv   agent ',
            'document' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors(['label' => $msg]);
        $this->assertSame(2, $emp->documents()->count());

        // Libellé nouveau : accepté
        $this->actingAs($me)->post(route('admin.personnel.employees.documents.store', $emp), [
            'personnel_tab' => 'agent-space', 'category' => 'cv', 'label' => 'CV 2027',
            'document' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, $emp->documents()->count());

        // Renommer vers un libellé existant : refusé ; garder son propre libellé : accepté
        $this->actingAs($me)->put(route('admin.personnel.documents.update', $other), ['label' => 'CV Agent'])->assertSessionHasErrors(['label' => $msg]);
        $this->actingAs($me)->put(route('admin.personnel.documents.update', $other), ['label' => 'Diplome'])->assertSessionHasNoErrors();
    }

    public function test_upload_still_works_before_the_uploaded_by_migration_is_run(): void
    {
        Storage::fake('local');
        $me = User::factory()->create(['role' => 'admin']);
        $emp = $this->setupEmployee($me);
        \Illuminate\Support\Facades\Schema::table('personnel_employee_documents', function ($t) { $t->dropIndex(['uploaded_by_user_id']); $t->dropColumn('uploaded_by_user_id'); });

        $this->actingAs($me)->post(route('admin.personnel.employees.documents.store', $emp), [
            'personnel_tab' => 'agent-space', 'category' => 'cv', 'label' => 'Second CV',
            'document' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, $emp->documents()->count());
    }
}
