<?php

namespace Tests\Feature;

use App\Models\AdministrationProfile;
use App\Models\AdministrationSmtpSetting;
use App\Models\IssuingAdministration;
use App\Models\SubEntity;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class CourrierDepartRecipientNotificationTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $name): array
    {
        $a = IssuingAdministration::create([
            'id' => (string) Str::uuid(), 'name' => $name, 'code' => 'A-' . Str::random(6), 'is_active' => true,
        ]);
        $s = SubEntity::create([
            'id' => (string) Str::uuid(), 'scope_type' => 'emitter', 'scope_id' => $a->id,
            'name' => 'Direction', 'code' => 'D-' . Str::random(5), 'is_active' => true,
        ]);

        return [$a, $s];
    }

    private function user(IssuingAdministration $a, SubEntity $s, array $perms, string $status = 'active'): User
    {
        $profile = AdministrationProfile::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'administration_type' => 'emitter',
            'name' => 'P-' . Str::random(5), 'permissions' => ['menuPermissions' => $perms],
        ]);
        $u = User::factory()->create([
            'profile_id' => $profile->id, 'status' => $status, 'email' => Str::random(8) . '@example.test',
        ]);
        UserDirectionAssignment::create([
            'id' => (string) Str::uuid(), 'user_id' => $u->id, 'direction_scope_type' => 'emitter',
            'direction_scope_id' => $a->id, 'sub_entity_code' => $s->code, 'direction_label' => $s->name,
        ]);

        return $u;
    }

    public function test_depart_notifies_and_emails_reception_users_of_recipient_administration(): void
    {
        Mail::fake();

        [$sender, $senderDir] = $this->admin('Administration Émettrice');
        [$dest, $destDir] = $this->admin('Administration Destinataire');

        $agent = $this->user($sender, $senderDir, ['courrier.enregistrement']);
        $receiver = $this->user($dest, $destDir, ['courrier.reception']);
        $other = $this->user($dest, $destDir, ['courrier.imputation']);
        $inactive = $this->user($dest, $destDir, ['courrier.reception'], 'inactive');

        AdministrationSmtpSetting::create([
            'id' => (string) Str::uuid(), 'administration_id' => $sender->id, 'administration_type' => 'emitter',
            'mail_host' => 'smtp.example.test', 'mail_port' => 587, 'mail_username' => 'no-reply@example.test',
            'mail_password' => 'secret', 'mail_encryption' => 'tls', 'mail_from_address' => 'no-reply@example.test',
            'mail_from_name' => 'E-Administration',
        ]);

        $this->actingAs($agent)->post(route('courrier.store'), [
            'type_courrier' => 'depart',
            'objet' => 'Objet du courrier départ',
            'urgence' => 'normale',
            'date_emission' => now()->toDateString(),
            'destinataire' => 'Destinataire',
            'destinataire_administration_id' => $dest->id,
        ])->assertRedirect();

        $this->assertDatabaseHas('notifications', ['recipient_id' => $receiver->id, 'title' => 'Nouveau courrier reçu']);
        $this->assertDatabaseMissing('notifications', ['recipient_id' => $other->id, 'title' => 'Nouveau courrier reçu']);
        $this->assertDatabaseMissing('notifications', ['recipient_id' => $inactive->id, 'title' => 'Nouveau courrier reçu']);
        $this->assertDatabaseMissing('notifications', ['recipient_id' => $agent->id, 'title' => 'Nouveau courrier reçu']);
    }

    public function test_editing_depart_notifies_only_when_recipient_changes(): void
    {
        Mail::fake();

        [$sender, $senderDir] = $this->admin('Administration Émettrice');
        [$destA, $destADir] = $this->admin('Destinataire A');
        [$destB, $destBDir] = $this->admin('Destinataire B');

        $agent = $this->user($sender, $senderDir, ['courrier.enregistrement', 'courrier.liste']);
        $userA = $this->user($destA, $destADir, ['courrier.reception']);
        $userB = $this->user($destB, $destBDir, ['courrier.reception']);

        $this->actingAs($agent)->post(route('courrier.store'), [
            'type_courrier' => 'depart', 'objet' => 'Objet', 'urgence' => 'normale',
            'date_emission' => now()->toDateString(), 'destinataire' => 'X',
            'destinataire_administration_id' => $destA->id,
        ])->assertRedirect();

        $courrier = \App\Models\Courrier::where('objet', 'Objet')->firstOrFail();
        $payload = fn (string $destId, string $objet) => [
            'objet' => $objet, 'urgence' => 'normale', 'date_emission' => now()->toDateString(),
            'destinataire' => 'X', 'destinataire_administration_id' => $destId,
        ];

        // Même destinataire : pas de nouvelle notification
        $this->actingAs($agent)->put(route('courrier.update', $courrier), $payload($destA->id, 'Objet modifié'))->assertRedirect();
        $this->assertSame(1, \App\Models\Notification::where('recipient_id', $userA->id)->where('title', 'Nouveau courrier reçu')->count());
        $this->assertDatabaseMissing('notifications', ['recipient_id' => $userB->id, 'title' => 'Nouveau courrier reçu']);

        // Destinataire changé : le nouveau est notifié
        $this->actingAs($agent)->put(route('courrier.update', $courrier), $payload($destB->id, 'Objet modifié'))->assertRedirect();
        $this->assertDatabaseHas('notifications', ['recipient_id' => $userB->id, 'title' => 'Nouveau courrier reçu']);
        $this->assertSame(1, \App\Models\Notification::where('recipient_id', $userA->id)->where('title', 'Nouveau courrier reçu')->count());
    }
}
