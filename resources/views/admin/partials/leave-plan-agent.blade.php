{{-- Espace agent > Planning de congé : date prévisionnelle de congé annuel, validée par la hiérarchie. --}}
@php
  $lpReady = \App\Models\PersonnelLeavePlan::tableReady();
  $lpPlans = $lpReady
    ? \App\Models\PersonnelLeavePlan::where('employee_id', $agentSpaceEmployee->id)->orderByDesc('planned_start_date')->get()
    : collect();
  $lpSvc = app(\App\Services\Personnel\LeavePlanService::class);
  $lpYears = $lpPlans->whereIn('status', ['pending', 'approved'])->pluck('plan_year')->push(now()->year)->unique()->sort()->values();
  $lpRemainingByYear = $lpYears->mapWithKeys(fn ($y) => [$y => $lpSvc->remainingDays($agentSpaceEmployee->id, (int) $y)]);
  $lpApprovers = \App\Models\User::whereIn('id', $lpPlans->map(fn ($p) => $p->currentApproverId())->filter()->unique()->all() ?: [''])->get()->keyBy('id');
  $lpLabels = ['pending' => ['En validation', '#b45309', '#fef3c7'], 'approved' => ['Validé', '#047857', '#d1fae5'], 'rejected' => ['Refusé', '#b91c1c', '#fee2e2'], 'cancelled' => ['Annulé', '#4b5563', '#e5e7eb']];
@endphp

