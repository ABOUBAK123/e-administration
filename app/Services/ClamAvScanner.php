<?php

namespace App\Services;

use App\Models\ClamAvScanLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClamAvScanner
{
    /**
     * Scanne un fichier uploadé via ClamAV et enregistre le résultat.
     * Lance une ValidationException si le fichier est infecté ou si le démon est en erreur.
     * Ne fait rien si CLAMAV_ENABLED=false (dev local).
     *
     * @param  string  $context  Module d'origine (ex: 'documents', 'courriers', 'rh-employes')
     */
    public static function scan(UploadedFile $file, string $context = ''): void
    {
        if (! config('services.clamav.enabled', false)) {
            return;
        }

        // Le contenu est envoyé directement au démon (commande INSTREAM) : pas de programme clamdscan à lancer,
        // pas de dépendance au PATH de PHP-FPM ni à la visibilité du fichier temporaire par le démon.
        $result = self::scanViaSocket($file->getPathname(), (string) config('services.clamav.socket', '/var/run/clamav/clamd.ctl'));

        $logData = [
            'id'             => (string) Str::uuid(),
            'file_name'      => $file->getClientOriginalName(),
            'file_size'      => $file->getSize(),
            'mime_type'      => $file->getMimeType(),
            'context'        => $context ?: null,
            'scanned_by'     => Auth::id() ? (string) Auth::id() : null,
            'ip_address'     => request()->ip(),
            'scanner_output' => mb_substr($result['output'], 0, 2000),
        ];

        if ($result['code'] === 0) {
            ClamAvScanLog::create(array_merge($logData, [
                'result' => 'clean',
                'threat' => null,
            ]));
            return;
        }

        if ($result['code'] === 1) {
            $threat = self::extractThreatName($result['output']);
            ClamAvScanLog::create(array_merge($logData, [
                'result' => 'infected',
                'threat' => $threat,
            ]));
            Log::warning('ClamAV: fichier infecté rejeté', [
                'file'    => $file->getClientOriginalName(),
                'context' => $context,
                'threat'  => $threat,
            ]);
            throw ValidationException::withMessages([
                'file' => 'Le fichier a été rejeté car il contient un contenu malveillant détecté par l\'antivirus.',
            ]);
        }

        // code === 2 (ou autre) : erreur du démon ; refus par défaut (CLAMAV_FAIL_CLOSED), sinon on laisse passer en journalisant.
        Log::error('ClamAV: erreur de scan (daemon inaccessible ?)', [
            'file'    => $file->getClientOriginalName(),
            'context' => $context,
            'output'  => $result['output'],
        ]);
        try {
            ClamAvScanLog::create(array_merge($logData, [
                'result' => 'error',
                'threat' => null,
            ]));
        } catch (\Throwable $e) {
            Log::warning('ClamAV: impossible de sauvegarder le log', ['error' => $e->getMessage()]);
        }

        if (config('services.clamav.fail_closed', true)) {
            $tooBig = stripos($result['output'], 'size limit') !== false;
            throw ValidationException::withMessages([
                'file' => $tooBig
                    ? 'Le fichier est trop volumineux pour être analysé par l\'antivirus.'
                    : 'Le fichier n\'a pas pu être vérifié par l\'antivirus. Réessayez plus tard ou contactez l\'administrateur.',
            ]);
        }
    }

    private static function extractThreatName(string $output): ?string
    {
        // Ligne ClamAV: "/tmp/phpXXXXX: Eicar-Signature FOUND"
        if (preg_match('/:\s+(.+)\s+FOUND/i', $output, $m)) {
            return trim($m[1]);
        }
        return null;
    }

    /**
     * Analyse un fichier via le protocole INSTREAM de clamd.
     * Socket Unix (/var/run/clamav/clamd.ctl) ou TCP ("tcp://127.0.0.1:3310").
     *
     * @return array{code:int, output:string} code 0 = sain, 1 = infecté, 2 = erreur
     */
    private static function scanViaSocket(string $path, string $socket): array
    {
        $address = str_starts_with($socket, 'tcp://') ? $socket : 'unix://' . $socket;

        $in = @fopen($path, 'rb');
        if ($in === false) {
            return ['code' => 2, 'output' => 'fichier temporaire illisible'];
        }

        $errno = 0;
        $errstr = '';
        $conn = @stream_socket_client($address, $errno, $errstr, 5);
        if (!is_resource($conn)) {
            fclose($in);
            return ['code' => 2, 'output' => "connexion à clamd impossible ({$address}): {$errstr}"];
        }
        stream_set_timeout($conn, 120);

        try {
            fwrite($conn, "zINSTREAM\0");
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                if (@fwrite($conn, pack('N', strlen($chunk)) . $chunk) === false) {
                    break; // clamd a coupé (ex. StreamMaxLength dépassé) : sa réponse explique pourquoi
                }
            }
            @fwrite($conn, pack('N', 0));

            $response = '';
            while (!feof($conn)) {
                $part = fread($conn, 4096);
                if ($part === false || $part === '') {
                    break;
                }
                $response .= $part;
            }
        } finally {
            fclose($in);
            fclose($conn);
        }

        $response = trim(str_replace("\0", '', $response));
        if ($response !== '' && preg_match('/\bOK$/', $response)) {
            return ['code' => 0, 'output' => $response];
        }
        if (preg_match('/\bFOUND$/', $response)) {
            return ['code' => 1, 'output' => $response];
        }

        return ['code' => 2, 'output' => $response !== '' ? $response : 'réponse vide de clamd'];
    }
}
