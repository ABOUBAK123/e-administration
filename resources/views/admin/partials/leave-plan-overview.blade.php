{{-- Congés > Planning de congé : tableau des plannings par direction (AGENT RH, DRH, super admin). --}}
@php
  $lpoSvc = app(\App\Services\Personnel\LeavePlanService::class);
  $lpoReady = \App\Models\PersonnelLeavePlan::tableReady();
  $lpoYear = (int) request('planning_year', now()->year);
  $lpoStatus = request('planning_status', 'active');
  $lpoDirection = trim((string) request('planning_direction', ''));
  $lpoSearch = mb_strtolower(trim((string) request('planning_q', '')));
  $lpoSort = in_array(request('planning_sort'), ['direction', 'matricule', 'name', 'start', 'days', 'status'], true) ? request('planning_sort') : 'direction';
  $lpoOrder = request('planning_order') === 'desc' ? 'desc' : 'asc';
  $lpoView = request('planning_view') === 'list' ? 'list' : 'grouped';
  $lpoLabels = ['pending' => ['En validation', '#b45309', '#fef3c7'], 'approved' => ['Validé', '#047857', '#d1fae5'], 'rejected' => ['Refusé', '#b91c1c', '#fee2e2'], 'cancelled' => ['Annulé', '#4b5563', '#e5e7eb']];

  $lpoAll = collect();
  if ($lpoReady) {
    $q = \App\Models\PersonnelLeavePlan::with(['employee.subEntity'])->where('plan_year', $lpoYear);
    if (!empty($adminScope['type']) && !empty($adminScope['id'])) {
      $q->where('administration_type', $adminScope['type'])->where('administration_id', $adminScope['id']);
    }
    $q->when($lpoStatus === 'active', fn ($x) => $x->whereIn('status', ['pending', 'approved']))
      ->when(in_array($lpoStatus, ['pending', 'approved', 'rejected'], true), fn ($x) => $x->where('status', $lpoStatus));
    $lpoAll = $q->orderBy('planned_start_date')->get()->map(function ($p) {
      $m = is_array($p->employee?->metadata) ? $p->employee->metadata : [];
      $p->direction_label = (string) ($m['direction_centrale'] ?? $m['direction_generale'] ?? $m['sous_direction'] ?? $p->employee?->subEntity?->name ?? '') ?: 'Sans direction';
      return $p;
    });
  }
  $lpoDirections = $lpoAll->pluck('direction_label')->unique()->sort()->values();
  $lpoFiltered = $lpoAll
    ->when($lpoDirection !== '', fn ($c) => $c->where('direction_label', $lpoDirection))
    ->when($lpoSearch !== '', fn ($c) => $c->filter(fn ($p) => str_contains(mb_strtolower(($p->employee?->full_name ?? '') . ' ' . ($p->employee?->employee_number ?? '')), $lpoSearch)));
  $lpoKey = fn ($p) => match ($lpoSort) {
    'matricule' => mb_strtolower((string) $p->employee?->employee_number),
    'name' => mb_strtolower((string) $p->employee?->full_name),
    'start' => $p->planned_start_date->toDateString(),
    'days' => (float) $p->planned_days,
    'status' => (string) $p->status,
    default => mb_strtolower($p->direction_label . '|' . ($p->employee?->full_name ?? '')),
  };
  $lpoDesc = $lpoOrder === 'desc';
  if ($lpoView === 'list') {
    $lpoList = $lpoFiltered->sortBy($lpoKey, SORT_NATURAL | SORT_FLAG_CASE, $lpoDesc)->values();
    $lpoRows = collect();
  } else {
    // Regroupé : les groupes suivent le tri « direction » (A→Z ou Z→A) ; les autres tris s'appliquent dans chaque groupe.
    $lpoRows = $lpoFiltered->groupBy('direction_label');
    $lpoRows = $lpoSort === 'direction' ? ($lpoDesc ? $lpoRows->sortKeysDesc() : $lpoRows->sortKeys()) : $lpoRows->sortKeys();
    $lpoRows = $lpoRows->map(fn ($g) => $lpoSort === 'direction' ? $g->sortBy(fn ($p) => mb_strtolower((string) $p->employee?->full_name))->values() : $g->sortBy($lpoKey, SORT_NATURAL | SORT_FLAG_CASE, $lpoDesc)->values());
  }
  $lpoSortLink = function (string $col) use ($lpoSort, $lpoOrder) {
    $next = ($lpoSort === $col && $lpoOrder === 'asc') ? 'desc' : 'asc';
    return route('admin.index', array_merge(request()->query(), ['tab' => 'personnel', 'personnel_tab' => 'leave', 'leave_subtab' => 'planning', 'planning_sort' => $col, 'planning_order' => $next]));
  };
  $lpoArrow = fn (string $col) => $lpoSort === $col ? ($lpoOrder === 'asc' ? ' ▲' : ' ▼') : '';
  $lpoTotal = $lpoFiltered->count();
  $fmtDays = fn ($d) => rtrim(rtrim(number_format((float) $d, 2, ',', ''), '0'), ',');
