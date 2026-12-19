{{-- Extraction de listes d'agents : sexe, tranche d'âge, entité, grade, catégorie, emploi. --}}
@php
  $exSvc = new \App\Services\PersonnelExtractService($adminScope ?? null);
  $exOpt = $exSvc->options();
  $exF = \App\Services\PersonnelExtractService::filtersFromRequest(request()->all());
  $exRun = request()->has('lf_run');
  $exRows = $exRun ? $exSvc->rows($exF) : collect();
  $exLimit = 300;
  $exQuery = ['lf_gender' => $exF['gender'], 'lf_age' => $exF['age_band'], 'lf_entity' => $exF['entity'], 'lf_grade' => $exF['grade'], 'lf_category' => $exF['category'], 'lf_job' => $exF['job'], 'lf_status' => $exF['status']];
  $exSel = fn ($cur, $val) => (string) $cur === (string) $val ? 'selected' : '';
  $exInput = 'w-full border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white';
@endphp
<div id="extraction" class="rounded-2xl border border-gray-200 bg-white shadow-sm p-5 mb-5">
  <div style="display:flex;align-items:center;gap:8px;margin-bottom:4px;">
    <i class="fa fa-filter text-teal-600"></i>
    <h4 class="font-semibold text-gray-800">Extraction de listes d'agents</h4>
  </div>
  <p class="text-xs text-gray-500 mb-4">Choisissez un ou plusieurs critères (laissez « Tous » pour ne pas filtrer), puis extrayez la liste à l'écran ou en Excel / CSV.</p>

  <form method="GET" action="{{ route('admin.index') }}#extraction">
    <input type="hidden" name="tab" value="personnel">
    <input type="hidden" name="personnel_tab" value="dashboard">
    <input type="hidden" name="lf_run" value="1">
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;margin-bottom:16px;">
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Sexe</label>
        <select name="lf_gender" class="{{ $exInput }}">
          <option value="">Tous</option>
          <option value="M" {{ $exSel($exF['gender'], 'M') }}>Masculin</option>
          <option value="F" {{ $exSel($exF['gender'], 'F') }}>Féminin</option>
          <option value="N" {{ $exSel($exF['gender'], 'N') }}>Non renseigné</option>
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Tranche d'âge</label>
        <select name="lf_age" class="{{ $exInput }}">
          <option value="">Toutes</option>
          @foreach(\App\Services\PersonnelExtractService::AGE_BANDS as $bandKey => $band)
            <option value="{{ $bandKey }}" {{ $exSel($exF['age_band'], $bandKey) }}>{{ $band[0] }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Entité sous tutelle</label>
        <select name="lf_entity" class="{{ $exInput }}">
          <option value="">Toutes</option>
          @foreach($exOpt['entities'] as $ent)
            <option value="{{ $ent->id }}" {{ $exSel($exF['entity'], $ent->id) }}>{{ $ent->name }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Catégorie</label>
        <select name="lf_category" class="{{ $exInput }}">
          <option value="">Toutes</option>
          @foreach($exOpt['categories'] as $cat)
            <option value="{{ $cat }}" {{ $exSel($exF['category'], $cat) }}>{{ $cat }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Grade</label>
        <select name="lf_grade" class="{{ $exInput }}">
          <option value="">Tous</option>
          @foreach($exOpt['grades'] as $g)
            <option value="{{ $g }}" {{ $exSel($exF['grade'], $g) }}>{{ $g }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Emploi</label>
        <select name="lf_job" class="{{ $exInput }}">
          <option value="">Tous</option>
          @foreach($exOpt['jobs'] as $j)
            <option value="{{ $j }}" {{ $exSel($exF['job'], $j) }}>{{ $j }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Situation</label>
        <select name="lf_status" class="{{ $exInput }}">
          <option value="active" {{ $exSel($exF['status'], 'active') }}>Agents actifs</option>
          <option value="all" {{ $exSel($exF['status'], 'all') }}>Tous les agents</option>
        </select>
      </div>
    </div>
    <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:10px;">
      <button type="submit" class="px-6 py-2.5 rounded-xl bg-[#2453d6] hover:bg-blue-700 text-white text-sm font-semibold"><i class="fa fa-magnifying-glass"></i> Extraire la liste</button>
      <a href="{{ route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'dashboard']) }}#extraction" class="px-6 py-2.5 rounded-xl bg-gray-100 hover:bg-gray-200 text-gray-700 text-sm font-semibold">Réinitialiser</a>
    </div>
  </form>

  @if($exRun)
  @php
    $exByG = $exRows->groupBy('gender')->map->count();
  @endphp
  <div style="margin-top:20px;border-top:1px solid #e5e7eb;padding-top:16px;">
    <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;margin-bottom:12px;">
      <div class="text-sm text-gray-700">
        <span class="font-bold text-gray-900">{{ $exRows->count() }}</span> agent(s) —
        <span>Masculin : <b>{{ $exByG['M'] ?? 0 }}</b></span> ·
        <span>Féminin : <b>{{ $exByG['F'] ?? 0 }}</b></span>
        @if(($exByG['N'] ?? 0) > 0) · <span>Non renseigné : <b>{{ $exByG['N'] }}</b></span>@endif
      </div>
      @if($exRows->isNotEmpty())
      <div style="display:flex;gap:8px;">
        <a href="{{ route('admin.personnel.extract.export', array_merge($exQuery, ['format' => 'xlsx'])) }}" class="px-4 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-semibold"><i class="fa fa-file-excel"></i> Excel</a>
        <a href="{{ route('admin.personnel.extract.export', array_merge($exQuery, ['format' => 'csv'])) }}" class="px-4 py-2 rounded-xl bg-gray-700 hover:bg-gray-800 text-white text-xs font-semibold"><i class="fa fa-file-csv"></i> CSV</a>
      </div>
      @endif
    </div>

    @if($exRows->isEmpty())
      <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-800 text-sm px-4 py-3">Aucun agent ne correspond à ces critères.</div>
    @else
    <div style="overflow-x:auto;">
      <table class="min-w-full text-sm">
        <thead>
          <tr class="text-left text-xs uppercase text-gray-500 border-b border-gray-200">
            @foreach(\App\Services\PersonnelExtractService::HEADINGS as $h)
              <th class="py-2 pr-4 whitespace-nowrap">{{ $h }}</th>
            @endforeach
          </tr>
        </thead>
        <tbody>
          @foreach($exRows->take($exLimit) as $r)
          <tr class="border-b border-gray-100">
            <td class="py-2 pr-4 whitespace-nowrap">{{ $r['matricule'] ?: '-' }}</td>
            <td class="py-2 pr-4 font-semibold whitespace-nowrap">{{ $r['nom'] }}</td>
            <td class="py-2 pr-4 whitespace-nowrap">{{ $r['prenoms'] }}</td>
            <td class="py-2 pr-4">{{ \App\Services\PersonnelExtractService::genderLabel($r['gender']) }}</td>
            <td class="py-2 pr-4">{{ $r['age'] ?? '-' }}</td>
            <td class="py-2 pr-4 whitespace-nowrap">{{ $r['birth'] ?: '-' }}</td>
            <td class="py-2 pr-4">{{ $r['entity'] ?: '-' }}</td>
            <td class="py-2 pr-4">{{ $r['category'] ?: '-' }}</td>
            <td class="py-2 pr-4">{{ $r['grade'] ?: '-' }}</td>
            <td class="py-2 pr-4">{{ $r['job'] ?: '-' }}</td>
            <td class="py-2 pr-4">{{ $r['status'] }}</td>
          </tr>
          @endforeach
        </tbody>
      </table>
    </div>
    @if($exRows->count() > $exLimit)
      <p class="text-xs text-gray-500 mt-2">Affichage des {{ $exLimit }} premiers agents sur {{ $exRows->count() }}. Utilisez l'export Excel / CSV pour obtenir la liste complète.</p>
    @endif
    @endif
  </div>
  @endif
</div>
