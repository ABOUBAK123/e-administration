<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 11pt; color: #111827; margin: 36pt; }
  .head { text-align: center; margin-bottom: 18pt; }
  .head img { max-height: 70pt; margin-bottom: 6pt; }
  .head .adm { font-size: 13pt; font-weight: bold; text-transform: uppercase; }
  .title { text-align: center; margin: 22pt 0; padding: 10pt; border: 2pt solid #1f2937; font-size: 20pt; font-weight: bold; letter-spacing: 2pt; }
  table.info { width: 100%; border-collapse: collapse; margin-top: 8pt; }
  table.info td { border: 1pt solid #9ca3af; padding: 7pt 9pt; vertical-align: top; }
  table.info td.k { width: 36%; background: #f3f4f6; font-weight: bold; }
  .txt { margin-top: 20pt; line-height: 1.6; text-align: justify; }
  .sign { margin-top: 36pt; text-align: right; }
  .foot { margin-top: 40pt; font-size: 8pt; color: #6b7280; text-align: center; }
</style>
</head>
<body>
  <div class="head">
    @if($logo)<img src="{{ $logo }}" alt=""><br>@endif
    <div class="adm">{{ $receiver }}</div>
  </div>

  <div class="title">ACCUSÉ DE RÉCEPTION</div>

  <p class="txt">
    {{ $receiver }} accuse réception du courrier ci-dessous, adressé par {{ $sender ?: 'l\'expéditeur' }}.
  </p>

  <table class="info">
    <tr><td class="k">Objet du courrier</td><td>{{ $objet }}</td></tr>
    <tr><td class="k">Expéditeur</td><td>{{ $sender ?: '—' }}</td></tr>
    <tr><td class="k">N° d'enregistrement à l'envoi</td><td>{{ $numeroDepart ?: '—' }}</td></tr>
    @if($numeroEmission)<tr><td class="k">N° d'émission</td><td>{{ $numeroEmission }}</td></tr>@endif
    @if($dateEmission)<tr><td class="k">Date d'émission</td><td>{{ $dateEmission }}</td></tr>@endif
    <tr><td class="k">Pièces jointes reçues</td><td>{{ $attachments }}</td></tr>
    <tr><td class="k">N° d'enregistrement à l'arrivée</td><td>{{ $numeroArrivee }}</td></tr>
    <tr><td class="k">Reçu le</td><td>{{ $receivedAt }}</td></tr>
    @if($agent)<tr><td class="k">Enregistré par</td><td>{{ $agent }}</td></tr>@endif
  </table>

  <div class="sign">Le service du courrier<br>{{ $receiver }}</div>

  <div class="foot">Accusé de réception généré électroniquement lors de l'enregistrement du courrier.</div>
</body>
</html>
