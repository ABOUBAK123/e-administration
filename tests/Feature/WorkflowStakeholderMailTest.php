<?php

namespace Tests\Feature;

use App\Mail\WorkflowNotificationMail;
use App\Models\AdministrationProfile;
use App\Models\IssuingAdministration;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkflowStakeholderMailTest extends TestCase
{
    use RefreshDatabase;

    private function setupWorkflow(): array
    {
        $a = IssuingAdministration::create(['id' => (string) Str::uuid(), 'name' => 'Adm', 'code' => 'A-' . Str::random(5), 'is_active' => true]);
        $p = AdministrationProfile::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'administration_type' => 'emitter',
            'name' => 'P', 'permissions' => ['menuPermissions' => ['workflows', 'workflows.view', 'workflows.create']],
        ]);
        $creator = User::factory()->create(['profile_id' => $p->id, 'status' => 'active', 'email' => 'createur@adm.test']);
        $colleague = User::factory()->create(['profile_id' => $p->id, 'status' => 'active', 'email' => 'collegue@adm.test']);
        $validator = User::factory()->create(['profile_id' => $p->id, 'status' => 'active', 'email' => 'validateur@adm.test']);

        $wf = Workflow::create([
            'id' => (string) Str::uuid(), 'name' => 'WF test', 'description' => 'd', 'status' => 'active',
            'created_by' => $creator->id, 'docs_to_sign' => [], 'attached_docs' => [],
        ]);
        WorkflowStep::create([
            'id' => (string) Str::uuid(), 'workflow_id' => $wf->id, 'order' => 1, 'name' => 'Validation',
            'type' => 'review', 'assignee_id' => $validator->id, 'description' => 'v', 'requires_signature' => false,
        ]);

        return [$creator, $wf];
    }

    public function test_checked_start_stage_sends_mail_to_to_and_cc(): void
    {
        Mail::fake();
        [$creator, $wf] = $this->setupWorkflow();

        $this->actingAs($creator)->postJson(route('workflows.execute', $wf), [
            'notification_config' => [
                'enabled' => true, 'emails' => ['collegue@adm.test'], 'cc' => ['externe@autre.test'],
                'stages' => ['onValidationStep' => true, 'onSignatureStep' => true, 'onApproved' => true, 'onRejected' => false, 'onCompleted' => true],
            ],
        ])->assertOk();

        Mail::assertSent(WorkflowNotificationMail::class, fn ($m) => $m->hasTo('collegue@adm.test') && $m->hasCc('externe@autre.test'));

        // Compte rendu visible pour le créateur
        $this->assertDatabaseHas('notifications', ['recipient_id' => $creator->id, 'title' => 'E-mail de notification envoyé']);
    }

    public function test_creator_is_told_when_no_valid_recipient(): void
    {
        Mail::fake();
        [$creator, $wf] = $this->setupWorkflow();

        // L'adresse To saisie n'appartient pas à l'administration : elle est écartée, aucun mail ne part.
        $this->actingAs($creator)->postJson(route('workflows.execute', $wf), [
            'notification_config' => [
                'enabled' => true, 'emails' => ['inconnu@ailleurs.test'], 'cc' => [],
                'stages' => ['onValidationStep' => true],
            ],
        ])->assertOk();

        Mail::assertNotSent(WorkflowNotificationMail::class, fn ($m) => $m->hasTo('inconnu@ailleurs.test'));
        $this->assertDatabaseHas('notifications', ['recipient_id' => $creator->id, 'title' => 'E-mail de notification NON envoyé']);
    }

    public function test_unchecked_stage_sends_no_stakeholder_mail(): void
    {
        Mail::fake();
        [$creator, $wf] = $this->setupWorkflow();

        $this->actingAs($creator)->postJson(route('workflows.execute', $wf), [
            'notification_config' => [
                'enabled' => true, 'emails' => ['collegue@adm.test'], 'cc' => [],
                'stages' => ['onValidationStep' => false, 'onSignatureStep' => false],
            ],
        ])->assertOk();

        Mail::assertNotSent(WorkflowNotificationMail::class, fn ($m) => $m->hasTo('collegue@adm.test'));
    }
}
