{{-- Tableau de tous les documents liés à l'agent. Variable : $agentSpaceEmployee --}}
@php
  $adCategoryLabels = [
    'cv' => 'CV',
    'virtual_card_signed' => 'Carte virtuelle signée',
    'certificate' => 'Titre de congé / certificat',
    'decision' => 'Décision',
    'contract' => 'Contrat',
    'diploma' => 'Diplôme',
    'identity' => 'Pièce d\'identité',
    'other' => 'Autre document',
  ];
  $adFmtSize = function ($bytes) {
    $b = (float) $bytes;
    if ($b <= 0) return '-';
    if ($b < 1024) return (int) $b . ' o';
    if ($b < 1048576) return number_format($b / 1024, 0, ',', ' ') . ' Ko';
    return number_format($b / 1048576, 1, ',', ' ') . ' Mo';
  };

  $adRows = collect();
  foreach ($agentSpaceEmployee->documents as $doc) {
    $adRows->push([
      'category' => \App\Models\PersonnelDocumentType::labelFor($agentSpaceEmployee->administration_type, (string) $agentSpaceEmployee->administration_id, $doc->category)
        ?? ($adCategoryLabels[$doc->category] ?? ucfirst(str_replace('_', ' ', (string) $doc->category))),
      'label' => (string) $doc->label,
      'format' => strtoupper(pathinfo((string) ($doc->original_name ?: $doc->path), PATHINFO_EXTENSION)) ?: '-',
      'size' => $adFmtSize($doc->size),
      'date' => $doc->created_at,
      'url' => route('admin.personnel.documents.download', $doc),
      'rawLabel' => (string) $doc->label,
      'manageable' => $doc->isManageableBy(auth()->user()),
      'updateUrl' => route('admin.personnel.documents.update', $doc),
      'deleteUrl' => route('admin.personnel.documents.destroy', $doc),
    ]);
  }
  if (\Illuminate\Support\Facades\Schema::hasTable('personnel_leave_requests')) {
    $adLeaves = \App\Models\PersonnelLeaveRequest::with('leaveType')
      ->where('employee_id', $agentSpaceEmployee->id)->whereNotNull('attachment_path')->get();
    foreach ($adLeaves as $lv) {
      $adRows->push([
        'category' => 'Justificatif de congé',
        'label' => (string) ($lv->attachment_original_name ?: 'Justificatif') . ' — ' . ($lv->leaveType?->name ?? 'Congé') . ($lv->start_date ? ' (' . $lv->start_date->format('d/m/Y') . ')' : ''),
        'format' => strtoupper(pathinfo((string) ($lv->attachment_original_name ?: $lv->attachment_path), PATHINFO_EXTENSION)) ?: '-',
        'size' => $adFmtSize($lv->attachment_size),
        'date' => $lv->created_at,
        'url' => route('admin.personnel.leave-requests.attachment.download', $lv),
      ]);
    }
  }
  $adRows = $adRows->sortByDesc(fn ($r) => optional($r['date'])->timestamp ?? 0)->values();
  $adCategories = $adRows->pluck('category')->unique()->sort()->values();
@endphp
<section class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mt-5" id="agent-documents-table">
  <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px;">
    <div>
      <h4 class="text-base font-bold text-gray-800">Tous les documents de l'agent</h4>
      <p class="text-xs text-gray-500">{{ $adRows->count() }} document(s) : CV, cartes, titres et décisions de congé, justificatifs…</p>
    </div>
    @if($adRows->isNotEmpty())
    <div style="display:flex;flex-wrap:wrap;gap:8px;">
      <select id="adCategoryFilter" class="border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
        <option value="">Tous les types</option>
        @foreach($adCategories as $c)<option value="{{ $c }}">{{ $c }}</option>@endforeach
      </select>
      <input type="search" id="adSearch" placeholder="Rechercher…" class="border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
    </div>
    @endif
  </div>

  @if($adRows->isEmpty())
    <div class="rounded-xl bg-gray-50 border border-gray-200 px-3 py-3 text-sm text-gray-500">Aucun document lié à cet agent pour le moment.</div>
  @else
  <div style="overflow-x:auto;">
    <table class="min-w-full text-sm" id="adTable">
      <thead>
        <tr class="text-left text-xs uppercase text-gray-500 border-b border-gray-200">
          <th class="py-2 pr-4">Type</th>
          <th class="py-2 pr-4">Document</th>
          <th class="py-2 pr-4">Format</th>
          <th class="py-2 pr-4">Taille</th>
          <th class="py-2 pr-4">Ajouté le</th>
          <th class="py-2 text-right">Action</th>
        </tr>
      </thead>
      <tbody>
        @foreach($adRows as $r)
        <tr class="border-b border-gray-100" data-cat="{{ $r['category'] }}" data-text="{{ \Illuminate\Support\Str::lower($r['category'] . ' ' . $r['label']) }}">
          <td class="py-2 pr-4 whitespace-nowrap"><span class="px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 text-xs font-semibold">{{ $r['category'] }}</span></td>
          <td class="py-2 pr-4 font-medium text-gray-800">{{ $r['label'] }}</td>
          <td class="py-2 pr-4 text-gray-600">{{ $r['format'] }}</td>
          <td class="py-2 pr-4 text-gray-600 whitespace-nowrap">{{ $r['size'] }}</td>
          <td class="py-2 pr-4 text-gray-600 whitespace-nowrap">{{ optional($r['date'])->format('d/m/Y H:i') ?? '-' }}</td>
          <td class="py-2 text-right whitespace-nowrap">
            <a href="{{ $r['url'] }}" class="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-xs font-semibold hover:bg-emerald-100"><i class="fas fa-download"></i> Télécharger</a>
            @if(!empty($adReadOnly))
            @elseif(!empty($r['manageable']))
              <button type="button" onclick='adOpenEdit(@json($r['updateUrl']), @json($r['rawLabel']))' class="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-blue-50 border border-blue-200 text-blue-700 text-xs font-semibold hover:bg-blue-100"><i class="fas fa-pen"></i> Modifier</button>
              <form method="POST" action="{{ $r['deleteUrl'] }}" class="inline" onsubmit="return confirm('Supprimer définitivement ce document ?')">
                @csrf @method('DELETE')
                <button type="submit" class="inline-flex items-center gap-1 px-3 py-1 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs font-semibold hover:bg-red-100"><i class="fas fa-trash"></i> Supprimer</button>
              </form>
            @else
              <span class="inline-flex items-center gap-1 px-2 py-1 text-[11px] text-gray-400" title="Document généré par l'application ou déposé par un tiers : non modifiable"><i class="fas fa-lock"></i></span>
            @endif
          </td>
        </tr>
        @endforeach
        <tr id="adEmptyRow" style="display:none;"><td colspan="6" class="py-4 text-center text-sm text-gray-400">Aucun document ne correspond.</td></tr>
      </tbody>
    </table>
  </div>
  <div id="adEditModal" style="display:none;position:fixed;inset:0;z-index:60;background:rgba(15,23,42,.5);align-items:center;justify-content:center;padding:16px;">
    <form id="adEditForm" method="POST" enctype="multipart/form-data" class="bg-white rounded-2xl shadow-xl w-full" style="max-width:480px;padding:24px;">
      @csrf @method('PUT')
      <h4 class="text-base font-bold text-gray-800 mb-4">Modifier le document</h4>
      <div class="mb-3">
        <label class="block text-xs font-semibold text-gray-600 mb-1">Libellé</label>
        <input type="text" name="label" id="adEditLabel" required maxlength="191" class="w-full border border-gray-300 rounded-xl px-3 py-2 text-sm">
      </div>
      <div class="mb-5">
        <label class="block text-xs font-semibold text-gray-600 mb-1">Remplacer le fichier (facultatif)</label>
        <input type="file" name="document" class="w-full border border-gray-300 rounded-xl px-3 py-2 text-sm">
      </div>
      <div style="display:flex;justify-content:flex-end;gap:8px;">
        <button type="button" onclick="adCloseEdit()" class="px-4 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-semibold">Annuler</button>
        <button type="submit" class="px-5 py-2 rounded-xl bg-[#2453d6] hover:bg-blue-700 text-white text-sm font-semibold">Enregistrer</button>
      </div>
    </form>
  </div>
  <script>
  function adOpenEdit(url, label) {
    document.getElementById('adEditForm').setAttribute('action', url);
    document.getElementById('adEditLabel').value = label;
    document.getElementById('adEditModal').style.display = 'flex';
  }
  function adCloseEdit() { document.getElementById('adEditModal').style.display = 'none'; }
  (function () {
    var cat = document.getElementById('adCategoryFilter');
    var q = document.getElementById('adSearch');
    var rows = document.querySelectorAll('#adTable tbody tr[data-cat]');
    var empty = document.getElementById('adEmptyRow');
    function apply() {
      var c = cat ? cat.value : '';
      var t = q ? q.value.trim().toLowerCase() : '';
      var shown = 0;
      rows.forEach(function (r) {
        var ok = (!c || r.getAttribute('data-cat') === c) && (!t || r.getAttribute('data-text').indexOf(t) !== -1);
        r.style.display = ok ? '' : 'none';
        if (ok) shown++;
      });
      if (empty) empty.style.display = shown ? 'none' : '';
    }
    if (cat) cat.addEventListener('change', apply);
    if (q) q.addEventListener('input', apply);
  })();
  </script>
  @endif
</section>
