<?php

namespace Tests\Feature;

use App\Models\AdministrationProfile;
use App\Models\IssuingAdministration;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeavePlan;
use App\Models\PersonnelLeaveRequest;
use App\Models\PersonnelLeaveType;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use App\Services\Personnel\LeavePlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class LeavePlanTest extends TestCase
{
    use RefreshDatabase;

    private $adm;
    private $lt;
    private User $director;
    private PersonnelEmployee $agent;

    private function setupBase(): void
    {
        Mail::fake();
        $this->adm = IssuingAdministration::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Admin P', 'code' => 'ADP', 'is_active' => true]);
        $this->lt = PersonnelLeaveType::forceCreate(['id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $this->adm->id, 'code' => 'ANNUEL', 'name' => 'Congé annuel', 'unit' => 'day']);
        $profile = AdministrationProfile::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Directeur', 'administration_id' => $this->adm->id]);
        $this->director = User::factory()->create(['email' => 'dir@example.test', 'name' => 'Directeur']);
        $this->director->forceFill(['profile_id' => $profile->id])->save();
        UserDirectionAssignment::create(['user_id' => $this->director->id, 'direction_scope_type' => 'emitter', 'direction_scope_id' => $this->adm->id, 'direction_label' => 'Direction']);
        $this->agent = PersonnelEmployee::forceCreate([
            'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
            'employee_number' => 'M-1', 'first_name' => 'Ag', 'last_name' => 'Ent', 'email' => 'agent@example.test',
            'user_id' => $this->director->id,
        ]);
        $linkedAgent = User::factory()->create(['email' => 'agent@example.test', 'name' => 'Agent']);
        $this->agent->forceFill(['linked_user_id' => $linkedAgent->id])->save();
    }

    public function test_plan_goes_through_the_chain_and_agent_is_invited_one_month_before_then_reminded(): void
    {
        $this->setupBase();
        $svc = app(LeavePlanService::class);
        $start = now()->addDays(60)->startOfDay();

        $plan = $svc->submit($this->agent, $start, $start->copy()->addDays(9), 'Vacances', null);
        $this->assertSame('pending', $plan->status);
        $this->assertSame(10.0, $plan->planned_days);
        $this->assertSame($this->director->id, $plan->currentApproverId());
        $this->assertDatabaseHas('notifications', ['recipient_id' => $this->director->id, 'title' => 'Planning de congé à valider']);

        // Chevauchement refusé ; au-delà de 30 jours cumulés refusé ; sinon un 2e planning est possible
        try {
            $svc->submit($this->agent, $start->copy()->addDays(5), $start->copy()->addDays(12), null, null);
            $this->fail('Chevauchement accepté');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('planned_start_date', $e->errors());
        }
        try {
            $svc->submit($this->agent, $start->copy()->addDays(30), $start->copy()->addDays(55), null, null); // 26 j > 20 restants
            $this->fail('Dépassement de 30 jours accepté');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('planned_end_date', $e->errors());
        }
        $this->assertSame(20.0, $svc->remainingDays($this->agent->id, $start->year));
        if ($start->year === $start->copy()->addDays(30)->year) {
            $second = $svc->submit($this->agent, $start->copy()->addDays(30), $start->copy()->addDays(49), null, null);
            $this->assertSame(0.0, $svc->remainingDays($this->agent->id, $start->year));
            $svc->cancel($second, null);
            $this->assertSame(20.0, $svc->remainingDays($this->agent->id, $start->year));
        }
        // Un autre utilisateur ne peut pas valider
        $stranger = User::factory()->create(['email' => 'x@example.test']);
        try {
            $svc->decide($plan, $stranger, 'approved', null);
            $this->fail('Valideur étranger accepté');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('status', $e->errors());
        }

        $plan = $svc->decide($plan, $this->director, 'approved', 'OK');
        $this->assertSame('approved', $plan->status);
        // Validé à plus d'un mois de la date : pas d'invitation immédiate
        $this->assertNull($plan->notice_sent_at);

        // Avant J-1 mois : rien
        $this->assertSame(['invited' => 0, 'reminded' => 0], $svc->runNotices($start->copy()->subMonthNoOverflow()->subDay()));

        // À J-1 mois : invitation
        $d1 = $start->copy()->subMonthNoOverflow();
        $this->assertSame(['invited' => 1, 'reminded' => 0], $svc->runNotices($d1));
        $this->assertNotNull($plan->fresh()->notice_sent_at);
        $this->assertDatabaseHas('notifications', ['title' => 'Il est temps de déposer votre demande de congé']);

        // Pas de relance avant 2 jours, ni de seconde invitation
        $this->assertSame(['invited' => 0, 'reminded' => 0], $svc->runNotices($d1->copy()->addDay()));
        $this->assertSame(['invited' => 0, 'reminded' => 1], $svc->runNotices($d1->copy()->addDays(2)->addHour()));
        // Une seule relance
        $this->assertSame(['invited' => 0, 'reminded' => 0], $svc->runNotices($d1->copy()->addDays(5)));
    }

    public function test_no_reminder_when_request_already_filed_and_immediate_invite_when_validated_late(): void
    {
        $this->setupBase();
        $svc = app(LeavePlanService::class);
        $start = now()->addDays(20)->startOfDay();

        $plan = $svc->submit($this->agent, $start, $start->copy()->addDays(4), null, null);
        $plan = $svc->decide($plan, $this->director, 'approved', null);
        // Validé à moins d'un mois : invitation immédiate
        $this->assertNotNull($plan->notice_sent_at);

        PersonnelLeaveRequest::forceCreate([
            'id' => (string) Str::uuid(), 'employee_id' => $this->agent->id, 'leave_type_id' => $this->lt->id,
            'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
            'start_date' => $start->toDateString(), 'end_date' => $start->copy()->addDays(4)->toDateString(), 'requested_days' => 5, 'status' => 'pending',
        ]);
        $this->assertSame(['invited' => 0, 'reminded' => 0], $svc->runNotices(now()->addDays(3)));
    }

    public function test_rejected_plan_can_be_replaced_and_past_dates_refused(): void
    {
        $this->setupBase();
        $svc = app(LeavePlanService::class);
        $start = now()->addDays(40)->startOfDay();

        $plan = $svc->submit($this->agent, $start, $start->copy()->addDays(5), null, null);
        $this->assertSame('rejected', $svc->decide($plan, $this->director, 'rejected', 'Période chargée')->status);
        $this->assertSame('pending', $svc->submit($this->agent, $start->copy()->addDays(10), $start->copy()->addDays(15), null, null)->status);

        $this->expectException(ValidationException::class);
        $svc->submit($this->agent, now()->subDays(3), now()->addDays(2), null, null);
    }

    public function test_screens_render_and_post_creates_plan(): void
    {
        $this->setupBase();
        $linked = User::find($this->agent->linked_user_id);
        $linked->forceFill(['role' => 'admin'])->save();

        $start = now()->addDays(45)->toDateString();
        $this->actingAs($linked)->post(route('admin.personnel.leave-plans.store'), [
            'employee_id' => $this->agent->id, 'planned_start_date' => $start, 'planned_days' => 6,
        ])->assertRedirect();
        $this->assertSame(1, PersonnelLeavePlan::count());
        $this->assertSame(6.0, PersonnelLeavePlan::first()->planned_days);
        $plan = PersonnelLeavePlan::first();
        $this->assertSame($plan->planned_start_date->copy()->addDays(5)->toDateString(), $plan->planned_end_date->toDateString());
        $this->assertFalse($plan->returnDate()->isWeekend());
        $this->assertTrue($plan->returnDate()->gt($plan->planned_end_date));

        $html = \Illuminate\Support\Facades\View::make('admin.partials.leave-plan-agent', ['agentSpaceEmployee' => $this->agent])->render();
        $this->assertStringContainsString('Mes plannings', $html);
        $this->assertStringContainsString('En validation', $html);

        $this->actingAs($this->director);
        $html2 = \Illuminate\Support\Facades\View::make('admin.partials.leave-plan-validation')->render();
        $this->assertStringContainsString('Planning de congé à valider', $html2);
        $this->assertStringContainsString('M-1', $html2);
    }

    public function test_chain_without_director_is_accepted_for_a_plan(): void
    {
        $this->setupBase();
        $plain = AdministrationProfile::forceCreate(['id' => (string) Str::uuid(), 'name' => 'Chef de service', 'administration_id' => $this->adm->id]);
        $this->director->forceFill(['profile_id' => $plain->id])->save();

        $start = now()->addDays(40)->startOfDay();
        $plan = app(LeavePlanService::class)->submit($this->agent, $start, $start->copy()->addDays(4), null, null);
        $this->assertSame($this->director->id, $plan->currentApproverId());
        $this->assertSame('approved', app(LeavePlanService::class)->decide($plan, $this->director, 'approved', null)->status);
    }

    public function test_chain_goes_through_chef_de_service_and_sous_directeur_up_to_dir_cab(): void
    {
        $this->setupBase();
        $mk = function (string $name, string $email, ?string $superiorId) {
            $prof = AdministrationProfile::forceCreate(['id' => (string) Str::uuid(), 'name' => $name, 'administration_id' => $this->adm->id]);
            $u = User::factory()->create(['email' => $email, 'name' => $name]);
            $u->forceFill(['profile_id' => $prof->id])->save();
            PersonnelEmployee::forceCreate([
                'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
                'employee_number' => 'M-' . Str::random(5), 'first_name' => 'X', 'last_name' => $name, 'email' => $email, 'user_id' => $superiorId,
            ]);

            return $u;
        };
        $cab = $mk('DIR CAB', 'cab@example.test', null);
        $sd = $mk('SOUS DIRECTEUR', 'sd@example.test', $cab->id);
        $cs = $mk('CHEF DE SERVICE', 'cs@example.test', $sd->id);
        $this->agent->forceFill(['user_id' => $cs->id])->save();

        $svc = app(LeavePlanService::class);
        $steps = $svc->buildChain($this->agent->fresh());
        $this->assertSame([$cs->id, $sd->id, $cab->id], array_column($steps, 'user_id'));

        $this->assertTrue($svc->isTopProfile('CHEF CAB'));
        $this->assertTrue($svc->isTopProfile('Directeur Général'));
        $this->assertTrue($svc->isTopProfile('Directeur de Cabinet'));
        $this->assertFalse($svc->isTopProfile('Sous-Directeur'));
        $this->assertFalse($svc->isTopProfile('Chef de service'));
    }

    public function test_planning_overview_by_direction_is_reserved_to_rh_and_drh(): void
    {
        $this->setupBase();
        $svc = app(LeavePlanService::class);
        $start = now()->addDays(40)->startOfDay();
        $this->agent->forceFill(['metadata' => ['direction_centrale' => 'Direction des Études']])->save();
        $plan = $svc->submit($this->agent, $start, $start->copy()->addDays(9), null, null);
        $svc->decide($plan, $this->director, 'approved', null);

        $drhProfile = AdministrationProfile::forceCreate(['id' => (string) Str::uuid(), 'name' => 'DRH', 'administration_id' => $this->adm->id]);
        $drh = User::factory()->create(['email' => 'drh@example.test']);
        $drh->forceFill(['profile_id' => $drhProfile->id])->save();
        $superAdmin = User::factory()->create(['email' => 'sa@example.test', 'role' => 'admin']);
        $plainUser = User::factory()->create(['email' => 'plain@example.test']);

        $this->assertTrue($svc->canViewPlanning($drh));
        $this->assertTrue($svc->canViewPlanning($superAdmin));
        $this->assertFalse($svc->canViewPlanning($plainUser));
        $this->assertFalse($svc->canViewPlanning($this->director));

        $this->actingAs($drh);
        request()->merge(['planning_year' => $start->year]);
        $html = \Illuminate\Support\Facades\View::make('admin.partials.leave-plan-overview', ['adminScope' => null])->render();
        $this->assertStringContainsString('Direction des Études', $html);
        $this->assertStringContainsString('M-1', $html);
        $this->assertStringContainsString('Validé', $html);
        $this->assertStringContainsString('10 jour(s) planifié(s)', $html);
    }

    public function test_planning_overview_can_be_sorted_by_direction(): void
    {
        $this->setupBase();
        $svc = app(LeavePlanService::class);
        $start = now()->addDays(40)->startOfDay();
        $this->agent->forceFill(['metadata' => ['direction_centrale' => 'Alpha']])->save();
        $svc->submit($this->agent, $start, $start->copy()->addDays(4), null, null);
        $other = PersonnelEmployee::forceCreate([
            'id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'administration_id' => $this->adm->id,
            'employee_number' => 'M-2', 'first_name' => 'Zed', 'last_name' => 'Zulu', 'email' => 'z@example.test',
            'user_id' => $this->director->id, 'metadata' => ['direction_centrale' => 'Zeta'],
        ]);
        $svc->submit($other, $start, $start->copy()->addDays(4), null, null);

        $superAdmin = User::factory()->create(['email' => 'sa@example.test', 'role' => 'admin']);
        $this->actingAs($superAdmin);
        $render = function (array $q) use ($start) {
            request()->replace(array_merge(['planning_year' => $start->year, 'planning_status' => 'all'], $q));

            $html = \Illuminate\Support\Facades\View::make('admin.partials.leave-plan-overview', ['adminScope' => null])->render();

            return substr($html, strpos($html, '<tbody>'));
        };

        $asc = $render(['planning_sort' => 'direction', 'planning_order' => 'asc']);
        $this->assertLessThan(strpos($asc, 'Zeta'), strpos($asc, 'Alpha'));
        $desc = $render(['planning_sort' => 'direction', 'planning_order' => 'desc']);
        $this->assertLessThan(strpos($desc, 'Alpha'), strpos($desc, 'Zeta'));
        $list = $render(['planning_view' => 'list', 'planning_sort' => 'direction', 'planning_order' => 'desc']);
        $this->assertLessThan(strpos($list, 'M-1'), strpos($list, 'M-2'));
        $this->assertStringContainsString('Direction ▼', \Illuminate\Support\Facades\View::make('admin.partials.leave-plan-overview', ['adminScope' => null])->render());
    }
}
