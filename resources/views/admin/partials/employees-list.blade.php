{{-- Gestion des employés > Liste des agents : recherche par direction, emploi, grade, catégorie + export Excel / CSV / PDF. --}}
@php
  $elSvc = new \App\Services\PersonnelExtractService($adminScope ?? null);
  $elOpt = $elSvc->options();
  $elF = \App\Services\PersonnelExtractService::filtersFromRequest(request()->all());
  $elAll = $elSvc->rows($elF);
  $elPerPage = 25;
  $elPage = max(1, (int) request('lf_page', 1));
  $elPages = max(1, (int) ceil($elAll->count() / $elPerPage));
  $elPage = min($elPage, $elPages);
  $elRows = $elAll->slice(($elPage - 1) * $elPerPage, $elPerPage);
  $elQuery = ['lf_direction' => $elF['direction'], 'lf_job' => $elF['job'], 'lf_grade' => $elF['grade'], 'lf_category' => $elF['category'], 'lf_q' => $elF['q'], 'lf_status' => $elF['status']];
  $elBase = ['tab' => 'personnel', 'personnel_tab' => 'employees', 'employees_subtab' => 'list'];
  $elSel = fn ($cur, $val) => (string) $cur === (string) $val ? 'selected' : '';
  $elInput = 'w-full border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white';
@endphp
<div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5">
  <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <div>
      <h3 class="text-lg font-bold text-gray-800">Liste des agents</h3>
      <p class="text-sm text-gray-500">Recherchez par direction, emploi, grade et catégorie, puis exportez le résultat.</p>
    </div>
    <span class="text-xs rounded-full bg-sky-50 text-sky-700 border border-sky-100 px-3 py-1">{{ $elAll->count() }} agent(s)</span>
  </div>

  <form method="GET" action="{{ route('admin.index') }}" class="mb-4">
    @foreach($elBase as $bk => $bv)<input type="hidden" name="{{ $bk }}" value="{{ $bv }}">@endforeach
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;margin-bottom:12px;">
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Direction</label>
        <select name="lf_direction" class="{{ $elInput }}">
          <option value="">Toutes</option>
          @foreach($elOpt['directions'] as $d)<option value="{{ $d }}" {{ $elSel($elF['direction'], $d) }}>{{ $d }}</option>@endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Emploi</label>
        <select name="lf_job" class="{{ $elInput }}">
          <option value="">Tous</option>
          @foreach($elOpt['jobs'] as $j)<option value="{{ $j }}" {{ $elSel($elF['job'], $j) }}>{{ $j }}</option>@endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Grade</label>
        <select name="lf_grade" class="{{ $elInput }}">
          <option value="">Tous</option>
          @foreach($elOpt['grades'] as $g)<option value="{{ $g }}" {{ $elSel($elF['grade'], $g) }}>{{ $g }}</option>@endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Catégorie</label>
        <select name="lf_category" class="{{ $elInput }}">
          <option value="">Toutes</option>
          @foreach($elOpt['categories'] as $c)<option value="{{ $c }}" {{ $elSel($elF['category'], $c) }}>{{ $c }}</option>@endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Situation</label>
        <select name="lf_status" class="{{ $elInput }}">
          <option value="active" {{ $elSel($elF['status'], 'active') }}>Agents en activité</option>
          <option value="all" {{ $elSel($elF['status'], 'all') }}>Tous les agents</option>
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Recherche</label>
        <input type="text" name="lf_q" value="{{ $elF['q'] }}" placeholder="Nom, matricule, emploi…" class="{{ $elInput }}">
      </div>
    </div>
    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
      <button type="submit" class="px-5 py-2 rounded-xl bg-[#2453d6] text-white text-sm font-semibold hover:bg-blue-700 transition">Rechercher</button>
      <a href="{{ route('admin.index', $elBase) }}" class="px-4 py-2 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">Réinitialiser</a>
      <span style="margin-left:auto;display:flex;flex-wrap:wrap;gap:8px;">
        <a href="{{ route('admin.personnel.employees.list.export', array_merge($elQuery, ['format' => 'xlsx'])) }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-emerald-300 bg-emerald-50 text-emerald-800 text-sm font-semibold hover:bg-emerald-100"><i class="fas fa-file-excel"></i> Excel</a>
        <a href="{{ route('admin.personnel.employees.list.export', array_merge($elQuery, ['format' => 'csv'])) }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-gray-300 bg-gray-50 text-gray-700 text-sm font-semibold hover:bg-gray-100"><i class="fas fa-file-csv"></i> CSV</a>
        <a href="{{ route('admin.personnel.employees.list.export', array_merge($elQuery, ['format' => 'pdf'])) }}" class="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-red-300 bg-red-50 text-red-700 text-sm font-semibold hover:bg-red-100"><i class="fas fa-file-pdf"></i> PDF</a>
      </span>
    </div>
  </form>

  <div class="overflow-x-auto">
    <table class="min-w-full text-sm">
      <thead>
        <tr class="text-left text-gray-500 border-b border-gray-100">
          <th class="py-3 pr-4">Matricule</th><th class="py-3 pr-4">Nom & prénoms</th><th class="py-3 pr-4">Direction</th>
          <th class="py-3 pr-4">Emploi</th><th class="py-3 pr-4">Grade</th><th class="py-3 pr-4">Cat.</th><th class="py-3 pr-4">Statut</th><th class="py-3">Action</th>
        </tr>
      </thead>
      <tbody>
        @forelse($elRows as $r)
        <tr class="border-b border-gray-100">
          <td class="py-2.5 pr-4 text-gray-600">{{ $r['matricule'] ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-800 font-semibold">{{ trim($r['nom'] . ' ' . $r['prenoms']) }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $r['direction'] ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $r['job'] ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $r['grade'] ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $r['category'] ?: '-' }}</td>
          <td class="py-2.5 pr-4"><span class="inline-flex px-2.5 py-1 rounded-full text-xs font-semibold bg-gray-100 text-gray-700">{{ $r['status'] }}</span></td>
          <td class="py-2.5"><a href="{{ route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'employees', 'employees_subtab' => 'register', 'selected_employee' => $r['id']]) }}" class="text-sm font-semibold text-[#2453d6]">Ouvrir</a></td>
        </tr>
        @empty
        <tr><td colspan="8" class="py-8 text-center text-sm text-gray-400">Aucun agent pour ces critères.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>

  @if($elPages > 1)
  <div style="display:flex;align-items:center;justify-content:center;gap:10px;margin-top:14px;">
    @if($elPage > 1)<a href="{{ route('admin.index', array_merge($elBase, $elQuery, ['lf_page' => $elPage - 1])) }}" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">← Précédent</a>@endif
    <span class="text-xs text-gray-500">Page {{ $elPage }} / {{ $elPages }}</span>
    @if($elPage < $elPages)<a href="{{ route('admin.index', array_merge($elBase, $elQuery, ['lf_page' => $elPage + 1])) }}" class="px-3 py-1.5 rounded-lg border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">Suivant →</a>@endif
  </div>
  @endif
</div>
