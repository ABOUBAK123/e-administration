<?php

namespace Tests\Feature;

use App\Models\MobileMoneyProviderConfig;
use App\Models\MobileMoneyTransaction;
use App\Services\Payments\MobileMoneyGatewayFactory;
use App\Services\Payments\OrangeMoneyGateway;
use App\Services\Payments\WaveGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileMoneyGatewaysTest extends TestCase
{
    use RefreshDatabase;

    private function config(string $provider, array $extra = []): MobileMoneyProviderConfig
    {
        return MobileMoneyProviderConfig::create(array_merge([
            'administration_id' => (string) Str::uuid(), 'administration_type' => 'emitter', 'provider' => $provider,
            'is_active' => true, 'endpoint' => '', 'environment' => 'production', 'currency' => 'XOF',
            'api_key' => 'KEY', 'api_secret' => 'SECRET', 'merchant_id' => 'MERCHANT', 'verify_ssl' => true,
        ], $extra));
    }

    private function tx(MobileMoneyProviderConfig $c, array $extra = []): MobileMoneyTransaction
    {
        // Pas de FK vers une demande dans ce test : on teste uniquement les passerelles.
        $t = new MobileMoneyTransaction(array_merge([
            'act_request_submission_id' => (string) Str::uuid(), 'mobile_money_provider_config_id' => $c->id,
            'provider' => $c->provider, 'external_id' => (string) Str::uuid(), 'phone_number' => '0700000000',
            'amount' => 1500, 'currency' => 'XOF', 'status' => 'pending',
        ], $extra));

        return $t;
    }

    public function test_factory_knows_the_three_automated_providers(): void
    {
        $this->assertInstanceOf(OrangeMoneyGateway::class, MobileMoneyGatewayFactory::make('orange_money'));
        $this->assertInstanceOf(WaveGateway::class, MobileMoneyGatewayFactory::make('wave'));
        $this->assertTrue(MobileMoneyGatewayFactory::usesRedirect('wave'));
        $this->assertFalse(MobileMoneyGatewayFactory::usesRedirect('mtn_money'));
        $this->assertFalse(MobileMoneyGatewayFactory::isSupported('moov_money'));
        $this->expectException(\RuntimeException::class);
        MobileMoneyGatewayFactory::make('moov_money');
    }

    public function test_orange_money_initiate_and_status(): void
    {
        Cache::flush();
        config(['services.mobile_money.webhook_secret' => 'sec']);
        $c = $this->config('orange_money');
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'TOK', 'expires_in' => 3600]),
            'api.orange.com/orange-money-webpay/ci/v1/webpayment' => Http::response(['status' => 201, 'pay_token' => 'PAYTOK', 'payment_url' => 'https://pay.orange/x', 'notif_token' => 'NOTIF']),
            'api.orange.com/orange-money-webpay/ci/v1/transactionstatus' => Http::sequence()
                ->push(['status' => 'INITIATED'])->push(['status' => 'SUCCESS', 'txnid' => 'MP123'])->push(['status' => 'EXPIRED']),
        ]);
        $gw = app(OrangeMoneyGateway::class);
        $tx = $this->tx($c);

        $res = $gw->initiate($c, $tx->external_id, '0700000000', 1500.0, 'Paiement acte', ['return_url' => 'https://app/pay', 'cancel_url' => 'https://app/pay']);
        $this->assertSame('https://pay.orange/x', $res['redirect_url']);
        $this->assertSame('PAYTOK', $res['provider_reference']);
        $this->assertSame('NOTIF', $res['notif_token']);

        Http::assertSent(function ($r) {
            if (!str_ends_with($r->url(), '/webpayment')) {
                return true;
            }
            $b = $r->data();

            return $b['merchant_key'] === 'MERCHANT' && $b['amount'] === 1500 && $b['currency'] === 'XOF'
                && strlen($b['order_id']) <= 30 && str_contains($b['notif_url'], 'token=sec') && $r->hasHeader('Authorization', 'Bearer TOK');
        });

        $tx->provider_reference = 'PAYTOK';
        $this->assertSame('pending', $gw->checkStatus($c, $tx->external_id, $tx)['status']);
        $ok = $gw->checkStatus($c, $tx->external_id, $tx);
        $this->assertSame('successful', $ok['status']);
        $this->assertSame('MP123', $ok['financial_transaction_id']);
        $this->assertSame('failed', $gw->checkStatus($c, $tx->external_id, $tx)['status']);
    }

    public function test_orange_money_sandbox_uses_dev_path_and_ouv_currency(): void
    {
        Cache::flush();
        $c = $this->config('orange_money', ['environment' => 'sandbox']);
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'TOK']),
            'api.orange.com/orange-money-webpay/dev/v1/webpayment' => Http::response(['pay_token' => 'P', 'payment_url' => 'https://pay/x', 'notif_token' => 'N']),
        ]);
        app(OrangeMoneyGateway::class)->initiate($c, (string) Str::uuid(), '', 1000.0, 'n', []);
        Http::assertSent(fn ($r) => !str_ends_with($r->url(), '/webpayment') || $r->data()['currency'] === 'OUV');
    }

    public function test_orange_money_failure_raises(): void
    {
        Cache::flush();
        $c = $this->config('orange_money');
        Http::fake([
            'api.orange.com/oauth/v3/token' => Http::response(['access_token' => 'TOK']),
            'api.orange.com/orange-money-webpay/ci/v1/webpayment' => Http::response(['message' => 'bad'], 400),
        ]);
        $this->expectException(\RuntimeException::class);
        app(OrangeMoneyGateway::class)->initiate($c, (string) Str::uuid(), '', 1000.0, 'n', []);
    }

    public function test_wave_initiate_and_status_mapping(): void
    {
        $c = $this->config('wave');
        Http::fake([
            'api.wave.com/v1/checkout/sessions' => Http::response(['id' => 'cos-1', 'wave_launch_url' => 'https://pay.wave.com/c/cos-1', 'checkout_status' => 'open']),
            'api.wave.com/v1/checkout/sessions/cos-1' => Http::sequence()
                ->push(['payment_status' => 'processing', 'checkout_status' => 'open'])
                ->push(['payment_status' => 'succeeded', 'checkout_status' => 'complete', 'amount' => '1500', 'transaction_id' => 'TX9'])
                ->push(['payment_status' => 'succeeded', 'checkout_status' => 'complete', 'amount' => '10'])
                ->push(['payment_status' => 'cancelled', 'checkout_status' => 'open'])
                ->push(['payment_status' => 'processing', 'checkout_status' => 'expired']),
        ]);
        $gw = app(WaveGateway::class);
        $tx = $this->tx($c);
        $res = $gw->initiate($c, $tx->external_id, '0700000000', 1500.0, 'Paiement', ['return_url' => 'https://app/pay', 'cancel_url' => 'https://app/pay']);
        $this->assertSame('https://pay.wave.com/c/cos-1', $res['redirect_url']);
        $this->assertSame('cos-1', $res['provider_reference']);
        Http::assertSent(fn ($r) => !str_ends_with($r->url(), '/sessions') || ($r->data()['amount'] === '1500' && $r->data()['client_reference'] === $tx->external_id && $r->hasHeader('Authorization', 'Bearer KEY')));

        $tx->provider_reference = 'cos-1';
        $this->assertSame('pending', $gw->checkStatus($c, $tx->external_id, $tx)['status']);
        $ok = $gw->checkStatus($c, $tx->external_id, $tx);
        $this->assertSame('successful', $ok['status']);
        $this->assertSame('TX9', $ok['financial_transaction_id']);
        $this->assertSame('failed', $gw->checkStatus($c, $tx->external_id, $tx)['status']); // montant différent
        $this->assertSame('failed', $gw->checkStatus($c, $tx->external_id, $tx)['status']); // annulé
        $this->assertSame('failed', $gw->checkStatus($c, $tx->external_id, $tx)['status']); // expiré
    }
}
