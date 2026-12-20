{{-- Gestion des employés > Documents : documents numériques d'un agent (consultation / téléchargement). --}}
@php
  $edSelectedId = (string) request('selected_employee', '');
  $edEmployee = ($edSelectedId !== '' && $editingPersonnel && (string) $editingPersonnel->id === $edSelectedId) ? $editingPersonnel : null;
  $edQ = trim((string) request('doc_q', ''));
  $edResults = collect();
  if (!$edEmployee && $edQ !== '') {
    $edResults = (new \App\Services\PersonnelExtractService($adminScope ?? null))
      ->rows(['q' => $edQ, 'status' => 'all'])->take(20);
  }
@endphp
<div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5">
  <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <div>
      <h3 class="text-lg font-bold text-gray-800"><i class="fas fa-folder-open mr-2 text-blue-500"></i>Documents numériques de l'agent</h3>
      <p class="text-sm text-gray-500">Recherchez un agent par nom ou matricule pour consulter tous ses documents numériques.</p>
    </div>
    @if($edEmployee)
    <a href="{{ route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'employees', 'employees_subtab' => 'documents']) }}" class="px-4 py-2 rounded-xl border border-gray-300 text-sm font-semibold text-gray-700 hover:bg-gray-50">Changer d'agent</a>
    @endif
  </div>

  @unless($edEmployee)
  <form method="GET" action="{{ route('admin.index') }}" style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:12px;">
    <input type="hidden" name="tab" value="personnel">
    <input type="hidden" name="personnel_tab" value="employees">
    <input type="hidden" name="employees_subtab" value="documents">
    <input type="text" name="doc_q" value="{{ $edQ }}" placeholder="Nom, prénoms ou matricule" autofocus class="border border-gray-300 rounded-xl px-4 py-2.5 text-sm" style="min-width:280px;flex:1;">
    <button type="submit" class="px-5 py-2.5 rounded-xl bg-[#2453d6] text-white text-sm font-semibold hover:bg-blue-700 transition">Rechercher</button>
  </form>

  @if($edQ !== '')
    @if($edResults->isEmpty())
      <div class="rounded-xl bg-gray-50 border border-gray-200 px-4 py-4 text-sm text-gray-500">Aucun agent trouvé pour « {{ $edQ }} ».</div>
    @else
      <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
          <thead><tr class="text-left text-gray-500 border-b border-gray-100"><th class="py-2 pr-4">Matricule</th><th class="py-2 pr-4">Nom & prénoms</th><th class="py-2 pr-4">Direction</th><th class="py-2 pr-4">Emploi</th><th class="py-2">Action</th></tr></thead>
          <tbody>
            @foreach($edResults as $r)
            <tr class="border-b border-gray-100">
              <td class="py-2.5 pr-4 text-gray-600">{{ $r['matricule'] ?: '-' }}</td>
              <td class="py-2.5 pr-4 text-gray-800 font-semibold">{{ trim($r['nom'] . ' ' . $r['prenoms']) }}</td>
              <td class="py-2.5 pr-4 text-gray-600">{{ $r['direction'] ?: '-' }}</td>
              <td class="py-2.5 pr-4 text-gray-600">{{ $r['job'] ?: '-' }}</td>
              <td class="py-2.5"><a href="{{ route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'employees', 'employees_subtab' => 'documents', 'selected_employee' => $r['id']]) }}" class="text-sm font-semibold text-[#2453d6]">Voir les documents</a></td>
            </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @endif
  @else
    <div class="rounded-xl bg-gray-50 border border-gray-200 px-4 py-4 text-sm text-gray-500">Saisissez un nom ou un matricule pour afficher les documents d'un agent.</div>
  @endif
  @endunless

  @if($edEmployee)
  <div class="rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-900 flex flex-wrap items-center justify-between gap-2">
    <span><strong>{{ $edEmployee->full_name }}</strong> — matricule {{ $edEmployee->employee_number ?: '-' }}@if($edEmployee->job_title) — {{ $edEmployee->job_title }}@endif</span>
    <a href="{{ route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'employees', 'employees_subtab' => 'register', 'selected_employee' => $edEmployee->id]) }}" class="text-xs font-semibold text-[#2453d6]">Ajouter un document (fiche de l'agent)</a>
  </div>
  @endif
</div>

@if($edEmployee)
  @include('admin.partials.agent-documents-table', ['agentSpaceEmployee' => $edEmployee, 'adReadOnly' => true])
@endif
