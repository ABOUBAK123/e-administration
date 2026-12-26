<?php

namespace Tests\Feature;

use App\Models\AdministrationProfile;
use App\Models\AppSetting;
use App\Models\ChatMessage;
use App\Models\IssuingAdministration;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChatSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(string $name): IssuingAdministration
    {
        return IssuingAdministration::create([
            'id' => (string) Str::uuid(), 'name' => $name, 'code' => 'A-' . Str::random(6), 'is_active' => true,
        ]);
    }

    private function user(IssuingAdministration $a, string $name = null): User
    {
        $profile = AdministrationProfile::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'administration_type' => 'emitter',
            'name' => 'P-' . Str::random(5), 'permissions' => ['menuPermissions' => ['dashboard']],
        ]);

        return User::factory()->create(['profile_id' => $profile->id, 'status' => 'active', 'name' => $name ?? 'User ' . Str::random(4)]);
    }

    private function dm(User $a, User $b): string
    {
        $ids = [(string) $a->id, (string) $b->id];
        sort($ids);

        return 'dm_' . implode('_', $ids);
    }

    public function test_direct_conversation_is_private_to_its_two_participants(): void
    {
        $a = $this->admin('A');
        $alice = $this->user($a);
        $bob = $this->user($a);
        $eve = $this->user($a);
        $room = $this->dm($alice, $bob);

        $this->actingAs($alice)->postJson('/chat/send', ['text' => 'secret', 'room' => $room])->assertCreated();
        $this->assertDatabaseHas('chat_messages', ['sender_id' => $alice->id, 'recipient_id' => $bob->id, 'type' => 'direct']);

        $this->actingAs($bob)->getJson('/chat/messages?room=' . $room)->assertOk()->assertJsonFragment(['text' => 'secret']);
        $this->actingAs($eve)->getJson('/chat/messages?room=' . $room)->assertForbidden();
        $this->actingAs($eve)->postJson('/chat/send', ['text' => 'intrusion', 'room' => $room])->assertForbidden();
        $this->assertDatabaseMissing('chat_messages', ['text' => 'intrusion']);
    }

    public function test_direct_message_notification_links_to_the_conversation(): void
    {
        $a = $this->admin('A');
        $alice = $this->user($a);
        $bob = $this->user($a);

        $this->actingAs($alice)->postJson('/chat/send', ['text' => 'salut', 'room' => $this->dm($alice, $bob)])->assertCreated();

        $notification = \App\Models\Notification::where('recipient_id', $bob->id)->latest('created_at')->firstOrFail();
        $this->assertSame(route('chat.index', ['with' => $alice->id]), $notification->action_url);

        // Le lien ouvre la page du chat
        $this->actingAs($bob)->get($notification->action_url)->assertOk();
    }

    public function test_unknown_rooms_are_refused_and_recipient_cannot_be_forged(): void
    {
        $a = $this->admin('A');
        $alice = $this->user($a);
        $bob = $this->user($a);

        $this->actingAs($alice)->getJson('/chat/messages?room=secret-room')->assertForbidden();
        $this->actingAs($alice)->postJson('/chat/send', ['text' => 'x', 'room' => 'secret-room', 'recipient_id' => $bob->id])->assertForbidden();

        // recipient_id envoyé par le client sur un salon commun : ignoré
        $this->actingAs($alice)->postJson('/chat/send', ['text' => 'hello', 'room' => 'general', 'recipient_id' => $bob->id])->assertCreated();
        $this->assertDatabaseHas('chat_messages', ['text' => 'hello', 'recipient_id' => null, 'type' => 'group']);
    }

    public function test_group_rooms_are_separated_per_administration(): void
    {
        $a = $this->admin('A');
        $b = $this->admin('B');
        $ua = $this->user($a);
        $ua2 = $this->user($a);
        $ub = $this->user($b);

        $this->actingAs($ua)->postJson('/chat/send', ['text' => 'pour A', 'room' => 'general'])->assertCreated();

        $this->actingAs($ua2)->getJson('/chat/messages?room=general')->assertJsonFragment(['text' => 'pour A']);
        $this->actingAs($ub)->getJson('/chat/messages?room=general')->assertOk()->assertJsonMissing(['text' => 'pour A']);
        $this->assertSame('general@' . $a->id, ChatMessage::where('text', 'pour A')->value('room'));
    }

    public function test_same_admin_scope_uses_profile_administration_and_lists_offline_contacts(): void
    {
        AppSetting::create(['key' => 'chat_scope', 'value' => 'same_admin']);
        $a = $this->admin('A');
        $b = $this->admin('B');
        $me = $this->user($a, 'Moi');
        $colleagueOnline = $this->user($a, 'Collègue en ligne');
        $colleagueOffline = $this->user($a, 'Collègue absent');
        $stranger = $this->user($b, 'Autre admin');
        Cache::put('chat:online:' . $colleagueOnline->id, true, 300);

        $list = $this->actingAs($me)->getJson('/chat/users')->assertOk()->json();
        $names = collect($list)->pluck('name')->all();

        $this->assertContains('Collègue en ligne', $names);
        $this->assertContains('Collègue absent', $names);
        $this->assertNotContains('Autre admin', $names);
        $this->assertSame('Collègue en ligne', $list[0]['name']); // connectés d'abord
        $this->assertTrue($list[0]['online']);
        $this->assertFalse(collect($list)->firstWhere('name', 'Collègue absent')['online']);

        // Message direct hors périmètre refusé
        $this->actingAs($me)->postJson('/chat/send', ['text' => 'x', 'room' => $this->dm($me, $stranger)])->assertForbidden();
        // Message à un collègue hors ligne autorisé
        $this->actingAs($me)->postJson('/chat/send', ['text' => 'ok', 'room' => $this->dm($me, $colleagueOffline)])->assertCreated();
    }
}
