@extends('layouts.app')
@section('title', 'Dossier ' . $record->reference_number)
@section('page-title', $record->reference_number)
@section('page-subtitle', $type->name . ' — ' . $record->subject_name)
@section('content')
@php
    $badge = [
        'draft' => '#6b7280', 'pending_documents' => '#d97706', 'under_review' => '#2563eb',
        'validated' => '#059669', 'generated' => '#0d9488', 'rejected' => '#dc2626', 'archived' => '#475569',
    ];
    $statuses = \App\Models\CivilStatusRecord::STATUSES;
    $inputCls = 'w-full border border-gray-300 rounded-xl px-3 py-2 text-sm focus:ring-2 focus:ring-[#2453d6] outline-none bg-white';
    $needsNote = ['rejected', 'pending_documents'];
@endphp

<div class="mb-4 flex flex-wrap items-center gap-3">
    <a href="{{ route('civil-status.index') }}" class="text-sm text-gray-500 hover:text-gray-700"><i class="fas fa-arrow-left mr-1"></i> Retour à la liste</a>
    <span class="inline-block text-xs font-semibold px-3 py-1 rounded-full text-white" style="background: {{ $badge[$record->status] ?? '#6b7280' }}">{{ $record->statusLabel() }}</span>
    <div class="ml-auto flex gap-2">
        @if($canManage && $editable)
        <a href="{{ route('civil-status.edit', $record) }}" class="px-4 py-2 border border-gray-300 text-gray-700 rounded-xl text-sm font-semibold hover:bg-gray-50 transition"><i class="fas fa-pen mr-1"></i> Modifier</a>
        @endif
        @if($canManage && $record->status === 'draft')
        <form method="POST" action="{{ route('civil-status.destroy', $record) }}" onsubmit="return confirm('Supprimer définitivement ce dossier ?')">
            @csrf @method('DELETE')
            <button type="submit" class="px-4 py-2 border border-red-200 text-red-600 rounded-xl text-sm font-semibold hover:bg-red-50 transition"><i class="fas fa-trash mr-1"></i> Supprimer</button>
        </form>
        @endif
    </div>
</div>

@if($errors->any())
<div class="mb-4 bg-red-50 border border-red-200 text-red-700 rounded-xl px-4 py-3 text-sm">{{ $errors->first() }}</div>
@endif