<div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-6 mb-5">
  <h3 class="text-lg font-bold text-gray-800 mb-1"><i class="fas fa-calendar-days mr-2 text-blue-500"></i>Planning de congé</h3>
  <p class="text-sm text-gray-500 mb-4">Proposez vos dates prévisionnelles de congé annuel (vous pouvez les fractionner en plusieurs plannings jusqu'à 30 jours par an). Elle est validée par votre hiérarchie (même circuit que le congé annuel). Un mois avant la date prévue, vous recevrez un e-mail pour déposer votre demande de congé, puis une relance 2 jours plus tard si elle n'est pas faite.</p>

  @if(!$lpReady)
    <div class="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">Le module n'est pas encore activé (migration en attente).</div>
  @else
    <div class="rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-sm text-blue-800 mb-4">
      @foreach($lpRemainingByYear as $lpY => $lpRem)
        <div><strong>{{ $lpY }}</strong> : {{ rtrim(rtrim(number_format(30 - $lpRem, 2, ',', ''), '0'), ',') }} jour(s) planifié(s) sur 30 — reste <strong>{{ rtrim(rtrim(number_format($lpRem, 2, ',', ''), '0'), ',') }}</strong> jour(s){{ $lpRem > 0 ? ' : vous pouvez ajouter un nouveau planning.' : '.' }}</div>
      @endforeach
    </div>
    <form method="POST" action="{{ route('admin.personnel.leave-plans.store') }}" class="space-y-4">
      @csrf
      <input type="hidden" name="employee_id" value="{{ $agentSpaceEmployee->id }}">
      <input type="hidden" name="selected_employee" value="{{ $agentSpaceEmployee->id }}">
      <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:12px;">
        <div>
          <label class="block text-sm font-semibold text-gray-700 mb-1.5">Date de début prévue <span class="text-red-500">*</span></label>
          <input type="date" name="planned_start_date" id="lp-start" required min="{{ now()->toDateString() }}" value="{{ old('planned_start_date') }}" class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400">
        </div>
        <div>
          <label class="block text-sm font-semibold text-gray-700 mb-1.5">Nombre de jours <span class="text-red-500">*</span></label>
          <input type="number" name="planned_days" id="lp-days" required min="1" max="30" step="1" value="{{ old('planned_days') }}" class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400">
        </div>
        <div>
          <label class="block text-sm font-semibold text-gray-700 mb-1.5">Date de retour (automatique)</label>
          <input type="text" id="lp-return" readonly tabindex="-1" placeholder="Renseignez le départ et la durée" class="w-full border border-gray-200 bg-gray-50 rounded-xl px-4 py-2.5 text-sm font-semibold text-gray-700">
        </div>
      </div>      <div>
        <label class="block text-sm font-semibold text-gray-700 mb-1.5">Observation (facultatif)</label>
        <input type="text" name="note" maxlength="500" value="{{ old('note') }}" class="w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-blue-400">
      </div>
      @foreach(['planned_start_date', 'planned_days', 'employee_id'] as $lpField)
        @error($lpField)<p class="text-xs text-red-600">{{ $message }}</p>@enderror
      @endforeach
      <div style="text-align:center;">
        <button type="submit" class="px-6 py-2.5 rounded-xl bg-[#2453d6] text-white text-sm font-semibold hover:bg-blue-700 transition">Soumettre mon planning</button>
      </div>
    </form>
    <script>
      (function () {
        var s = document.getElementById('lp-start'), n = document.getElementById('lp-days'), r = document.getElementById('lp-return');
        function pad(x) { return (x < 10 ? '0' : '') + x; }
        function upd() {
          var days = parseInt(n.value, 10);
          if (!s.value || !days || days < 1) { r.value = ''; return; }
          var p = s.value.split('-'), d = new Date(Date.UTC(+p[0], +p[1] - 1, +p[2]));
          d.setUTCDate(d.getUTCDate() + days);              // lendemain du dernier jour de congé
          while (d.getUTCDay() === 0 || d.getUTCDay() === 6) { d.setUTCDate(d.getUTCDate() + 1); } // prochain jour ouvré
          r.value = pad(d.getUTCDate()) + '/' + pad(d.getUTCMonth() + 1) + '/' + d.getUTCFullYear();
        }
        s.addEventListener('change', upd); n.addEventListener('input', upd); upd();
      })();
    </script>
  @endif
</div>

<div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-6 mb-5">
  <h3 class="text-base font-bold text-gray-800 mb-3">Mes plannings</h3>
  <div class="overflow-x-auto">
    <table class="min-w-full text-sm">
      <thead>
        <tr class="text-left text-gray-500 border-b border-gray-100">
          <th class="py-2 pr-4">Année</th><th class="py-2 pr-4">Période prévue</th><th class="py-2 pr-4">Retour</th><th class="py-2 pr-4">Durée</th>
          <th class="py-2 pr-4">Statut</th><th class="py-2 pr-4">Suivi</th><th class="py-2">Action</th>
        </tr>
      </thead>
      <tbody>
        @forelse($lpPlans as $lp)
        @php [$lpTxt, $lpFg, $lpBg] = $lpLabels[$lp->status] ?? [$lp->status, '#374151', '#e5e7eb']; @endphp
        <tr class="border-b border-gray-100 align-top">
          <td class="py-3 pr-4 text-gray-700">{{ $lp->plan_year }}</td>
          <td class="py-3 pr-4 text-gray-800 font-semibold">du {{ $lp->planned_start_date->format('d/m/Y') }} au {{ $lp->planned_end_date->format('d/m/Y') }}</td>
          <td class="py-3 pr-4 text-gray-600">{{ $lp->returnDate()->format('d/m/Y') }}</td>
          <td class="py-3 pr-4 text-gray-600">{{ rtrim(rtrim(number_format($lp->planned_days, 2, ',', ''), '0'), ',') }} j</td>
          <td class="py-3 pr-4"><span style="background:{{ $lpBg }};color:{{ $lpFg }};padding:2px 10px;border-radius:999px;font-size:12px;font-weight:600;">{{ $lpTxt }}</span></td>
          <td class="py-3 pr-4 text-xs text-gray-600">
            @if($lp->status === 'pending')
              En attente de {{ $lpApprovers[$lp->currentApproverId()]->name ?? 'validation' }}
            @elseif($lp->status === 'approved')
              @if($lp->reminder_sent_at) Relance envoyée le {{ $lp->reminder_sent_at->format('d/m/Y') }}
              @elseif($lp->notice_sent_at) Invitation envoyée le {{ $lp->notice_sent_at->format('d/m/Y') }} : faites votre demande de congé
              @else Invitation à déposer la demande le {{ $lp->planned_start_date->copy()->subMonthNoOverflow()->format('d/m/Y') }}
              @endif
            @endif
            @if($lp->manager_comments)<div class="text-gray-500">« {{ $lp->manager_comments }} »</div>@endif
          </td>
          <td class="py-3">
            @if(in_array($lp->status, ['pending', 'approved'], true) && $lp->planned_start_date->gte(now()->startOfDay()))
            <form method="POST" action="{{ route('admin.personnel.leave-plans.cancel', $lp) }}" onsubmit="return confirm('Annuler ce planning de congé ?');">
              @csrf @method('DELETE')
              <input type="hidden" name="selected_employee" value="{{ $agentSpaceEmployee->id }}">
              <button type="submit" class="px-3 py-1.5 rounded-lg bg-red-600 text-white text-xs font-semibold hover:bg-red-700 transition">Annuler</button>
            </form>
            @endif
          </td>
        </tr>
        @empty
        <tr><td colspan="7" class="py-6 text-center text-sm text-gray-400">Aucun planning de congé.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
</div>
