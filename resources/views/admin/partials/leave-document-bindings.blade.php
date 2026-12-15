{{-- Parametrage : modele de document a utiliser par administration pour le titre et la decision de conge. --}}
@php
  $bindTypes = \App\Services\Personnel\PersonnelLeaveDocumentService::TYPES;
  $bindScope = $adminScope ?? null;
  $bindTemplates = \App\Models\DocumentTemplate::query()
      ->when($bindScope && ($bindScope['type'] ?? 'emitter') === 'emitter', fn ($q) => $q->where('administration_id', $bindScope['id']))
      ->orderBy('name')->get(['id', 'name', 'administration_id']);
  $bindExisting = \App\Models\PersonnelDocumentBinding::query()
      ->when($bindScope, fn ($q) => $q->where('administration_type', $bindScope['type'])->where('administration_id', $bindScope['id']))
      ->where('is_active', true)->get()->groupBy(fn ($b) => $b->administration_type . ':' . $b->administration_id);
  $bindAdminNames = [];
  foreach (($emitters ?? []) as $x) { $bindAdminNames['emitter:' . $x->id] = $x->name; }
  foreach (($recipients ?? []) as $x) { $bindAdminNames['recipient:' . $x->id] = $x->name; }
@endphp
<section class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 xl:col-span-2">
  <div class="mb-4">
    <h3 class="text-lg font-bold text-gray-800">Modèles de documents RH</h3>
    <p class="text-sm text-gray-500">Modèle (DOCX) utilisé par votre administration pour générer automatiquement le titre et la décision de congé à la fin de la validation.</p>
  </div>

  <form method="POST" action="{{ route('admin.personnel.leave-documents.bindings') }}" class="grid grid-cols-1 md:grid-cols-2 gap-3">
    @csrf
    @if($bindScope)
      <input type="hidden" name="administration_type" value="{{ $bindScope['type'] }}">
      <input type="hidden" name="administration_id" value="{{ $bindScope['id'] }}">
    @else
      <div>
        <label class="block text-sm font-semibold text-gray-700 mb-1">Type d'administration</label>
        <select name="administration_type" class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm">
          <option value="emitter">Émettrice</option>
          <option value="recipient">Destinataire</option>
        </select>
      </div>
      <div>
        <label class="block text-sm font-semibold text-gray-700 mb-1">Administration</label>
        <select name="administration_id" required class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm">
          <option value="">Sélectionner…</option>
          @foreach(($emitters ?? []) as $x)<option value="{{ $x->id }}">{{ $x->name }} (émettrice)</option>@endforeach
          @foreach(($recipients ?? []) as $x)<option value="{{ $x->id }}">{{ $x->name }} (destinataire)</option>@endforeach
        </select>
      </div>
    @endif

    @foreach($bindTypes as $bindType => $bindInfo)
    @php $bindCurrent = $bindScope ? optional(($bindExisting[$bindScope['type'] . ':' . $bindScope['id']] ?? collect())->firstWhere('document_type', $bindType))->template_id : null; @endphp
    <div>
      <label class="block text-sm font-semibold text-gray-700 mb-1">{{ $bindInfo['label'] }}</label>
      <select name="templates[{{ $bindType }}]" class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm">
        <option value="">— Aucun (pas de génération) —</option>
        @foreach($bindTemplates as $t)
        <option value="{{ $t->id }}" {{ $bindCurrent === $t->id ? 'selected' : '' }}>{{ $t->name }}</option>
        @endforeach
      </select>
    </div>
    @endforeach

    <div class="md:col-span-2">
      <button type="submit" class="px-6 py-2.5 bg-[#2453d6] text-white rounded-xl text-sm font-semibold">Enregistrer les modèles</button>
    </div>
  </form>

  @if(!$bindScope && $bindExisting->isNotEmpty())
  <div class="mt-4 text-xs text-gray-600 space-y-1">
    <div class="font-semibold text-gray-700">Configurations existantes</div>
    @foreach($bindExisting as $key => $items)
      <div>{{ $bindAdminNames[$key] ?? $key }} :
        @foreach($items as $b){{ $bindTypes[$b->document_type]['label'] ?? $b->document_type }} → {{ $bindTemplates->firstWhere('id', $b->template_id)?->name ?? '?' }}@if(!$loop->last) ; @endif @endforeach
      </div>
    @endforeach
  </div>
  @endif

  <details class="mt-4">
    <summary class="text-sm font-semibold text-[#2453d6] cursor-pointer">Variables utilisables dans vos modèles</summary>
    <p class="text-xs text-gray-500 mt-2">Écrivez-les entre doubles accolades, par exemple <code>&#123;&#123;nom_complet&#125;&#125;</code> (ou entre crochets).</p>
    <ul class="mt-2 grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-1 text-xs text-gray-600">
      @foreach(\App\Services\Personnel\PersonnelLeaveDocumentService::VARIABLES as $vk => $vl)
      <li><code class="bg-gray-100 px-1 rounded">&#123;&#123;{{ $vk }}&#125;&#125;</code> — {{ $vl }}</li>
      @endforeach
    </ul>
  </details>
</section>
