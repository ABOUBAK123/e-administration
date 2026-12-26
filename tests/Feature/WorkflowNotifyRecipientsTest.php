<?php

namespace Tests\Feature;

use App\Models\AdministrationProfile;
use App\Models\IssuingAdministration;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkflowNotifyRecipientsTest extends TestCase
{
    use RefreshDatabase;

    public function test_to_recipients_are_limited_to_allowed_addresses_but_cc_is_free(): void
    {
        $config = NotificationService::sanitizeNotificationConfig([
            'enabled' => true,
            'emails' => 'agent@admin.test, intrus@autre.test, AGENT2@admin.test',
            'cc' => ['externe@autre.test'],
            'stages' => ['onApproved' => true],
        ], ['agent@admin.test', 'agent2@admin.test']);

        $this->assertSame(['agent@admin.test', 'agent2@admin.test'], $config['emails']);
        $this->assertSame(['externe@autre.test'], $config['cc']);

        // Sans liste de restriction : comportement historique
        $free = NotificationService::sanitizeNotificationConfig(['enabled' => true, 'emails' => 'a@x.test'], null);
        $this->assertSame(['a@x.test'], $free['emails']);
    }

    public function test_workflow_page_only_offers_users_of_the_connected_users_administration(): void
    {
        $mk = function (string $name): array {
            $a = IssuingAdministration::create(['id' => (string) Str::uuid(), 'name' => $name, 'code' => 'A-' . Str::random(6), 'is_active' => true]);
            $p = AdministrationProfile::create([
                'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'administration_type' => 'emitter',
                'name' => 'P-' . Str::random(4), 'permissions' => ['menuPermissions' => ['workflows']],
            ]);

            return [$a, $p];
        };
        [, $pA] = $mk('Admin A');
        [, $pB] = $mk('Admin B');

        $me = User::factory()->create(['profile_id' => $pA->id, 'status' => 'active', 'email' => 'moi@admin-a.test']);
        User::factory()->create(['profile_id' => $pA->id, 'status' => 'active', 'email' => 'collegue@admin-a.test']);
        User::factory()->create(['profile_id' => $pB->id, 'status' => 'active', 'email' => 'etranger@admin-b.test']);

        $html = $this->actingAs($me)->get(route('workflows.index'))->assertOk()->getContent();

        $this->assertStringContainsString('collegue@admin-a.test', $html);
        $this->assertStringNotContainsString('etranger@admin-b.test', $html);
    }
}
