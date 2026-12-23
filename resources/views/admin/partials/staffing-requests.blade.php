@php
  use App\Http\Controllers\Admin\PersonnelStaffingRequestController as SrCtl;
  use App\Models\PersonnelStaffingRequest as SrModel;

  $srUser = auth()->user();
  $srCanRequest = SrCtl::canRequest($srUser);
  $srCanReview = SrCtl::canReview($srUser);
  $srReady = SrModel::tableReady();
  $srStatusFilter = (string) request('sr_status', '');
  $srRows = $srReady ? SrCtl::listFor($srUser, $srStatusFilter) : collect();
  $srJobs = $srReady && $srCanRequest ? SrCtl::jobSuggestions($srUser) : [];
  $srPending = $srRows->where('status', 'pending')->count();
  $srPlaces = $srRows->whereIn('status', ['pending', 'accepted'])->sum('requested_count');
  $srStatusClass = [
    'pending' => 'bg-amber-100 text-amber-800',
    'accepted' => 'bg-blue-100 text-blue-700',
    'fulfilled' => 'bg-emerald-100 text-emerald-700',
    'rejected' => 'bg-red-100 text-red-700',
    'cancelled' => 'bg-gray-100 text-gray-600',
  ];
  $srPriorityClass = ['urgent' => 'bg-red-100 text-red-700', 'high' => 'bg-orange-100 text-orange-700', 'normal' => 'bg-gray-100 text-gray-700', 'low' => 'bg-slate-100 text-slate-500'];
  $srInput = 'w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm bg-white';
@endphp

@if(!$srReady)
<div class="rounded-xl bg-amber-50 border border-amber-100 px-4 py-5 text-sm text-amber-800 mb-5">
  Le module « Demande de personnel » n'est pas encore activé : lancez <code>php artisan migrate</code> sur le serveur.
</div>
@else
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;" class="mb-5">
  <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5">
    <div class="text-xs uppercase tracking-wide text-amber-700">Demandes en attente</div>
    <div class="text-2xl font-black text-gray-800 mt-1">{{ $srPending }}</div>
  </div>
  <div class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5">
    <div class="text-xs uppercase tracking-wide text-indigo-700">Places demandées (en cours)</div>
    <div class="text-2xl font-black text-gray-800 mt-1">{{ $srPlaces }}</div>
  </div>
</div>

