<?php

namespace Tests\Feature;

use App\Models\ActRequestSubmission;
use App\Models\IssuingAdministration;
use App\Models\MobileMoneyProviderConfig;
use App\Models\RequestedAct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestedActPaymentProviderTest extends TestCase
{
    use RefreshDatabase;

    private function adminWithTwoProviders(): array
    {
        $a = IssuingAdministration::create(['id' => (string) Str::uuid(), 'name' => 'Ministère Test', 'code' => 'M-' . Str::random(5), 'is_active' => true]);
        $cfg = fn (string $provider) => MobileMoneyProviderConfig::create([
            'administration_id' => $a->id, 'administration_type' => 'emitter', 'provider' => $provider, 'is_active' => true,
            'endpoint' => 'https://example.test', 'environment' => 'sandbox', 'currency' => 'XOF',
            'api_key' => 'k', 'api_secret' => 's', 'merchant_id' => 'm', 'verify_ssl' => true,
        ]);

        return [$a, $cfg('orange_money'), $cfg('wave')];
    }

    private function paidAct(IssuingAdministration $a, ?array $providers): RequestedAct
    {
        return RequestedAct::create([
            'id' => (string) Str::uuid(), 'administration_id' => $a->id, 'document_name' => 'Extrait',
            'required_documents' => [], 'applicant_fields' => [], 'is_active' => true, 'is_paid' => true, 'amount' => 2000,
            'payment_providers' => $providers,
        ]);
    }

    private function submission(IssuingAdministration $a, RequestedAct $act): ActRequestSubmission
    {
        $this->post(route('public.act-requests.store', [$a->id, $act->id]), [
            'applicant_full_name' => 'Jean Test', 'applicant_email' => 'jean@example.com', 'applicant_phone' => '0708091011', 'nni' => '1234567890123',
        ]);

        return ActRequestSubmission::where('requested_act_id', $act->id)->firstOrFail();
    }

    public function test_admin_saves_the_imposed_payment_providers(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        [$a] = $this->adminWithTwoProviders();

        $this->post(route('admin.requested-acts.store'), [
            'administration_id' => $a->id, 'document_name' => 'Acte payant', 'is_paid' => '1', 'amount' => '1500',
            'payment_providers' => ['orange_money', 'invalide'],
        ])->assertSessionHasErrors('payment_providers.1');

        $this->post(route('admin.requested-acts.store'), [
            'administration_id' => $a->id, 'document_name' => 'Acte payant', 'is_paid' => '1', 'amount' => '1500',
            'payment_providers' => ['orange_money'],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['orange_money'], RequestedAct::where('document_name', 'Acte payant')->firstOrFail()->payment_providers);

        // Acte non payant : aucun moyen de paiement conservé
        $this->post(route('admin.requested-acts.store'), [
            'administration_id' => $a->id, 'document_name' => 'Acte gratuit', 'is_paid' => '0', 'payment_providers' => ['wave'],
        ]);
        $this->assertNull(RequestedAct::where('document_name', 'Acte gratuit')->firstOrFail()->payment_providers);
    }

    public function test_requested_acts_screen_renders_with_imposed_providers(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        [$a] = $this->adminWithTwoProviders();
        $act = $this->paidAct($a, ['wave', 'orange_money']);

        $this->get(route('admin.index', ['tab' => 'requested-acts']))
            ->assertOk()
            ->assertSee('Wave / Orange Money');
        $this->get(route('admin.index', ['tab' => 'requested-acts', 'edit_act' => $act->id]))->assertOk();
    }

    public function test_payment_page_only_offers_the_imposed_provider_and_refuses_others(): void
    {
        [$a, $orange, $wave] = $this->adminWithTwoProviders();
        $act = $this->paidAct($a, ['wave']);
        $submission = $this->submission($a, $act);

        $page = $this->get(route('public.act-requests.payment', $submission->tracking_token))->assertOk();
        $page->assertSee($wave->id, false);
        $page->assertDontSee($orange->id, false);

        $this->postJson(route('public.act-requests.payment.initiate', $submission->tracking_token), ['provider_config_id' => $orange->id])
            ->assertStatus(422);
    }

    public function test_without_imposed_provider_all_configured_ones_are_offered(): void
    {
        [$a, $orange, $wave] = $this->adminWithTwoProviders();
        $act = $this->paidAct($a, null);
        $submission = $this->submission($a, $act);

        $page = $this->get(route('public.act-requests.payment', $submission->tracking_token))->assertOk();
        $page->assertSee($wave->id, false);
        $page->assertSee($orange->id, false);
    }
}