<div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
    <div class="xl:col-span-2 space-y-5">

        {{-- Informations --}}
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-gray-800 mb-3">Informations du dossier</h3>
            <dl class="grid grid-cols-1 md:grid-cols-2 gap-x-6 gap-y-3 text-sm">
                <div><dt class="text-xs text-gray-500">Sujet</dt><dd class="font-medium text-gray-800">{{ $record->subject_name }}</dd></div>
                <div><dt class="text-xs text-gray-500">N° d'identification</dt><dd class="text-gray-800">{{ $record->identification_number ?: '—' }}</dd></div>
                <div><dt class="text-xs text-gray-500">Type</dt><dd class="text-gray-800">{{ $type->name }} ({{ $type->code }})</dd></div>
                <div><dt class="text-xs text-gray-500">Date de l'événement</dt><dd class="text-gray-800">{{ $record->event_date?->format('d/m/Y') ?? '—' }}</dd></div>
                <div><dt class="text-xs text-gray-500">Lieu de l'événement</dt><dd class="text-gray-800">{{ $record->event_place ?: '—' }}</dd></div>
                <div><dt class="text-xs text-gray-500">Déclarant</dt><dd class="text-gray-800">{{ $record->declarant_name ?: '—' }}</dd></div>
                <div><dt class="text-xs text-gray-500">Contact du déclarant</dt><dd class="text-gray-800">{{ $record->declarant_contact ?: '—' }}</dd></div>
                @foreach(($type->fields_schema ?? []) as $i => $field)
                    @php $val = $record->data[$fieldKeys[$i] ?? ''] ?? null; @endphp
                    <div><dt class="text-xs text-gray-500">{{ $field['label'] }}</dt>
                        <dd class="text-gray-800">
                            @if($val !== null && ($field['inputType'] ?? '') === 'date') {{ \Illuminate\Support\Carbon::parse($val)->format('d/m/Y') }}
                            @else {{ $val ?? '—' }} @endif
                        </dd></div>
                @endforeach
                <div><dt class="text-xs text-gray-500">Créé par</dt><dd class="text-gray-800">{{ $record->creator?->name ?? '—' }} · {{ $record->created_at?->format('d/m/Y H:i') }}</dd></div>
                @if($record->validated_at)
                <div><dt class="text-xs text-gray-500">Validé par</dt><dd class="text-gray-800">{{ $record->validator?->name ?? '—' }} · {{ $record->validated_at->format('d/m/Y H:i') }}</dd></div>
                @endif
            </dl>
            @if($record->notes)
            <div class="mt-4 pt-3 border-t border-gray-100"><p class="text-xs text-gray-500 mb-1">Notes internes</p><p class="text-sm text-gray-700 whitespace-pre-line">{{ $record->notes }}</p></div>
            @endif
        </section>

        {{-- Pièces --}}
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-gray-800 mb-3">Pièces du dossier</h3>

            @if($required->isNotEmpty())
            <ul class="mb-4 space-y-1">
                @foreach($required as $req)
                <li class="text-sm flex items-center gap-2">
                    @if($req['done'])<i class="fas fa-check-circle text-emerald-500"></i>@else<i class="far fa-circle text-gray-300"></i>@endif
                    <span class="{{ $req['done'] ? 'text-gray-700' : 'text-gray-500' }}">{{ $req['label'] }}</span>
                    @unless($req['done'])<span class="text-[11px] text-amber-600">(à fournir)</span>@endunless
                </li>
                @endforeach
            </ul>
            @endif

            @if($record->documents->isEmpty())
            <p class="text-xs text-gray-400">Aucune pièce ajoutée.</p>
            @else
            <div class="divide-y divide-gray-100 border border-gray-100 rounded-xl">
                @foreach($record->documents as $doc)
                <div class="flex items-center gap-3 px-4 py-2.5 text-sm">
                    <i class="fas fa-paperclip text-gray-400"></i>
                    <div class="flex-1 min-w-0">
                        <p class="font-medium text-gray-800 truncate">{{ $doc->label }}</p>
                        <p class="text-xs text-gray-500 truncate">{{ $doc->category }} · {{ $doc->original_name }} · {{ number_format(($doc->size ?? 0) / 1024, 0, ',', ' ') }} Ko</p>
                    </div>
                    <a href="{{ route('civil-status.documents.download', [$record, $doc]) }}" class="text-xs px-3 py-1.5 rounded-lg bg-gray-100 text-gray-700 hover:bg-gray-200 transition">Télécharger</a>
                    @if($canManage && $editable)
                    <form method="POST" action="{{ route('civil-status.documents.destroy', [$record, $doc]) }}" onsubmit="return confirm('Supprimer cette pièce ?')">
                        @csrf @method('DELETE')
                        <button type="submit" class="text-xs px-3 py-1.5 rounded-lg bg-red-100 text-red-700 hover:bg-red-200 transition">Supprimer</button>
                    </form>
                    @endif
                </div>
                @endforeach
            </div>
            @endif

            @if($canManage && $editable)
            <form method="POST" action="{{ route('civil-status.documents.store', $record) }}" enctype="multipart/form-data" class="mt-4 grid grid-cols-1 md:grid-cols-[1fr_1fr_auto] gap-2 items-end">
                @csrf
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Catégorie</label>
                    <select name="category" class="{{ $inputCls }}">
                        @foreach($required as $req)<option value="{{ $req['label'] }}">{{ $req['label'] }}</option>@endforeach
                        <option value="Autre">Autre pièce</option>
                    </select>
                </div>
                <div>
                    <label class="block text-xs font-semibold text-gray-700 mb-1">Fichier (PDF, image, Word — 10 Mo max)</label>
                    <input type="file" name="document" required accept=".pdf,.jpg,.jpeg,.png,.doc,.docx" class="{{ $inputCls }}">
                </div>
                <button type="submit" class="px-4 py-2.5 bg-[#2453d6] text-white rounded-xl text-sm font-semibold hover:bg-[#1f47bb] transition">Ajouter</button>
            </form>
            @endif
        </section>
    </div>

    <div class="space-y-5">
        {{-- Actions de statut --}}
        @if(!empty($transitions))
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-gray-800 mb-3">Faire avancer le dossier</h3>
            <form method="POST" action="{{ route('civil-status.status', $record) }}" class="space-y-3">
                @csrf
                <select name="to_status" id="cs-to-status" class="{{ $inputCls }}" onchange="document.getElementById('cs-note-hint').classList.toggle('hidden', !{{ json_encode($needsNote) }}.includes(this.value))">
                    @foreach($transitions as $to)<option value="{{ $to }}">{{ $statuses[$to] ?? $to }}</option>@endforeach
                </select>
                <textarea name="note" rows="2" maxlength="1000" placeholder="Note / motif" class="{{ $inputCls }}"></textarea>
                <p id="cs-note-hint" class="text-[11px] text-amber-600 {{ in_array($transitions[0], $needsNote, true) ? '' : 'hidden' }}">Un motif est obligatoire pour ce statut.</p>
                <button type="submit" class="w-full px-4 py-2.5 bg-[#2453d6] text-white rounded-xl text-sm font-semibold hover:bg-[#1f47bb] transition">Appliquer</button>
            </form>
            <p class="text-[11px] text-gray-400 mt-2">Passer en « En vérification » exige que toutes les pièces à fournir soient présentes.</p>
        </section>
        @endif

        {{-- Acte déjà archivé pour ce numéro d'identification --}}
        @if($archivedAct)
        <section class="bg-white rounded-2xl border border-emerald-200 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-emerald-700 mb-2"><i class="fas fa-box-archive mr-1"></i> Acte déjà archivé</h3>
            <p class="text-xs text-gray-600 mb-3">Un acte signé existe pour le n° d'identification <strong>{{ $record->identification_number }}</strong> (dossier {{ $archivedAct->reference_number }}, archivé le {{ $archivedAct->archived_at?->format('d/m/Y') }}). Inutile de le régénérer.</p>
            @if($canManage && $record->status === 'validated')
            <form method="POST" action="{{ route('civil-status.reuse-archived', $record) }}" class="space-y-2" onsubmit="this.querySelector('button').disabled = true;">
                @csrf
                <select name="signer_id" required class="{{ $inputCls }}">
                    <option value="">— Signataire —</option>
                    @foreach($signers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
                </select>
                <button type="submit" class="w-full px-4 py-2.5 bg-emerald-600 text-white rounded-xl text-sm font-semibold hover:bg-emerald-700 transition"><i class="fas fa-signature mr-1"></i> Envoyer l'acte archivé en signature</button>
            </form>
            @elseif($canManage)
            <p class="text-[11px] text-gray-500">L'envoi en signature sera possible lorsque le dossier sera « Validé ».</p>
            @endif
        </section>
        @endif

        {{-- Génération de l'acte --}}
        @if($record->status === 'validated' && $canManage)
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-gray-800 mb-2">Acte</h3>
            @if($type->autoTemplate)
            <p class="text-xs text-gray-500 mb-3">Génère l'acte à partir du template « {{ $type->autoTemplate->name }} » avec les informations du dossier.</p>
            <form method="POST" action="{{ route('civil-status.generate', $record) }}" onsubmit="this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Génération en cours…';">
                @csrf
                <button type="submit" class="w-full px-4 py-2.5 bg-emerald-600 text-white rounded-xl text-sm font-semibold hover:bg-emerald-700 transition"><i class="fas fa-file-signature mr-1"></i> Générer l'acte</button>
            </form>
            @else
            <p class="text-xs text-amber-600">Aucun template n'est lié à ce type de dossier. Liez-en un dans Administration &gt; Types État civil.</p>
            @endif
        </section>
        @elseif($record->generatedDocument)
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-gray-800 mb-2">Acte généré</h3>
            <p class="text-xs text-gray-600 mb-3 break-words">{{ $record->generatedDocument->title }}</p>
            <a href="{{ route('documents.download', $record->generatedDocument) }}" class="inline-block px-4 py-2 border border-gray-300 text-gray-700 rounded-xl text-sm font-semibold hover:bg-gray-50 transition"><i class="fas fa-download mr-1"></i> Télécharger l'acte</a>
            <a href="{{ route('documents.index') }}" class="inline-block ml-2 text-sm text-[#2453d6] hover:underline">Voir dans Mes documents</a>

            @if($record->status === 'archived' && $record->archived_at)
            <p class="mt-3 text-xs text-emerald-700"><i class="fas fa-box-archive mr-1"></i> Acte signé et archivé automatiquement le {{ $record->archived_at->format('d/m/Y à H:i') }}. Il sera proposé à la prochaine demande du même usager.</p>
            @elseif($signingInProgress)
            <p class="mt-3 text-xs text-amber-600"><i class="fas fa-hourglass-half mr-1"></i> Signature en cours. L'acte sera archivé automatiquement une fois signé.</p>
            @elseif($canManage && $record->status === 'generated')
            <form method="POST" action="{{ route('civil-status.send-signature', $record) }}" class="mt-3 space-y-2" onsubmit="this.querySelector('button').disabled = true;">
                @csrf
                <select name="signer_id" required class="{{ $inputCls }}">
                    <option value="">— Signataire —</option>
                    @foreach($signers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
                </select>
                <button type="submit" class="w-full px-4 py-2.5 bg-emerald-600 text-white rounded-xl text-sm font-semibold hover:bg-emerald-700 transition"><i class="fas fa-signature mr-1"></i> Envoyer en signature</button>
                <p class="text-[11px] text-gray-400">Une fois signé, l'acte est archivé automatiquement et pourra être renvoyé en signature à la prochaine demande.</p>
            </form>
            @endif
        </section>
        @endif

        {{-- Historique --}}
        <section class="bg-white rounded-2xl border border-gray-100 shadow-sm p-5">
            <h3 class="text-sm font-semibold text-gray-800 mb-3">Historique</h3>
            <ol class="space-y-3">
                @foreach($record->statusHistory as $h)
                <li class="text-sm border-l-2 pl-3" style="border-color: {{ $badge[$h->to_status] ?? '#9ca3af' }}">
                    <p class="font-medium text-gray-800">
                        @if($h->from_status){{ $statuses[$h->from_status] ?? $h->from_status }} → @endif{{ $statuses[$h->to_status] ?? $h->to_status }}
                    </p>
                    <p class="text-xs text-gray-500">{{ $h->created_at?->format('d/m/Y H:i') }}@if($h->changed_by && isset($userNames[$h->changed_by])) · {{ $userNames[$h->changed_by] }}@endif</p>
                    @if($h->note)<p class="text-xs text-gray-600 mt-0.5">{{ $h->note }}</p>@endif
                </li>
                @endforeach
            </ol>
        </section>
    </div>
</div>
@endsection
