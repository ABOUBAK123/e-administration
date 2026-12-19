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
      <select name="delegate_user_id" required class="w-full border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
        <option value="">— Choisir —</option>
        @foreach($_candidates as $c)
          <option value="{{ $c->id }}">{{ $c->name }}{{ $c->email ? ' ('.$c->email.')' : '' }}</option>
        @endforeach
      </select>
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
