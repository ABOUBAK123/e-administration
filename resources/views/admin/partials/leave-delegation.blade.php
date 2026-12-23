{{-- Intérim de validation des congés : le valideur choisit lui-même son intérimaire. --}}
@php
  $_delUser = auth()->user();
  $_isOwnSpace = $_delUser && $agentSpaceEmployee
    && ((string) $agentSpaceEmployee->linked_user_id === (string) $_delUser->id
        || (!empty($_delUser->email) && strcasecmp((string) $agentSpaceEmployee->email, (string) $_delUser->email) === 0));
  $_canDelegate = $_isOwnSpace && \App\Http\Controllers\Admin\PersonnelLeaveDelegationController::canDelegate($_delUser);
@endphp
@if($_canDelegate)
@php
  $_delegations = \Illuminate\Support\Facades\Schema::hasTable('personnel_approver_delegations')
    ? \App\Models\PersonnelApproverDelegation::with('delegate')->where('user_id', $_delUser->id)->where('is_active', true)
        ->whereDate('end_date', '>=', now()->toDateString())->orderBy('start_date')->get()
    : collect();
  $_candidates = \App\Http\Controllers\Admin\PersonnelLeaveDelegationController::candidatesFor($_delUser);
@endphp
<div class="rounded-2xl border border-indigo-200 bg-indigo-50/40 p-5 mb-6">
  <div class="flex items-center gap-2 mb-1">
    <i class="fas fa-people-arrows text-indigo-600"></i>
    <h4 class="text-sm font-bold text-gray-800">Mon intérimaire pour la validation des congés</h4>
  </div>
  <p class="text-xs text-gray-500 mb-4">
    Pendant la période choisie (absence, mission…), les demandes de congé qui vous sont adressées sont transmises
    automatiquement à la personne désignée, même si elle appartient à une autre direction.
  </p>

  @foreach($_delegations as $d)
  <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white border border-gray-200 px-4 py-2 mb-2 text-sm">
    <div>
      <span class="font-semibold text-gray-800">{{ $d->delegate?->name ?? 'Utilisateur supprimé' }}</span>
      <span class="text-gray-500"> — du {{ $d->start_date->format('d/m/Y') }} au {{ $d->end_date->format('d/m/Y') }}</span>
      @if($d->note)<span class="text-xs text-gray-400 italic"> ({{ $d->note }})</span>@endif
    </div>
    <form method="POST" action="{{ route('admin.personnel.leave-delegations.destroy', $d->id) }}" onsubmit="return confirm('Annuler cet intérim ?')">
      @csrf @method('DELETE')
      <button type="submit" class="text-xs font-semibold text-red-600 hover:text-red-700"><i class="fas fa-xmark"></i> Annuler</button>
    </form>
  </div>
  @endforeach

  <form method="POST" action="{{ route('admin.personnel.leave-delegations.store') }}" style="margin-top:12px;">
    @csrf
    <div style="margin-bottom:12px;">
      <label class="block text-xs font-semibold text-gray-600 mb-1">Intérimaire</label>
      <div style="position:relative;">
        <input type="text" id="delegateSearch" autocomplete="off" placeholder="Saisir un nom ou une adresse e-mail…"
          class="w-full border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
        <input type="hidden" name="delegate_user_id" id="delegateUserId" required>
        <div id="delegateList" class="hidden bg-white border border-gray-200 rounded-xl shadow-lg"
          style="position:absolute;left:0;right:0;top:100%;margin-top:4px;max-height:240px;overflow-y:auto;z-index:50;"></div>
      </div>
      <p id="delegateChosen" class="text-xs text-emerald-700 mt-1 hidden"></p>
      <script>
      (function () {
        var users = @json($_candidates->map(fn ($c) => ['id' => (string) $c->id, 'name' => (string) $c->name, 'email' => (string) ($c->email ?? '')])->values());
        var input = document.getElementById('delegateSearch'), hidden = document.getElementById('delegateUserId'),
            list = document.getElementById('delegateList'), chosen = document.getElementById('delegateChosen');
        if (!input) return;
        function norm(t) { return String(t || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, ''); }
        function esc(t) { return String(t).replace(/[&<>"']/g, function (c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
        function render() {
          var q = norm(input.value.trim());
          var rows = users.filter(function (u) { return q === '' || norm(u.name + ' ' + u.email).indexOf(q) !== -1; }).slice(0, 50);
          list.innerHTML = rows.length ? rows.map(function (u) {
            return '<div data-id="' + esc(u.id) + '" class="px-3 py-2 text-sm cursor-pointer hover:bg-indigo-50"><div class="font-semibold text-gray-800">' + esc(u.name) + '</div>'
              + (u.email ? '<div class="text-xs text-gray-500">' + esc(u.email) + '</div>' : '') + '</div>';
          }).join('') : '<div class="px-3 py-2 text-sm text-gray-400">Aucun résultat</div>';
          list.classList.remove('hidden');
        }
        input.addEventListener('input', function () { hidden.value = ''; chosen.className = 'text-xs text-emerald-700 mt-1 hidden'; render(); });
        input.addEventListener('focus', render);
        list.addEventListener('mousedown', function (e) {
          var row = e.target.closest('[data-id]');
          if (!row) return;
          var u = users.find(function (x) { return x.id === row.getAttribute('data-id'); });
          if (!u) return;
          hidden.value = u.id;
          input.value = u.name + (u.email ? ' (' + u.email + ')' : '');
          chosen.textContent = 'Intérimaire sélectionné : ' + u.name;
          chosen.className = 'text-xs text-emerald-700 mt-1';
          chosen.classList.remove('hidden');
          list.classList.add('hidden');
        });
        document.addEventListener('click', function (e) { if (!e.target.closest('#delegateSearch, #delegateList')) list.classList.add('hidden'); });
        input.form.addEventListener('submit', function (e) {
          if (!hidden.value) { e.preventDefault(); input.focus(); render(); chosen.textContent = 'Choisissez un intérimaire dans la liste.'; chosen.classList.remove('hidden'); chosen.className = 'text-xs text-red-600 mt-1'; }
        });
      })();
      </script>
    </div>
    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px;">
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Du</label>
        <input type="date" name="start_date" required value="{{ now()->toDateString() }}" class="w-full border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
      </div>
      <div>
        <label class="block text-xs font-semibold text-gray-600 mb-1">Au</label>
        <input type="date" name="end_date" required class="w-full border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
      </div>
    </div>
    <div style="display:flex;justify-content:center;">
      <button type="submit" style="padding:16px 64px;font-size:1.1rem;min-width:320px;" class="rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white font-semibold">Désigner</button>
    </div>
  </form>
  @error('delegate_user_id')<p class="text-xs text-red-600 mt-2">{{ $message }}</p>@enderror
  @error('end_date')<p class="text-xs text-red-600 mt-2">{{ $message }}</p>@enderror
</div>
@endif
