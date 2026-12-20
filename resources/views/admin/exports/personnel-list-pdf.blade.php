<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Liste des agents</title>
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #1f2937; }
  h1 { font-size: 15px; margin: 0 0 4px; color: #2453d6; }
  .meta { font-size: 9px; color: #6b7280; margin-bottom: 8px; }
  .crit { margin-bottom: 10px; }
  .crit span { display: inline-block; background: #eef2ff; border-radius: 8px; padding: 2px 8px; margin-right: 4px; font-size: 9px; }
  table { width: 100%; border-collapse: collapse; }
  th { background: #2453d6; color: #fff; text-align: left; padding: 5px 4px; font-size: 8.5px; }
  td { padding: 4px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
  tr:nth-child(even) td { background: #f9fafb; }
  .foot { margin-top: 8px; font-size: 8.5px; color: #6b7280; }
</style>
</head>
<body>
  <h1>Liste des agents</h1>
  <div class="meta">Généré le {{ $generatedAt }}@if($userName) par {{ $userName }}@endif — {{ count($rows) }} agent(s)</div>
  <div class="crit">
    @foreach($criteria as $label => $value)<span><strong>{{ $label }} :</strong> {{ $value }}</span>@endforeach
  </div>
  <table>
    <thead><tr>@foreach($headings as $h)<th>{{ $h }}</th>@endforeach</tr></thead>
    <tbody>
      @forelse($rows as $line)
      <tr>@foreach($line as $cell)<td>{{ $cell }}</td>@endforeach</tr>
      @empty
      <tr><td colspan="{{ count($headings) }}" style="text-align:center;padding:14px;">Aucun agent pour ces critères.</td></tr>
      @endforelse
    </tbody>
  </table>
  <div class="foot">Document généré par l'application — {{ count($rows) }} ligne(s).</div>
</body>
</html>
