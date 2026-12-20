{{-- Gestion des employés > Référentiels : grades, catégories, emplois, fonctions (par administration). --}}
@php
  $rfUser = auth()->user();
  $rfCan = \App\Http\Controllers\Admin\PersonnelReferenceController::canManage($rfUser);
  $rfTypes = \App\Http\Controllers\Admin\PersonnelReferenceController::TYPES;
  $rfType = null; $rfId = null;
  if (!empty($adminScope)) {
    $rfType = ($adminScope['type'] ?? '') === 'recipient' ? 'recipient' : 'emitter';
    $rfId = (string) ($adminScope['id'] ?? '');
  } elseif (preg_match('/^(emitter|recipient):(.+)$/', (string) request('ref_admin'), $m)) {
    [$rfType, $rfId] = [$m[1], $m[2]];
  }
  $rfScoped = !empty($adminScope);
  $rfRows = ($rfType && $rfId && \Illuminate\Support\Facades\Schema::hasTable('personnel_job_references'))
    ? \App\Models\PersonnelJobReference::query()->where('administration_type', $rfType)->where('administration_id', $rfId)->orderBy('label')->get()->groupBy('reference_type')
    : collect();
  $rfInput = 'border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white';
@endphp
<div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5">
  <h3 class="text-lg font-bold text-gray-800 mb-1"><i class="fas fa-sitemap mr-2 text-indigo-500"></i>Paramètres du personnel</h3>
  <p class="text-sm text-gray-500 mb-4">Créez les grades, catégories, emplois et fonctions proposés dans les fiches agents et les filtres de la liste, pour chaque administration.</p>

  @if(!$rfCan)
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">Accès réservé aux RH.</div>
  @else
  @if(!$rfScoped)
  <form method="GET" action="{{ route('admin.index') }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin-bottom:16px;">
    <input type="hidden" name="tab" value="personnel">
    <input type="hidden" name="personnel_tab" value="employees">
    <input type="hidden" name="employees_subtab" value="references">
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Administration</label>
      <select name="ref_admin" class="{{ $rfInput }}" style="min-width:280px;" onchange="this.form.submit()">
        <option value="">— Choisir —</option>
        @foreach(($emitters ?? []) as $e)<option value="emitter:{{ $e->id }}" {{ $rfType === 'emitter' && $rfId === (string) $e->id ? 'selected' : '' }}>{{ $e->name }} (émettrice)</option>@endforeach
        @foreach(($recipients ?? []) as $r)<option value="recipient:{{ $r->id }}" {{ $rfType === 'recipient' && $rfId === (string) $r->id ? 'selected' : '' }}>{{ $r->name }} (réceptrice)</option>@endforeach
      </select>
    </div>
  </form>
  @endif

  @if(!$rfType || !$rfId)
    <div class="rounded-xl bg-gray-50 border border-gray-200 px-4 py-4 text-sm text-gray-500">Choisissez une administration pour gérer ses référentiels.</div>
  @else
  <div class="rounded-xl border border-dashed border-indigo-300 bg-indigo-50 p-4 mb-4">
    <h4 class="text-sm font-bold text-gray-800 mb-1"><i class="fas fa-file-import mr-1 text-indigo-600"></i> Importer une liste</h4>
    <p class="text-xs text-gray-600 mb-3">Fichier Excel (.xlsx, .xls) ou CSV avec une seule colonne : un libellé par ligne (la ligne d'en-tête est ignorée). Les valeurs déjà existantes sont ignorées.</p>
    <form method="POST" action="{{ route('admin.personnel.references.import') }}" enctype="multipart/form-data" style="display:flex;flex-wrap:wrap;gap:8px;align-items:end;">
      @csrf
      @unless($rfScoped)
      <input type="hidden" name="administration_type" value="{{ $rfType }}"><input type="hidden" name="administration_id" value="{{ $rfId }}">
      @endunless
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Liste à importer</label>
        <select name="reference_type" id="rf-import-type" class="{{ $rfInput }}">
          @foreach($rfTypes as $typeKey => $typeLabel)<option value="{{ $typeKey }}" {{ $typeKey === 'employment' ? 'selected' : '' }}>{{ $typeLabel }}</option>@endforeach
        </select>
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Fichier</label>
        <input type="file" name="list_file" accept=".xlsx,.xls,.csv,.txt" required class="{{ $rfInput }}">
      </div>
      <button type="submit" class="px-5 py-2 rounded-xl bg-[#2453d6] text-white text-sm font-semibold hover:bg-blue-700">Importer</button>
      <a id="rf-template-link" href="{{ route('admin.personnel.references.template', ['type' => 'employment']) }}" class="px-4 py-2 rounded-xl border border-gray-300 bg-white text-sm font-semibold text-gray-700 hover:bg-gray-50"><i class="fas fa-download mr-1"></i> Modèle CSV</a>
    </form>
    @error('list_file')<p class="text-xs text-red-600 mt-2">{{ $message }}</p>@enderror
    <script>
      (function () {
        var sel = document.getElementById('rf-import-type'), link = document.getElementById('rf-template-link');
        if (!sel || !link) return;
        sel.addEventListener('change', function () { link.href = link.href.replace(/type=[a-z]+/, 'type=' + sel.value); });
      })();
    </script>
  </div>
  @error('label')<div class="rounded-xl border border-red-200 bg-red-50 px-4 py-2 text-sm text-red-700 mb-3">{{ $message }}</div>@enderror
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:16px;">
    @foreach($rfTypes as $typeKey => $typeLabel)
    @php $items = $rfRows[$typeKey] ?? collect(); @endphp
    <div class="rounded-xl border border-gray-200 p-4">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
        <h4 class="text-sm font-bold text-gray-800">{{ $typeLabel }}</h4>
        <span class="text-xs text-gray-500">{{ $items->count() }}</span>
      </div>
      <form method="POST" action="{{ route('admin.personnel.references.store') }}" style="display:flex;gap:6px;margin-bottom:10px;">
        @csrf
        <input type="hidden" name="reference_type" value="{{ $typeKey }}">
        @unless($rfScoped)
        <input type="hidden" name="administration_type" value="{{ $rfType }}"><input type="hidden" name="administration_id" value="{{ $rfId }}">
        @endunless
        <input type="text" name="label" maxlength="100" required placeholder="Nouveau libellé" class="{{ $rfInput }}" style="flex:1;min-width:0;">
        <button type="submit" class="px-3 py-2 rounded-xl bg-[#2453d6] text-white text-sm font-semibold hover:bg-blue-700">Ajouter</button>
      </form>
      <ul style="max-height:260px;overflow:auto;">
        @forelse($items as $ref)
        <li style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:5px 0;border-bottom:1px solid #f1f5f9;" class="text-sm text-gray-700">
          <span>{{ $ref->label }}</span>
          <form method="POST" action="{{ route('admin.personnel.references.destroy', $ref) }}" onsubmit="return confirm('Supprimer « {{ addslashes($ref->label) }} » ?')">
            @csrf @method('DELETE')
            <button type="submit" class="text-xs font-semibold text-red-600 hover:text-red-800" title="Supprimer"><i class="fas fa-trash"></i></button>
          </form>
        </li>
        @empty
        <li class="text-sm text-gray-400">Aucune valeur.@if($typeKey === 'category') Les catégories A, B, C, D restent toujours proposées.@endif</li>
        @endforelse
      </ul>
    </div>
    @endforeach
  </div>
  @endif
  @endif
</div>
