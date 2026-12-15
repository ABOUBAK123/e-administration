<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'ollama' => [
        'url'     => env('OLLAMA_URL', 'http://localhost:11434'),
        'model'   => env('OLLAMA_MODEL', 'llama3'),
        'timeout' => env('OLLAMA_TIMEOUT', 60),
    ],

    'gemini' => [
        // Clé API gratuite : https://aistudio.google.com/app/apikey
        'api_key' => env('GEMINI_API_KEY'),
        'model'   => env('GEMINI_MODEL', 'gemini-2.0-flash'),
        'timeout' => env('GEMINI_TIMEOUT', 120),
    ],

    'signature_platform' => [
        // Secret partagé pour authentifier les webhooks entrants de la plateforme de signature.
        // Générer avec : php artisan tinker --execute="echo bin2hex(random_bytes(32));"
        'webhook_secret' => env('SIGNATURE_WEBHOOK_SECRET'),
    ],

    'safy' => [
        'url'              => env('SAFY_TRUSTED_SERVICE_URL'),   // avec slash final
        'token'            => env('SAFY_API_TOKEN'),
        'space'            => env('SAFY_SPACE_ID'),
        'signature_policy' => env('SAFY_SIGNATURE_POLICY_ID'),
        'timeout'          => env('SAFY_TIMEOUT', 30),
        'verify_ssl'       => env('SAFY_VERIFY_SSL', true),
        // Authentification du signataire avant signature : authenticateWithEmail (code OTP envoyé par e-mail,
        // comme dans la collection SIGFAE), authenticateWithPhone, authenticateWithWhatsapp ou noAuthentication.
        'authentication_mode' => env('SAFY_AUTHENTICATION_MODE', 'authenticateWithEmail'),
        // Au-delà de N jours sans évolution, le lien de signature est considéré expiré : plus aucun appel Safy (0 = désactivé).
        'workflow_ttl_days' => env('SAFY_WORKFLOW_TTL_DAYS', 14),
    ],

    'mobile_money' => [
        // Secret partagé pour authentifier les webhooks entrants des fournisseurs mobile money.
        // Générer avec : php artisan tinker --execute="echo bin2hex(random_bytes(32));"
        'webhook_secret' => env('MOBILE_MONEY_WEBHOOK_SECRET'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'clamav' => [
        'enabled' => env('CLAMAV_ENABLED', false),
        'socket'  => env('CLAMAV_SOCKET', '/var/run/clamav/clamd.ctl'),
        // Si l'antivirus est activé mais injoignable, le fichier est refusé (false = laisser passer en journalisant).
        'fail_closed' => env('CLAMAV_FAIL_CLOSED', true),
    ],

];
