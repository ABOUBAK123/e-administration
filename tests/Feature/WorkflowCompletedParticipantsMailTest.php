<?php

namespace Tests\Feature;

use App\Mail\WorkflowNotificationMail;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class WorkflowCompletedParticipantsMailTest extends TestCase
{
    use RefreshDatabase;

    public function test_signers_and_validators_receive_workflow_completed_mail_once(): void
    {
        Mail::fake();

        $creator = User::factory()->create(['email' => 'creator@example.test', 'name' => 'Initiateur']);
        $validator = User::factory()->create(['email' => 'validator@example.test', 'name' => 'Valideur']);
        $signer = User::factory()->create(['email' => 'signer@example.test', 'name' => 'Signataire']);

        $workflow = Workflow::create([
            'id' => (string) Str::uuid(),
            'name' => 'Circuit test',
            'description' => 'x',
            'status' => 'active',
            'created_by' => $creator->id,
            'docs_to_sign' => [],
            'attached_docs' => [],
        ]);

        // Le valideur apparait deux fois ; l'initiateur est aussi assigne a une etape.
        foreach ([[1, $validator, false], [2, $signer, true], [3, $validator, false], [4, $creator, false]] as [$order, $user, $sign]) {
            WorkflowStep::create([
                'id' => (string) Str::uuid(),
                'workflow_id' => $workflow->id,
                'order' => $order,
                'name' => 'Etape ' . $order,
                'type' => $sign ? 'sign' : 'approve',
                'assignee_id' => $user->id,
                'requires_signature' => $sign,
            ]);
        }

        NotificationService::workflowCompleted($workflow, 'Signataire');

        foreach (['validator@example.test', 'signer@example.test', 'creator@example.test'] as $email) {
            $this->assertSame(1, Mail::sent(WorkflowNotificationMail::class, fn ($m) => $m->hasTo($email))->count(), $email);
        }
    }
}
