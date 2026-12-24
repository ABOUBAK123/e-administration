<?php

namespace Tests\Feature;

use App\Models\ActRequestSubmission;
use App\Models\IssuingAdministration;
use App\Models\MobileMoneyProviderConfig;
use App\Models\MobileMoneyTransaction;
use App\Models\RequestedAct;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileMoneyRedirectFlowTest extends TestCase
{
    use RefreshDatabase;

    private IssuingAdministration $adm;
    private ActRequestSubmission $submission;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.mobile_money.webhook_secret' => 'whsec']);
        $this->adm = IssuingAdministration::create(['id' => (string) Str::uuid(), 'name' => 'Min', 'code' => 'M-' . Str::random(4), 'is_active' => true]);
        $act = RequestedAct::create([
            'id' => (string) Str::uuid(), 'administration_id' => $this->adm->id, 'document_name' => 'Extrait',
            'required_documents' => [], 'applicant_fields' => [], 'is_active' => true, 'is_paid' => true, 'amount' => 2000,
        ]);
        $this->post(route('public.act-requests.store', [$this->adm->id, $act->id]), [
            'applicant_full_name' => 'Jean Test', 'applicant_email' => 'j@example.com', 'applicant_phone' => '0708091011', 'nni' => '1234567890123',
        ]);
        $this->submission = ActRequestSubmission::firstOrFail();
    }

    private function cfg(string $provider, array $extra = []): MobileMoneyProviderConfig
    {
        return MobileMoneyProviderConfig::create(array_merge([
            'administration_id' => $this->adm->id, 'administration_type' => 'emitter', 'provider' => $provider, 'is_active' => true,
            'environment' => 'production', 'currency' => 'XOF', 'api_key' => 'KEY', 'api_secret' => 'SEC', 'merchant_id' => 'MK', 'verify_ssl' => true,
        ], $extra));
    }

    public function test_wave_payment_redirects_and_webhook_is_verified_with_wave(): void
    {
        $c = $this->cfg('wave');
        Http::fake([
            'api.wave.com/v1/checkout/sessions' => Http::response(['id' => 'cos-9', 'wave_launch_url' => 'https://pay.wave.com/c/cos-9']),
            'api.wave.com/v1/checkout/sessions/cos-9' => Http::sequence()
                ->push(['payment_status' => 'processing', 'checkout_status' => 'open'])
                ->push(['payment_status' => 'succeeded', 'checkout_status' => 'complete', 'amount' => '2000', 'transaction_id' => 'TW1']),
        ]);

        // Pas de numéro nécessaire pour un paiement par redirection.
        $res = $this->postJson(route('public.act-requests.payment.initiate', $this->submission->tracking_token), ['provider_config_id' => $c->id]);
        $res->assertOk()->assertJson(['ok' => true, 'redirect_url' => 'https://pay.wave.com/c/cos-9']);
        $tx = MobileMoneyTransaction::firstOrFail();
        $this->assertSame('cos-9', $tx->provider_reference);

        // Webhook forgé « succeeded » alors que Wave répond encore « processing » : rien ne change.
        $payload = ['type' => 'checkout.session.completed', 'data' => ['id' => 'cos-9', 'client_reference' => $tx->external_id, 'payment_status' => 'succeeded']];
        $this->postJson('/api/mobile-money/wave/callback?token=whsec', $payload)->assertOk();
        $this->assertSame('pending', $tx->fresh()->status);
        $this->assertSame('awaiting_payment', $this->submission->fresh()->status);

        // Wave confirme réellement : la transaction passe en succès et la demande est débloquée.
        $this->postJson('/api/mobile-money/wave/callback?token=whsec', $payload)->assertOk();
        $this->assertSame('successful', $tx->fresh()->status);
        $this->assertSame('pending', $this->submission->fresh()->status);
        $this->assertNotNull($this->submission->fresh()->paid_at);

        // Mauvais jeton : refusé.
        $this->postJson('/api/mobile-money/wave/callback?token=bad', $payload)->assertStatus(401);
    }

    public function test_orange_money_payment_redirects_and_notification_is_matched_by_notif_token(): void
    {
        $c = $this->cfg('orange_money');
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'T']),
            'api.orange.com/orange-money-webpay/ci/v1/webpayment' => Http::response(['pay_token' => 'PT', 'payment_url' => 'https://pay.orange/x', 'notif_token' => 'NT-1']),
            'api.orange.com/orange-money-webpay/ci/v1/transactionstatus' => Http::response(['status' => 'SUCCESS', 'txnid' => 'MP77']),
        ]);

        $this->postJson(route('public.act-requests.payment.initiate', $this->submission->tracking_token), ['provider_config_id' => $c->id])
            ->assertOk()->assertJson(['redirect_url' => 'https://pay.orange/x']);
        $tx = MobileMoneyTransaction::firstOrFail();
        $this->assertSame('NT-1', $tx->notif_token);

        // Orange notifie avec son notif_token (sans notre référence).
        $this->postJson('/api/mobile-money/orange_money/callback?token=whsec', ['status' => 'SUCCESS', 'notif_token' => 'NT-1', 'txnid' => 'MP77'])->assertOk();
        $tx->refresh();
        $this->assertSame('successful', $tx->status);
        $this->assertSame('MP77', $tx->financial_transaction_id);
        $this->assertSame('pending', $this->submission->fresh()->status);
    }

    public function test_mtn_still_requires_a_phone_and_unsupported_providers_are_not_offered(): void
    {
        $this->cfg('moov_money');
        $mtn = $this->cfg('mtn_money', ['endpoint' => 'https://sandbox.momodeveloper.mtn.com', 'environment' => 'sandbox', 'currency' => 'EUR']);

        $page = $this->get(route('public.act-requests.payment', $this->submission->tracking_token))->assertOk()->getContent();
        $this->assertStringNotContainsString('Moov Money', $page);
        $this->assertStringContainsString('MTN Mobile Money', $page);

        $this->postJson(route('public.act-requests.payment.initiate', $this->submission->tracking_token), ['provider_config_id' => $mtn->id])
            ->assertStatus(422);
    }
}
