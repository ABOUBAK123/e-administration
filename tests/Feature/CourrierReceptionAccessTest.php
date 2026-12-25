<?php

namespace Tests\Feature;

use App\Models\AdministrationProfile;
use App\Models\Courrier;
use App\Models\IssuingAdministration;
use App\Models\SubEntity;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CourrierReceptionAccessTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $name): IssuingAdministration
    {
        return IssuingAdministration::create([
            'id' => (string) Str::uuid(), 'name' => $name, 'code' => 'A-' . Str::random(6), 'is_active' => true,
        ]);
    }

    private function entity(IssuingAdministration $a, ?string $parent = null): SubEntity
    {
        return SubEntity::create([
            'id' => (string) Str::uuid(), 'scope_type' => 'emitter', 'scope_id' => $a->id,
            'name' => 'Ent', 'code' => 'E-' . Str::random(5), 'parent_code' => $parent, 'is_active' => true,
        ]);
    }

    private function user(IssuingAdministration $a, SubEntity $s, array $perms): User
    {
        $profile = AdministrationProfile::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'administration_type' => 'emitter',
            'name' => 'P-' . Str::random(5), 'permissions' => ['menuPermissions' => $perms],
        ]);
        $u = User::factory()->create(['profile_id' => $profile->id, 'status' => 'active']);
        UserDirectionAssignment::create([
            'id' => (string) Str::uuid(), 'user_id' => $u->id, 'direction_scope_type' => 'emitter',
            'direction_scope_id' => $a->id, 'sub_entity_code' => $s->code, 'direction_label' => $s->name,
        ]);

        return $u;
    }

    private function receivedCourrier(IssuingAdministration $from, IssuingAdministration $to): Courrier
    {
        return Courrier::create([
            'id' => (string) Str::uuid(), 'numero' => 'D-0001', 'type' => 'depart', 'objet' => 'Objet reçu visible',
            'urgence' => 'normale', 'date_emission' => now()->toDateString(), 'statut' => 'en_attente',
            'administration_id' => $from->id, 'emetteur_administration_id' => $from->id,
            'destinataire_administration_id' => $to->id,
        ]);
    }

    public function test_reception_requires_courrier_reception_permission(): void
    {
        $a = $this->admin('A');
        $dir = $this->entity($a);
        $withListOnly = $this->user($a, $dir, ['courrier.liste']);
        $withReception = $this->user($a, $dir, ['courrier.reception']);

        $this->actingAs($withListOnly)->get(route('courrier.reception'))->assertForbidden();
        $this->actingAs($withReception)->get(route('courrier.reception'))->assertOk();
    }

    public function test_child_entity_user_does_not_see_courriers_received_by_parent(): void
    {
        $sender = $this->admin('Émettrice');
        $dest = $this->admin('Destinataire');
        $parent = $this->entity($dest);
        $child = $this->entity($dest, $parent->code);
        $this->receivedCourrier($sender, $dest);

        $parentUser = $this->user($dest, $parent, ['courrier.reception']);
        $childUser = $this->user($dest, $child, ['courrier.reception']);

        $this->actingAs($parentUser)->get(route('courrier.reception'))->assertSee('Objet reçu visible');
        $this->actingAs($childUser)->get(route('courrier.reception'))->assertOk()->assertDontSee('Objet reçu visible');
    }

    public function test_only_cabinet_entity_receives_courriers_when_it_exists(): void
    {
        $sender = $this->admin('Émettrice');
        $dest = $this->admin('Destinataire');
        $cabType = \App\Models\DirectionType::create(['name' => 'CAB DIRCAB']);
        $otherType = \App\Models\DirectionType::create(['name' => 'Direction technique']);

        $cab = $this->entity($dest);
        $cab->update(['direction_type_id' => $cabType->id]);
        $tech = $this->entity($dest);
        $tech->update(['direction_type_id' => $otherType->id]);
        $this->receivedCourrier($sender, $dest);

        $cabUser = $this->user($dest, $cab, ['courrier.reception', 'courrier.liste']);
        $techUser = $this->user($dest, $tech, ['courrier.reception', 'courrier.liste']);

        $this->actingAs($cabUser)->get(route('courrier.reception'))->assertSee('Objet reçu visible');
        $this->actingAs($techUser)->get(route('courrier.reception'))->assertDontSee('Objet reçu visible');
        // L'onglet n'est pas proposé aux autres entités
        $this->actingAs($techUser)->get(route('courrier.liste'))->assertDontSee(route('courrier.reception'));
        $this->actingAs($cabUser)->get(route('courrier.liste'))->assertSee(route('courrier.reception'));
    }

    public function test_cabinet_entity_with_a_parent_still_receives_courriers(): void
    {
        $sender = $this->admin('Émettrice');
        $dest = $this->admin('Destinataire');
        $cabType = \App\Models\DirectionType::create(['name' => 'CABINET DIRCAB']);

        $root = $this->entity($dest);
        $cab = $this->entity($dest, $root->code);
        $cab->update(['direction_type_id' => $cabType->id]);
        $this->receivedCourrier($sender, $dest);

        $cabUser = $this->user($dest, $cab, ['courrier.reception', 'courrier.liste']);
        $rootUser = $this->user($dest, $root, ['courrier.reception', 'courrier.liste']);

        $this->actingAs($cabUser)->get(route('courrier.reception'))->assertSee('Objet reçu visible');
        $this->actingAs($rootUser)->get(route('courrier.reception'))->assertDontSee('Objet reçu visible');
    }

    public function test_migration_grants_reception_to_profiles_having_liste(): void
    {
        $a = $this->admin('A');
        $p = AdministrationProfile::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'administration_type' => 'emitter',
            'name' => 'LEGACY', 'permissions' => ['menuPermissions' => ['courrier.liste', 'courrier.archives']],
        ]);
        $q = AdministrationProfile::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'administration_type' => 'emitter',
            'name' => 'OTHER', 'permissions' => ['menuPermissions' => ['courrier.archives']],
        ]);

        (require base_path('database/migrations/2026_12_26_000001_grant_courrier_reception_to_profiles_with_liste.php'))->up();

        $this->assertContains('courrier.reception', $p->fresh()->permissions['menuPermissions']);
        $this->assertNotContains('courrier.reception', $q->fresh()->permissions['menuPermissions']);
    }
}
