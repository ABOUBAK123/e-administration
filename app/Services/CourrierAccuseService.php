<?php

namespace App\Services;

use App\Models\Courrier;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Genere l'accuse de reception (PDF) d'un courrier recu, au moment ou
 * l'administration receptrice l'enregistre comme courrier arrive.
 */
class CourrierAccuseService
{
    /**
     * @param Courrier $arrive Courrier arrive cree par l'administration receptrice
     * @param Courrier $source Courrier depart d'origine (emis par l'autre administration)
     * @return string Chemin relatif sur le disque public
     */
    public function generate(Courrier $arrive, Courrier $source): string
    {
        $arrive->loadMissing(['administration', 'enregistrePar']);
        $source->loadMissing('emetteurAdministration');

        $receiver = (string) ($arrive->administration?->name ?? '');
        $sender = (string) ($source->emetteurAdministration?->name ?? $source->expediteur ?? '');
        $logo = $this->logoDataUri($arrive->administration?->logo);
        $receivedAt = now()->locale('fr')->isoFormat('dddd D MMMM YYYY [à] HH:mm');
        $attachments = is_array($source->pieces_jointes) ? count($source->pieces_jointes) : 0;

        $html = view('courrier.accuse-reception', [
            'receiver' => $receiver,
            'sender' => $sender,
            'logo' => $logo,
            'numeroDepart' => (string) $source->numero,
            'numeroEmission' => (string) ($source->numero_emission ?? ''),
            'numeroArrivee' => (string) $arrive->numero,
            'objet' => (string) $source->objet,
            'dateEmission' => $source->date_emission?->locale('fr')->isoFormat('D MMMM YYYY'),
            'receivedAt' => $receivedAt,
            'agent' => (string) ($arrive->enregistrePar?->name ?? ''),
            'attachments' => $attachments,
        ])->render();

        $pdf = Pdf::loadHTML($html)->setPaper('a4')->output();
        $path = 'courriers/accuses/accuse-reception-' . Str::slug((string) $arrive->numero) . '-' . Str::random(6) . '.pdf';
        Storage::disk('public')->put($path, $pdf);

        return $path;
    }

    private function logoDataUri(?string $logo): ?string
    {
        if (!$logo) {
            return null;
        }
        $abs = public_path(ltrim($logo, '/'));
        if (!is_file($abs)) {
            return null;
        }
        $mime = match (strtolower(pathinfo($abs, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => null,
        };

        return $mime ? 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($abs)) : null;
    }
}
