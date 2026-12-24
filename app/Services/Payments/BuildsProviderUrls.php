<?php

namespace App\Services\Payments;

use App\Models\MobileMoneyProviderConfig;

trait BuildsProviderUrls
{
    /** URL de notification (webhook) transmise au fournisseur, avec le jeton secret attendu par le middleware. */
    protected function notifyUrl(MobileMoneyProviderConfig $config, array $context): string
    {
        $url = trim((string) ($context['callback_url'] ?? ''));
        if ($url === '') {
            $url = trim((string) $config->callback_url);
        }
        if ($url === '') {
            $url = route('mobile-money.callback', ['provider' => $config->provider]);
        }

        $secret = (string) config('services.mobile_money.webhook_secret');
        if ($secret !== '' && !str_contains($url, 'token=')) {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'token=' . urlencode($secret);
        }

        return $url;
    }

    protected function http(MobileMoneyProviderConfig $config)
    {
        // Passerelle de paiement : la vérification TLS ne peut être désactivée qu'hors production.
        return \Illuminate\Support\Facades\Http::when(!$config->verify_ssl && !app()->isProduction(), fn ($h) => $h->withoutVerifying())
            ->timeout(30);
    }
}