@if($srCanRequest)
<section class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5">
  <h3 class="text-lg font-bold text-gray-800">Nouvelle demande de personnel</h3>
  <p class="text-sm text-gray-500 mb-4">Exprimez votre besoin en profils : l'emploi recherché et le nombre de places disponibles.</p>
  <form method="POST" action="{{ route('admin.personnel.staffing-requests.store') }}" class="space-y-3">
    @csrf
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;">
      <div>
        <label class="block text-sm font-semibold text-gray-700 mb-1">Emploi / profil recherché</label>
        @if(count($srJobs))
        @php $srOldJob = old('job_title'); $srOther = $srOldJob !== null && $srOldJob !== '' && !in_array($srOldJob, $srJobs, true); @endphp
        <select id="srJobSelect" class="{{ $srInput }}" onchange="var o=document.getElementById('srJobOther'); if(this.value==='__other__'){o.style.display='block';o.required=true;o.disabled=false;o.focus();this.name='';}else{o.style.display='none';o.required=false;o.disabled=true;this.name='job_title';}" name="{{ $srOther ? '' : 'job_title' }}" required>
          <option value="">— Choisir un emploi —</option>
          @foreach($srJobs as $job)
          <option value="{{ $job }}" @selected($srOldJob === $job)>{{ $job }}</option>
          @endforeach
          <option value="__other__" @selected($srOther)>Autre (saisir un emploi)…</option>
        </select>
        <input type="text" id="srJobOther" name="job_title" maxlength="191" placeholder="Intitulé de l'emploi" value="{{ $srOther ? $srOldJob : '' }}" class="{{ $srInput }} mt-2" style="display:{{ $srOther ? 'block' : 'none' }};" {{ $srOther ? '' : 'disabled' }}>
        @else
        <input type="text" name="job_title" value="{{ old('job_title') }}" required maxlength="191" placeholder="Ex. Administrateur des services financiers" class="{{ $srInput }}">
        <p class="text-xs text-gray-400 mt-1">Aucun emploi enregistré pour votre administration : saisie libre.</p>
        @endif
      </div>
      <div>
        <label class="block text-sm font-semibold text-gray-700 mb-1">Nombre de places</label>
        <input type="number" name="requested_count" min="1" max="999" value="{{ old('requested_count', 1) }}" required class="{{ $srInput }}">
      </div>
      <div>
        <label class="block text-sm font-semibold text-gray-700 mb-1">Priorité</label>
        <select name="priority" class="{{ $srInput }}">
          @foreach(SrModel::PRIORITIES as $v => $l)
          <option value="{{ $v }}" @selected(old('priority', 'normal') === $v)>{{ $l }}</option>
          @endforeach
        </select>
      </div>
      <div>
        <label class="block text-sm font-semibold text-gray-700 mb-1">Date souhaitée de prise de poste</label>
        <input type="date" name="desired_date" min="{{ now()->toDateString() }}" value="{{ old('desired_date') }}" class="{{ $srInput }}">
      </div>
    </div>
    <div>
      <label class="block text-sm font-semibold text-gray-700 mb-1">Justification</label>
      <textarea name="justification" rows="3" maxlength="2000" placeholder="Pourquoi ce besoin ? (départs à la retraite, nouveaux projets, charge de travail…)" class="{{ $srInput }}">{{ old('justification') }}</textarea>
    </div>
    <button type="submit" class="px-6 py-2.5 bg-[#2453d6] text-white rounded-xl text-sm font-semibold hover:bg-blue-700 transition">
      <i class="fas fa-paper-plane mr-1"></i> Envoyer la demande
    </button>
  </form>
</section>
@endif

