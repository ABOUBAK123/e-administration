{{-- Paramétrage des types de documents des agents, par administration. --}}
@php
  $dtUser = auth()->user();
  $dtCan = \App\Http\Controllers\Admin\PersonnelDocumentTypeController::canManage($dtUser);
@endphp
@if($dtCan && \App\Models\PersonnelDocumentType::tableReady())
@php
  $dtType = null; $dtId = null;
  if (!empty($adminScope)) {
    $dtType = ($adminScope['type'] ?? '') === 'recipient' ? 'recipient' : 'emitter';
    $dtId = (string) ($adminScope['id'] ?? '');
  } elseif (preg_match('/^(emitter|recipient):(.+)$/', (string) request('dt_admin'), $m)) {
    [$dtType, $dtId] = [$m[1], $m[2]];
  } elseif (!empty($editingPersonnel)) {
    $dtType = $editingPersonnel->administration_type; $dtId = (string) $editingPersonnel->administration_id;
  }
  $dtConfigured = $dtType && $dtId && \App\Models\PersonnelDocumentType::hasConfiguration($dtType, $dtId);
  $dtRows = $dtConfigured
    ? \App\Models\PersonnelDocumentType::query()->where('administration_type', $dtType)->where('administration_id', $dtId)->orderBy('label')->get()
    : collect();
  $dtDefaults = collect(\App\Models\PersonnelDocumentType::DEFAULTS);
  $dtScoped = !empty($adminScope);
  $dtInput = 'border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white';
@endphp
<details class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5" {{ request()->has('dt_admin') || $errors->has('label') ? 'open' : '' }}>
  <summary class="cursor-pointer text-base font-bold text-gray-800"><i class="fas fa-folder-tree text-indigo-600"></i> Types de documents des agents</summary>
  <p class="text-sm text-gray-500 mt-2 mb-4">Définissez, pour chaque administration, les types de documents disponibles dans les fiches agents et ceux que l'agent peut déposer lui-même depuis son espace.</p>

  @if(!$dtScoped)
  <form method="GET" action="{{ route('admin.index') }}" style="display:flex;flex-wrap:wrap;gap:8px;align-items:end;margin-bottom:16px;">
    <input type="hidden" name="tab" value="personnel">
    <input type="hidden" name="personnel_tab" value="employees">
    <div>
      <label class="block text-xs font-semibold text-gray-600 mb-1">Administration</label>
      <select name="dt_admin" class="{{ $dtInput }}" style="min-width:280px;" onchange="this.form.submit()">
        <option value="">— Choisir —</option>
        @foreach(($emitters ?? []) as $e)<option value="emitter:{{ $e->id }}" {{ $dtType === 'emitter' && $dtId === (string) $e->id ? 'selected' : '' }}>{{ $e->name }} (émettrice)</option>@endforeach
        @foreach(($recipients ?? []) as $r)<option value="recipient:{{ $r->id }}" {{ $dtType === 'recipient' && $dtId === (string) $r->id ? 'selected' : '' }}>{{ $r->name }} (réceptrice)</option>@endforeach
      </select>
    </div>
  </form>
  @endif

  @if($dtType && $dtId)
    @php $dtHidden = $dtScoped ? '' : '<input type="hidden" name="administration_type" value="'.e($dtType).'"><input type="hidden" name="administration_id" value="'.e($dtId).'">'; @endphp

    @if($dtConfigured)
      <div style="overflow-x:auto;">
        <table class="min-w-full text-sm">
          <thead><tr class="text-left text-xs uppercase text-gray-500 border-b border-gray-200">
            <th class="py-2 pr-3">Libellé</th><th class="py-2 pr-3">Code</th><th class="py-2 pr-3">Déposable par l'agent</th><th class="py-2 pr-3">Actif</th><th class="py-2 text-right">Actions</th>
          </tr></thead>
          <tbody>
          @foreach($dtRows as $row)
            <tr class="border-b border-gray-100">
              <form method="POST" action="{{ route('admin.personnel.document-types.update', $row->id) }}" id="dtf-{{ $row->id }}">@csrf @method('PUT')</form>
              <td class="py-2 pr-3"><input form="dtf-{{ $row->id }}" type="text" name="label" value="{{ $row->label }}" required maxlength="191" class="{{ $dtInput }}" style="min-width:220px;"></td>
              <td class="py-2 pr-3 text-xs text-gray-400">{{ $row->code }}</td>
              <td class="py-2 pr-3"><label><input form="dtf-{{ $row->id }}" type="checkbox" name="allow_agent_upload" value="1" {{ $row->allow_agent_upload ? 'checked' : '' }}> Oui</label></td>
              <td class="py-2 pr-3"><label><input form="dtf-{{ $row->id }}" type="checkbox" name="is_active" value="1" {{ $row->is_active ? 'checked' : '' }}> Oui</label></td>
              <td class="py-2 text-right whitespace-nowrap">
                <button form="dtf-{{ $row->id }}" type="submit" class="px-3 py-1 rounded-lg bg-blue-50 border border-blue-200 text-blue-700 text-xs font-semibold hover:bg-blue-100"><i class="fas fa-floppy-disk"></i> Enregistrer</button>
                <form method="POST" action="{{ route('admin.personnel.document-types.destroy', $row->id) }}" class="inline" onsubmit="return confirm('Supprimer ce type ? Les documents déjà déposés sont conservés.')">@csrf @method('DELETE')
                  <button type="submit" class="px-3 py-1 rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs font-semibold hover:bg-red-100"><i class="fas fa-trash"></i></button>
                </form>
              </td>
            </tr>
          @endforeach
          </tbody>
        </table>
      </div>
    @else
      <div class="rounded-xl bg-gray-50 border border-gray-200 px-4 py-3 text-sm text-gray-600 mb-3">
        Aucun type personnalisé pour cette administration : la liste par défaut s'applique
        ({{ $dtDefaults->map(fn ($d) => $d[0])->implode(', ') }}). Seul le <b>CV</b> est déposable par l'agent.
        <form method="POST" action="{{ route('admin.personnel.document-types.seed') }}" style="margin-top:8px;">@csrf {!! $dtHidden !!}
          <button type="submit" class="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white text-xs font-semibold">Personnaliser cette liste</button>
        </form>
      </div>
    @endif

    <form method="POST" action="{{ route('admin.personnel.document-types.store') }}" style="display:flex;flex-wrap:wrap;gap:12px;align-items:end;margin-top:16px;">
      @csrf {!! $dtHidden !!}
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Nouveau type de document</label>
        <input type="text" name="label" required maxlength="191" placeholder="Ex. Diplôme, Contrat, Pièce d'identité" class="{{ $dtInput }}" style="min-width:300px;">
        @error('label')<p class="text-xs text-red-600 mt-1">{{ $message }}</p>@enderror
      </div>
      <label class="text-sm text-gray-700" style="padding-bottom:8px;"><input type="checkbox" name="allow_agent_upload" value="1"> Déposable par l'agent depuis son espace</label>
      <button type="submit" class="px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-sm font-semibold">Ajouter</button>
    </form>
  @elseif(!$dtScoped)
    <p class="text-sm text-gray-500">Choisissez une administration pour gérer ses types de documents.</p>
  @endif
</details>
@endif
