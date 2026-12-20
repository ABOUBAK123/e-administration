{{-- Congés > Validation : plannings de congé dont l'utilisateur connecté est le valideur courant. --}}
@php
  $lpvMe = auth()->user();
  $lpvRows = ($lpvMe && \App\Models\PersonnelLeavePlan::tableReady())
    ? \App\Models\PersonnelLeavePlan::with('employee')->where('status', 'pending')->orderBy('planned_start_date')->get()
        ->filter(fn ($p) => $p->currentApproverId() === (string) $lpvMe->id || ($lpvMe->role === 'admin' && !$lpvMe->profile_id && $p->currentApproverId() === ''))
        ->values()
    : collect();
@endphp
@if(\App\Models\PersonnelLeavePlan::tableReady())
<div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5">
  <div class="flex items-center justify-between gap-3 mb-4">
    <div>
      <h3 class="text-lg font-bold text-gray-800">Planning de congé à valider</h3>
      <p class="text-sm text-gray-500">Dates prévisionnelles de congé annuel qui vous sont adressées.</p>
    </div>
    <span class="text-xs rounded-full bg-amber-50 text-amber-700 border border-amber-100 px-3 py-1">{{ $lpvRows->count() }} en attente</span>
  </div>
  <div class="overflow-x-auto">
    <table class="min-w-full text-sm">
      <thead>
        <tr class="text-left text-gray-500 border-b border-gray-100">
          <th class="py-3 pr-4">Matricule</th><th class="py-3 pr-4">Nom & prénoms</th><th class="py-3 pr-4">Période prévue</th>
          <th class="py-3 pr-4">Retour</th><th class="py-3 pr-4">Durée</th><th class="py-3 pr-4">Observation</th><th class="py-3">Action</th>
        </tr>
      </thead>
      <tbody>
        @forelse($lpvRows as $lp)
        <tr class="border-b border-gray-100 align-top">
          <td class="py-3 pr-4 text-gray-600">{{ $lp->employee?->employee_number ?: '-' }}</td>
          <td class="py-3 pr-4 text-gray-800 font-semibold">{{ $lp->employee?->full_name ?? 'Agent supprimé' }}</td>
          <td class="py-3 pr-4 text-gray-700">du {{ $lp->planned_start_date->format('d/m/Y') }} au {{ $lp->planned_end_date->format('d/m/Y') }}</td>
          <td class="py-3 pr-4 text-gray-600">{{ $lp->returnDate()->format('d/m/Y') }}</td>
          <td class="py-3 pr-4 text-gray-600">{{ rtrim(rtrim(number_format($lp->planned_days, 2, ',', ''), '0'), ',') }} j</td>
          <td class="py-3 pr-4 text-xs text-gray-500">{{ $lp->note ?: '-' }}</td>
          <td class="py-3">
            <div class="flex flex-wrap gap-2">
              @foreach(['approved' => 'Valider', 'rejected' => 'Refuser'] as $st => $lbl)
              <form method="POST" action="{{ route('admin.personnel.leave-plans.status', $lp) }}">
                @csrf @method('PATCH')
                <input type="hidden" name="status" value="{{ $st }}">
                <button type="submit" class="px-3 py-1.5 rounded-lg {{ $st === 'approved' ? 'bg-emerald-600 hover:bg-emerald-700' : 'bg-red-600 hover:bg-red-700' }} text-white text-xs font-semibold transition">{{ $lbl }}</button>
              </form>
              @endforeach
            </div>
          </td>
        </tr>
        @empty
        <tr><td colspan="7" class="py-6 text-center text-sm text-gray-400">Aucun planning de congé en attente de votre validation.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
</div>
@endif
