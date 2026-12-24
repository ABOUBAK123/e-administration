<?php

namespace App\Services\Payments;

use RuntimeException;

class MobileMoneyGatewayFactory
{
    public static function make(string $provider): MobileMoneyGateway
    {
        return match ($provider) {
            'mtn_money' => app(MtnMomoGateway::class),
            'orange_money' => app(OrangeMoneyGateway::class),
            'wave' => app(WaveGateway::class),
            default => throw new RuntimeException(
                "Le déclenchement automatique du paiement n'est pas encore disponible pour le fournisseur \"{$provider}\"."
            ),
        };
    }

    /** Fournisseurs dont le paiement se fait sur la page du fournisseur (redirection), sans push USSD. */
    public static function usesRedirect(string $provider): bool
    {
        return in_array($provider, ['orange_money', 'wave'], true);
    }

    public static function isSupported(string $provider): bool
    {
        return in_array($provider, ['mtn_money', 'orange_money', 'wave'], true);
    }
}