@endphp

<div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5">
  <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <div>
      <h3 class="text-lg font-bold text-gray-800">Planning de congé par direction</h3>
      <p class="text-sm text-gray-500">Dates prévisionnelles de congé annuel proposées par les agents.</p>
    </div>
    <span class="text-xs rounded-full bg-sky-50 text-sky-700 border border-sky-100 px-3 py-1">{{ $lpoTotal }} planning(s)</span>
  </div>

  <form method="GET" action="{{ route('admin.index') }}" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;" class="mb-4">
    <input type="hidden" name="tab" value="personnel">
    <input type="hidden" name="personnel_tab" value="leave">
    <input type="hidden" name="leave_subtab" value="planning">
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Année</label>
      <select name="planning_year" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
        @foreach(range(now()->year + 1, now()->year - 2) as $y)<option value="{{ $y }}" @selected($y === $lpoYear)>{{ $y }}</option>@endforeach
      </select>
    </div>
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Statut</label>
      <select name="planning_status" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
        <option value="active" @selected($lpoStatus === 'active')>En validation + validés</option>
        <option value="approved" @selected($lpoStatus === 'approved')>Validés</option>
        <option value="pending" @selected($lpoStatus === 'pending')>En validation</option>
        <option value="rejected" @selected($lpoStatus === 'rejected')>Refusés</option>
        <option value="all" @selected($lpoStatus === 'all')>Tous</option>
      </select>
    </div>
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Direction</label>
      <select name="planning_direction" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
        <option value="">Toutes</option>
        @foreach($lpoDirections as $dir)<option value="{{ $dir }}" @selected($dir === $lpoDirection)>{{ $dir }}</option>@endforeach
      </select>
    </div>
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Agent</label>
      <input type="text" name="planning_q" value="{{ request('planning_q') }}" placeholder="Nom ou matricule" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
    </div>
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Trier par</label>
      <select name="planning_sort" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
        @foreach(['direction' => 'Direction', 'name' => 'Nom', 'matricule' => 'Matricule', 'start' => 'Date de départ', 'days' => 'Durée', 'status' => 'Statut'] as $k => $l)<option value="{{ $k }}" @selected($k === $lpoSort)>{{ $l }}</option>@endforeach
      </select>
    </div>
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Ordre</label>
      <select name="planning_order" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
        <option value="asc" @selected($lpoOrder === 'asc')>Croissant (A→Z)</option>
        <option value="desc" @selected($lpoOrder === 'desc')>Décroissant (Z→A)</option>
      </select>
    </div>
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Affichage</label>
      <select name="planning_view" class="border border-gray-300 rounded-xl px-3 py-2 text-sm">
        <option value="grouped" @selected($lpoView === 'grouped')>Regroupé par direction</option>
        <option value="list" @selected($lpoView === 'list')>Liste simple</option>
      </select>
    </div>
    <button type="submit" class="px-4 py-2 rounded-xl bg-[#2453d6] text-white text-sm font-semibold hover:bg-blue-700 transition">Filtrer</button>
  </form>

  @if(!$lpoReady)
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">Le module n'est pas encore activé (migration en attente).</div>
  @else
  <div class="overflow-x-auto">
    <table class="min-w-full text-sm">
      <thead>
        <tr class="text-left text-gray-500 border-b border-gray-100">
          @if($lpoView === 'list')<th class="py-3 pr-4"><a href="{{ $lpoSortLink('direction') }}" class="hover:text-[#2453d6]">Direction{{ $lpoArrow('direction') }}</a></th>@endif
          <th class="py-3 pr-4"><a href="{{ $lpoSortLink('matricule') }}" class="hover:text-[#2453d6]">Matricule{{ $lpoArrow('matricule') }}</a></th>
          <th class="py-3 pr-4"><a href="{{ $lpoSortLink('name') }}" class="hover:text-[#2453d6]">Nom & prénoms{{ $lpoArrow('name') }}</a></th>
          <th class="py-3 pr-4">Fonction</th>
          <th class="py-3 pr-4"><a href="{{ $lpoSortLink('start') }}" class="hover:text-[#2453d6]">Départ{{ $lpoArrow('start') }}</a></th>
          <th class="py-3 pr-4"><a href="{{ $lpoSortLink('days') }}" class="hover:text-[#2453d6]">Durée{{ $lpoArrow('days') }}</a></th>
          <th class="py-3 pr-4">Retour</th>
          <th class="py-3"><a href="{{ $lpoSortLink('status') }}" class="hover:text-[#2453d6]">Statut{{ $lpoArrow('status') }}</a></th>
        </tr>
      </thead>
      <tbody>
        @if($lpoView === 'list')
        @forelse($lpoList as $lp)
        @php [$txt, $fg, $bg] = $lpoLabels[$lp->status] ?? [$lp->status, '#374151', '#e5e7eb']; @endphp
        <tr class="border-b border-gray-100">
          <td class="py-2.5 pr-4 text-gray-700 font-semibold">{{ $lp->direction_label }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $lp->employee?->employee_number ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-800 font-semibold">{{ $lp->employee?->full_name ?? 'Agent supprimé' }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $lp->employee?->job_title ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-700">{{ $lp->planned_start_date->format('d/m/Y') }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $fmtDays($lp->planned_days) }} j</td>
          <td class="py-2.5 pr-4 text-gray-700">{{ $lp->returnDate()->format('d/m/Y') }}</td>
          <td class="py-2.5"><span style="background:{{ $bg }};color:{{ $fg }};padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;">{{ $txt }}</span></td>
        </tr>
        @empty
        <tr><td colspan="8" class="py-8 text-center text-sm text-gray-400">Aucun planning de congé pour ces critères.</td></tr>
        @endforelse
        @else
        @forelse($lpoRows as $dirName => $plans)
        <tr style="background:#eef2ff;">
          <td colspan="7" class="py-2 px-3 font-bold text-[#2453d6]">
            {{ $dirName }}
            <span class="text-xs font-semibold text-gray-600 ml-2">{{ $plans->count() }} agent(s) — {{ $fmtDays($plans->sum('planned_days')) }} jour(s) planifié(s)</span>
          </td>
        </tr>
        @foreach($plans as $lp)
        @php [$txt, $fg, $bg] = $lpoLabels[$lp->status] ?? [$lp->status, '#374151', '#e5e7eb']; @endphp
        <tr class="border-b border-gray-100">
          <td class="py-2.5 pr-4 text-gray-600">{{ $lp->employee?->employee_number ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-800 font-semibold">{{ $lp->employee?->full_name ?? 'Agent supprimé' }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $lp->employee?->job_title ?: '-' }}</td>
          <td class="py-2.5 pr-4 text-gray-700">{{ $lp->planned_start_date->format('d/m/Y') }}</td>
          <td class="py-2.5 pr-4 text-gray-600">{{ $fmtDays($lp->planned_days) }} j</td>
          <td class="py-2.5 pr-4 text-gray-700">{{ $lp->returnDate()->format('d/m/Y') }}</td>
          <td class="py-2.5"><span style="background:{{ $bg }};color:{{ $fg }};padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;">{{ $txt }}</span></td>
        </tr>
        @endforeach
        @empty
        <tr><td colspan="7" class="py-8 text-center text-sm text-gray-400">Aucun planning de congé pour ces critères.</td></tr>
        @endforelse
        @endif
      </tbody>
    </table>
  </div>
  @endif
</div>
