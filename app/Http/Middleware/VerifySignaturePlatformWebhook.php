<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifySignaturePlatformWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.signature_platform.webhook_secret');

        // Refus par défaut : sans secret configuré, n'importe qui pourrait appeler ce webhook.
        if ($secret === '') {
            Log::error('VerifySignaturePlatformWebhook: SIGNATURE_WEBHOOK_SECRET non configuré — requête rejetée.', [
                'ip' => $request->ip(),
            ]);
            return response()->json(['ok' => false, 'message' => 'Webhook non configuré'], 503);
        }

        // Le secret est de préférence envoyé en en-tête (n'apparaît pas dans les journaux d'accès) ;
        // le paramètre ?token= reste accepté pour les configurations existantes.
        $token = (string) ($request->header('X-Webhook-Token') ?: $request->query('token', ''));

        // Comparaison à temps constant.
        if ($token === '' || !hash_equals($secret, $token)) {
            Log::warning('VerifySignaturePlatformWebhook: token invalide ou absent — requête rejetée.', [
                'ip'         => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
            return response()->json(['ok' => false, 'message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
