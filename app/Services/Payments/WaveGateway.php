<?php

namespace App\Services\Payments;

use App\Models\MobileMoneyProviderConfig;
use App\Models\MobileMoneyTransaction;
use RuntimeException;

/**
 * Intégration Wave — Checkout API (Côte d'Ivoire, Sénégal).
 * Doc : https://docs.wave.com/checkout
 *
 * Correspondance des champs de configuration :
 *   api_key  = clé API Wave (Bearer),
 *   endpoint = https://api.wave.com (par défaut).
 * Le payeur est redirigé vers l'application/la page Wave (wave_launch_url) ; le statut est confirmé
 * par le webhook puis toujours revérifié via GET /v1/checkout/sessions/{id}.
 */
class WaveGateway implements MobileMoneyGateway
{
    use BuildsProviderUrls;

    private function baseUrl(MobileMoneyProviderConfig $config): string
    {
        return rtrim((string) ($config->endpoint ?: 'https://api.wave.com'), '/');
    }

    public function initiate(
        MobileMoneyProviderConfig $config,
        string $externalId,
        string $phone,
        float $amount,
        string $note,
        array $context = []
    ): ?array {
        $returnUrl = (string) ($context['return_url'] ?? url('/'));

        $response = $this->http($config)
            ->withToken((string) $config->api_key)
            ->acceptJson()
            ->post($this->baseUrl($config) . '/v1/checkout/sessions', [
                'amount' => (string) (int) round($amount),
                'currency' => (string) ($config->currency ?: 'XOF'),
                'client_reference' => $externalId,
                'success_url' => $returnUrl,
                'error_url' => (string) ($context['cancel_url'] ?? $returnUrl),
            ]);

        if (!$response->successful() || empty($response->json('wave_launch_url'))) {
            throw new RuntimeException('Wave: échec de la création de la session de paiement (' . $response->status() . ') ' . $response->body());
        }

        return [
            'redirect_url' => (string) $response->json('wave_launch_url'),
            'provider_reference' => (string) $response->json('id'),
            'notif_token' => null,
        ];
    }

    public function checkStatus(MobileMoneyProviderConfig $config, string $externalId, ?MobileMoneyTransaction $transaction = null): array
    {
        if (!$transaction || !$transaction->provider_reference) {
            return ['status' => 'pending', 'financial_transaction_id' => null, 'reason' => null, 'raw' => []];
        }

        $response = $this->http($config)
            ->withToken((string) $config->api_key)
            ->acceptJson()
            ->get($this->baseUrl($config) . '/v1/checkout/sessions/' . urlencode($transaction->provider_reference));

        if (!$response->successful()) {
            throw new RuntimeException('Wave: échec de la vérification du statut (' . $response->status() . ') ' . $response->body());
        }

        $data = $response->json() ?? [];
        $payment = strtolower((string) ($data['payment_status'] ?? 'processing'));
        $checkout = strtolower((string) ($data['checkout_status'] ?? 'open'));

        // Le montant payé doit correspondre à celui demandé (garde-fou anti-fraude).
        if ($payment === 'succeeded' && isset($data['amount']) && (int) $data['amount'] !== (int) round((float) $transaction->amount)) {
            return [
                'status' => 'failed',
                'financial_transaction_id' => $data['transaction_id'] ?? null,
                'reason' => 'Le montant payé ne correspond pas au montant demandé.',
                'raw' => $data,
            ];
        }

        $status = match (true) {
            $payment === 'succeeded' => 'successful',
            $payment === 'cancelled', $checkout === 'expired' => 'failed',
            default => 'pending',
        };
        $error = $data['last_payment_error']['message'] ?? null;

        return [
            'status' => $status,
            'financial_transaction_id' => $data['transaction_id'] ?? null,
            'reason' => $status === 'failed' ? ($error ?: ($checkout === 'expired' ? 'La session de paiement Wave a expiré.' : 'Le paiement Wave a été annulé.')) : null,
            'raw' => $data,
        ];
    }
}
