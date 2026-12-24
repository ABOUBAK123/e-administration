<?php

namespace App\Services\Payments;

use App\Models\MobileMoneyProviderConfig;
use App\Models\MobileMoneyTransaction;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Intégration Orange Money — Web Payment (Côte d'Ivoire).
 * Doc : https://developer.orange.com/apis/om-webpay
 *
 * Correspondance des champs de configuration :
 *   api_key     = Client ID de l'application Orange,
 *   api_secret  = Client Secret,
 *   merchant_id = Merchant Key (clé marchand Orange Money),
 *   endpoint    = https://api.orange.com (par défaut).
 * Le payeur est redirigé vers la page de paiement Orange (payment_url) ; le statut est confirmé
 * par la notification (notif_url) puis vérifié via /transactionstatus.
 */
class OrangeMoneyGateway implements MobileMoneyGateway
{
    use BuildsProviderUrls;

    private function baseUrl(MobileMoneyProviderConfig $config): string
    {
        return rtrim((string) ($config->endpoint ?: 'https://api.orange.com'), '/');
    }

    private function isSandbox(MobileMoneyProviderConfig $config): bool
    {
        return ($config->environment ?: 'sandbox') !== 'production';
    }

    private function webpayUrl(MobileMoneyProviderConfig $config, string $path): string
    {
        // « dev » = bac à sable Orange (devise OUV), « ci » = production Côte d'Ivoire.
        return $this->baseUrl($config) . '/orange-money-webpay/' . ($this->isSandbox($config) ? 'dev' : 'ci') . '/v1/' . $path;
    }

    /** order_id Orange : 30 caractères maximum. */
    public static function orderId(string $externalId): string
    {
        return substr(str_replace('-', '', $externalId), 0, 30);
    }

    private function getAccessToken(MobileMoneyProviderConfig $config): string
    {
        return Cache::remember('orange_money_token_' . $config->id, 3000, function () use ($config) {
            $response = $this->http($config)
                ->withHeaders(['Authorization' => 'Basic ' . base64_encode($config->api_key . ':' . $config->api_secret)])
                ->asForm()
                ->post($this->baseUrl($config) . '/oauth/v3/token', ['grant_type' => 'client_credentials']);

            if (!$response->successful() || empty($response->json('access_token'))) {
                throw new RuntimeException('Orange Money: impossible d\'obtenir un token d\'accès (' . $response->status() . ') ' . $response->body());
            }

            return $response->json('access_token');
        });
    }

    public function initiate(
        MobileMoneyProviderConfig $config,
        string $externalId,
        string $phone,
        float $amount,
        string $note,
        array $context = []
    ): ?array {
        $token = $this->getAccessToken($config);
        $returnUrl = (string) ($context['return_url'] ?? url('/'));

        $response = $this->http($config)
            ->withToken($token)
            ->acceptJson()
            ->post($this->webpayUrl($config, 'webpayment'), [
                'merchant_key' => (string) $config->merchant_id,
                'currency' => $this->isSandbox($config) ? 'OUV' : ((string) ($config->currency ?: 'XOF')),
                'order_id' => self::orderId($externalId),
                'amount' => (int) round($amount),
                'return_url' => $returnUrl,
                'cancel_url' => (string) ($context['cancel_url'] ?? $returnUrl),
                'notif_url' => $this->notifyUrl($config, $context),
                'lang' => 'fr',
                'reference' => \Illuminate\Support\Str::limit($note, 60, ''),
            ]);

        if (!$response->successful() || empty($response->json('payment_url'))) {
            // Un token expiré côté Orange : on l'oublie pour en redemander un au prochain essai.
            if (in_array($response->status(), [401, 403], true)) {
                Cache::forget('orange_money_token_' . $config->id);
            }
            throw new RuntimeException('Orange Money: échec de la demande de paiement (' . $response->status() . ') ' . $response->body());
        }

        return [
            'redirect_url' => (string) $response->json('payment_url'),
            'provider_reference' => (string) $response->json('pay_token'),
            'notif_token' => (string) $response->json('notif_token'),
        ];
    }

    public function checkStatus(MobileMoneyProviderConfig $config, string $externalId, ?MobileMoneyTransaction $transaction = null): array
    {
        if (!$transaction || !$transaction->provider_reference) {
            return ['status' => 'pending', 'financial_transaction_id' => null, 'reason' => null, 'raw' => []];
        }

        $token = $this->getAccessToken($config);
        $response = $this->http($config)
            ->withToken($token)
            ->acceptJson()
            ->post($this->webpayUrl($config, 'transactionstatus'), [
                'order_id' => self::orderId($externalId),
                'amount' => (int) round((float) $transaction->amount),
                'pay_token' => $transaction->provider_reference,
            ]);

        if (!$response->successful()) {
            throw new RuntimeException('Orange Money: échec de la vérification du statut (' . $response->status() . ') ' . $response->body());
        }

        $data = $response->json() ?? [];
        $raw = strtoupper((string) ($data['status'] ?? 'PENDING'));
        $status = match ($raw) {
            'SUCCESS' => 'successful',
            'FAILED', 'EXPIRED', 'CANCELLED' => 'failed',
            default => 'pending',
        };

        return [
            'status' => $status,
            'financial_transaction_id' => $data['txnid'] ?? null,
            'reason' => $status === 'failed' ? ($raw === 'EXPIRED' ? 'Le délai de paiement Orange Money a expiré.' : 'Le paiement Orange Money a échoué ou a été annulé.') : null,
            'raw' => $data,
        ];
    }
}
