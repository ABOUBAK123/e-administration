<?php

namespace Tests\Feature;

use App\Models\IssuingAdministration;
use App\Models\PersonnelDocumentType;
use App\Models\PersonnelEmployee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonnelDocumentTypesTest extends TestCase
{
    use RefreshDatabase;

    private function adm(string $name)
    {
        return IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => $name, 'code' => Str::upper(Str::random(3)), 'is_active' => true]);
    }

    public function test_defaults_then_customisation_per_administration(): void
    {
        $a = $this->adm('Adm A');
        $b = $this->adm('Adm B');

        // Défauts : seul le CV est déposable par l'agent
        $this->assertSame(['cv'], PersonnelDocumentType::agentUploadable('emitter', $a->id)->pluck('code')->all());
        $this->assertSame('CV', PersonnelDocumentType::labelFor('emitter', $a->id, 'cv'));

        $admin = User::factory()->create(['role' => 'admin']);
        $post = fn ($data) => $this->actingAs($admin)->post(route('admin.personnel.document-types.store'), array_merge(['administration_type' => 'emitter', 'administration_id' => $a->id], $data));

        $post(['label' => 'Diplôme', 'allow_agent_upload' => 1])->assertSessionHasNoErrors();
        // Première personnalisation : les défauts sont matérialisés + le nouveau type
        $this->assertSame(7, PersonnelDocumentType::where('administration_id', $a->id)->count());
        $this->assertEqualsCanonicalizing(['cv', 'diplome'], PersonnelDocumentType::agentUploadable('emitter', $a->id)->pluck('code')->all());
        // L'autre administration n'est pas touchée
        $this->assertSame(['cv'], PersonnelDocumentType::agentUploadable('emitter', $b->id)->pluck('code')->all());

        // Doublon refusé ; code réservé évité
        $post(['label' => 'diplôme'])->assertSessionHasErrors('label');
        $post(['label' => 'Décision']);
        $this->assertTrue(PersonnelDocumentType::where('administration_id', $a->id)->where('code', 'decision_doc')->exists());
        $this->assertFalse(PersonnelDocumentType::where('administration_id', $a->id)->where('code', 'decision')->exists());

        // Modification / désactivation / suppression
        $cv = PersonnelDocumentType::where('administration_id', $a->id)->where('code', 'cv')->first();
        $this->actingAs($admin)->put(route('admin.personnel.document-types.update', $cv), ['label' => 'Curriculum vitae', 'is_active' => 1])->assertSessionHasNoErrors();
        $cv->refresh();
        $this->assertSame('Curriculum vitae', $cv->label);
        $this->assertFalse($cv->allow_agent_upload);
        $this->assertSame(['diplome'], PersonnelDocumentType::agentUploadable('emitter', $a->id)->pluck('code')->all());

        $this->actingAs($admin)->delete(route('admin.personnel.document-types.destroy', $cv))->assertRedirect();
        $this->assertDatabaseMissing('personnel_document_types', ['id' => $cv->id]);
    }

    public function test_agent_space_upload_follows_configured_types_and_plain_users_cannot_configure(): void
    {
        Storage::fake('local');
        $a = $this->adm('Adm A');
        $me = User::factory()->create(['role' => 'admin']);
        $emp = PersonnelEmployee::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $a->id, 'employee_number' => 'M-1', 'first_name' => 'A', 'last_name' => 'B', 'linked_user_id' => $me->id]);
        $up = fn ($cat, $label) => $this->actingAs($me)->post(route('admin.personnel.employees.documents.store', $emp), [
            'personnel_tab' => 'agent-space', 'category' => $cat, 'label' => $label, 'document' => UploadedFile::fake()->create('x.pdf', 5, 'application/pdf'),
        ]);

        $up('visa', 'Mon visa')->assertSessionHasErrors('category');   // non déposable par défaut
        $up('cv', 'Mon CV')->assertSessionHasNoErrors();

        PersonnelDocumentType::ensureSeeded('emitter', $a->id);
        PersonnelDocumentType::where('administration_id', $a->id)->where('code', 'visa')->update(['allow_agent_upload' => true]);
        $up('visa', 'Mon visa')->assertSessionHasNoErrors();
        $this->assertSame(2, $emp->documents()->count());

        $plain = User::factory()->create(['role' => 'user']);
        $this->actingAs($plain)->post(route('admin.personnel.document-types.store'), ['label' => 'X', 'administration_type' => 'emitter', 'administration_id' => $a->id])->assertForbidden();
    }
}
