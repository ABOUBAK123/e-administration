<?php

namespace App\Services\Payments;

use App\Models\MobileMoneyProviderConfig;
use App\Models\MobileMoneyTransaction;

interface MobileMoneyGateway
{
    /**
     * Déclenche une demande de paiement chez le fournisseur.
     * - Push USSD (MTN) : retourne null, le payeur valide sur son téléphone.
     * - Paiement par redirection (Orange Money, Wave) : retourne ['redirect_url' => ..., 'provider_reference' => ..., 'notif_token' => ...].
     * Doit lancer une exception si la demande n'a pas pu être transmise au fournisseur.
     *
     * @param array{return_url?: string, cancel_url?: string, callback_url?: string} $context
     * @return array{redirect_url?: ?string, provider_reference?: ?string, notif_token?: ?string}|null
     */
    public function initiate(
        MobileMoneyProviderConfig $config,
        string $externalId,
        string $phone,
        float $amount,
        string $note,
        array $context = []
    ): ?array;

    /**
     * Interroge le fournisseur pour connaître le statut d'un paiement déjà initié.
     *
     * @return array{status: string, financial_transaction_id: ?string, reason: ?string, raw: array}
     *   status normalisé à l'une des valeurs : pending|successful|failed
     */
    public function checkStatus(MobileMoneyProviderConfig $config, string $externalId, ?MobileMoneyTransaction $transaction = null): array;
}