<section class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 mb-5">
  <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
    <div>
      <h3 class="text-lg font-bold text-gray-800">{{ $srCanReview ? 'Demandes de personnel reçues' : 'Mes demandes de personnel' }}</h3>
      <p class="text-sm text-gray-500">{{ $srCanReview ? 'Demandes des directions de votre périmètre.' : 'Suivi de vos demandes auprès des RH.' }}</p>
    </div>
    <form method="GET" action="{{ route('admin.index') }}" class="flex items-center gap-2">
      <input type="hidden" name="tab" value="personnel">
      <input type="hidden" name="personnel_tab" value="career">
      <input type="hidden" name="career_subtab" value="staffing">
      <select name="sr_status" onchange="this.form.submit()" class="border border-gray-300 rounded-xl px-3 py-2 text-sm bg-white">
        <option value="">Tous les statuts</option>
        @foreach(SrModel::STATUSES as $v => $l)
        <option value="{{ $v }}" @selected($srStatusFilter === $v)>{{ $l }}</option>
        @endforeach
      </select>
    </form>
  </div>
  <div class="overflow-x-auto">
    <table class="min-w-full text-sm">
      <thead>
        <tr class="text-left text-gray-500 border-b border-gray-100">
          <th class="py-3 pr-4">Date</th>
          <th class="py-3 pr-4">Direction</th>
          <th class="py-3 pr-4">Emploi</th>
          <th class="py-3 pr-4">Places</th>
          <th class="py-3 pr-4">Priorité</th>
          <th class="py-3 pr-4">Souhaité pour</th>
          <th class="py-3 pr-4">Justification</th>
          <th class="py-3 pr-4">Statut</th>
          <th class="py-3">Action</th>
        </tr>
      </thead>
      <tbody>
        @forelse($srRows as $r)
        <tr class="border-b border-gray-100 align-top">
          <td class="py-3 pr-4 text-gray-600 whitespace-nowrap">{{ optional($r->created_at)->format('d/m/Y') }}</td>
          <td class="py-3 pr-4 text-gray-800">
            <div class="font-semibold">{{ $r->direction_label ?: '-' }}</div>
            <div class="text-xs text-gray-500">{{ $r->requester?->name ?? '' }}</div>
          </td>
          <td class="py-3 pr-4 text-gray-800 font-semibold">{{ $r->job_title }}</td>
          <td class="py-3 pr-4 text-gray-800 font-bold">{{ $r->requested_count }}</td>
          <td class="py-3 pr-4"><span class="px-2 py-1 rounded-full text-xs font-semibold {{ $srPriorityClass[$r->priority] ?? '' }}">{{ SrModel::PRIORITIES[$r->priority] ?? $r->priority }}</span></td>
          <td class="py-3 pr-4 text-gray-600 whitespace-nowrap">{{ $r->desired_date?->format('d/m/Y') ?? '-' }}</td>
          <td class="py-3 pr-4 text-gray-600" style="max-width:260px;">
            {{ $r->justification ?: '-' }}
            @if($r->hr_comments)
            <div class="text-xs text-indigo-700 mt-1">RH : {{ $r->hr_comments }}</div>
            @endif
          </td>
          <td class="py-3 pr-4"><span class="px-2 py-1 rounded-full text-xs font-semibold {{ $srStatusClass[$r->status] ?? '' }}">{{ SrModel::STATUSES[$r->status] ?? $r->status }}</span></td>
          <td class="py-3">
            <div class="flex flex-wrap items-center gap-2">
              @if($srCanReview && in_array($r->status, ['pending', 'accepted'], true))
                @if($r->status === 'pending')
                <form method="POST" action="{{ route('admin.personnel.staffing-requests.status', $r) }}">@csrf @method('PATCH')
                  <input type="hidden" name="status" value="accepted">
                  <button class="px-3 py-1.5 rounded-lg bg-blue-600 text-white text-xs font-semibold hover:bg-blue-700">Prendre en compte</button>
                </form>
                @endif
                <form method="POST" action="{{ route('admin.personnel.staffing-requests.status', $r) }}">@csrf @method('PATCH')
                  <input type="hidden" name="status" value="fulfilled">
                  <button class="px-3 py-1.5 rounded-lg bg-emerald-600 text-white text-xs font-semibold hover:bg-emerald-700">Satisfaite</button>
                </form>
                <form method="POST" action="{{ route('admin.personnel.staffing-requests.status', $r) }}" onsubmit="var c=prompt('Motif du rejet (facultatif) :'); if(c===null){return false;} this.querySelector('[name=comment]').value=c;">@csrf @method('PATCH')
                  <input type="hidden" name="status" value="rejected">
                  <input type="hidden" name="comment" value="">
                  <button class="px-3 py-1.5 rounded-lg bg-red-600 text-white text-xs font-semibold hover:bg-red-700">Rejeter</button>
                </form>
              @endif
              @if($r->status === 'pending' && ((string) $r->requested_by_user_id === (string) $srUser->id || $srCanReview))
              <form method="POST" action="{{ route('admin.personnel.staffing-requests.cancel', $r) }}" onsubmit="return confirm('Annuler cette demande ?');">@csrf @method('DELETE')
                <button class="px-3 py-1.5 rounded-lg border border-gray-300 text-gray-700 text-xs font-semibold hover:bg-gray-50">Annuler</button>
              </form>
              @endif
            </div>
          </td>
        </tr>
        @empty
        <tr><td colspan="9" class="py-8 text-center text-sm text-gray-400">Aucune demande de personnel.</td></tr>
        @endforelse
      </tbody>
    </table>
  </div>
</section>
@endif
