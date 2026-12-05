@extends('layouts.app')
@section('title', $record ? 'Modifier le dossier' : 'Nouveau dossier')
@section('page-title', $record ? 'Modifier ' . $record->reference_number : 'Nouveau dossier État civil')
@section('page-subtitle', $record ? 'Mise à jour des informations du dossier' : 'Choisissez un type de dossier puis renseignez les informations')
@section('content')
@php
    $inputCls = 'w-full border border-gray-300 rounded-xl px-4 py-2.5 text-sm focus:ring-2 focus:ring-[#2453d6] outline-none bg-white';
    $labelCls = 'block text-xs font-semibold text-gray-700 mb-1';
    $fields = $type->fields_schema ?? [];
@endphp

@if($types->isEmpty())
<div class="bg-white rounded-2xl border border-gray-100 shadow-sm p-8 text-center text-sm text-gray-500">
    Aucun type de dossier actif n'est paramétré pour votre administration. Créez-en dans Administration &gt; Types État civil.
</div>
@else
<div class="max-w-3xl">
    @if($errors->any())
    <div class="mb-4 bg-red-50 border border-red-200 text-red-700 rounded-xl px-4 py-3 text-sm">
        <ul class="list-disc list-inside space-y-1">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    </div>
    @endif

    @unless($record)
    {{-- Changement de type : recharge le formulaire avec les champs du type choisi --}}
    <form method="GET" action="{{ route('civil-status.create') }}" class="mb-4 bg-white rounded-2xl border border-gray-100 shadow-sm p-4">
        <label class="{{ $labelCls }}">Type de dossier</label>
        <select name="type" onchange="this.form.submit()" class="{{ $inputCls }}">
            @foreach($types as $t)
            <option value="{{ $t->id }}" {{ $type && $type->id === $t->id ? 'selected' : '' }}>{{ $t->name }} ({{ $t->code }})</option>
            @endforeach
        </select>
    </form>
    @endunless

    <form method="POST" action="{{ $record ? route('civil-status.update', $record) : route('civil-status.store') }}"
          class="bg-white rounded-2xl border border-gray-100 shadow-sm p-6 space-y-4">
        @csrf
        @if($record) @method('PUT') @endif
        <input type="hidden" name="record_type_id" value="{{ $type->id }}">

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="md:col-span-2">
                <label class="{{ $labelCls }}">Nom du sujet * <span class="font-normal text-gray-400">(personne concernée par l'acte)</span></label>
                <input type="text" name="subject_name" required maxlength="255" value="{{ old('subject_name', $record?->subject_name) }}" class="{{ $inputCls }}">
            </div>
            <div class="md:col-span-2">
                <label class="{{ $labelCls }}">N° d'identification de l'usager <span class="font-normal text-gray-400">(permet de retrouver son acte déjà archivé lors d'une prochaine demande)</span></label>
                <input type="text" name="identification_number" maxlength="100" value="{{ old('identification_number', $record?->identification_number) }}" class="{{ $inputCls }}">
            </div>
            <div>
                <label class="{{ $labelCls }}">Date de l'événement</label>
                <input type="date" name="event_date" value="{{ old('event_date', $record?->event_date?->format('Y-m-d')) }}" class="{{ $inputCls }}">
            </div>
            <div>
                <label class="{{ $labelCls }}">Lieu de l'événement</label>
                <input type="text" name="event_place" maxlength="191" value="{{ old('event_place', $record?->event_place) }}" class="{{ $inputCls }}">
            </div>
            <div>
                <label class="{{ $labelCls }}">Déclarant</label>
                <input type="text" name="declarant_name" maxlength="191" value="{{ old('declarant_name', $record?->declarant_name) }}" class="{{ $inputCls }}">
            </div>
            <div>
                <label class="{{ $labelCls }}">Contact du déclarant</label>
                <input type="text" name="declarant_contact" maxlength="191" value="{{ old('declarant_contact', $record?->declarant_contact) }}" class="{{ $inputCls }}">
            </div>
        </div>

        @if(!empty($fields))
        <div class="border-t border-gray-100 pt-4">
            <h3 class="text-sm font-semibold text-gray-800 mb-3">Informations propres au type « {{ $type->name }} »</h3>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                @foreach($fields as $i => $field)
                @php
                    $key = $record ? ($fieldKeys[$i] ?? null) : (\Illuminate\Support\Str::slug((string) ($field['label'] ?? ''), '_') ?: 'champ_' . ($i + 1));
                    $current = old('data.' . $key, $record?->data[$key] ?? '');
                    $itype = $field['inputType'] ?? 'text';
                @endphp
                <div class="{{ $itype === 'textarea' ? 'md:col-span-2' : '' }}">
                    <label class="{{ $labelCls }}">{{ $field['label'] }}</label>
                    @if($itype === 'textarea')
                        <textarea name="data[{{ $key }}]" rows="3" class="{{ $inputCls }}">{{ $current }}</textarea>
                    @elseif($itype === 'list')
                        <select name="data[{{ $key }}]" class="{{ $inputCls }}">
                            <option value="">—</option>
                            @foreach(($field['options'] ?? []) as $opt)
                            <option value="{{ $opt }}" {{ (string) $current === (string) $opt ? 'selected' : '' }}>{{ $opt }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="{{ ['date' => 'date', 'number' => 'number', 'email' => 'email', 'phone' => 'tel'][$itype] ?? 'text' }}"
                               name="data[{{ $key }}]" value="{{ $current }}" class="{{ $inputCls }}" @if($itype === 'number') step="any" @endif>
                    @endif
                </div>
                @endforeach
            </div>
        </div>
        @endif

        <div>
            <label class="{{ $labelCls }}">Notes internes</label>
            <textarea name="notes" rows="3" maxlength="5000" class="{{ $inputCls }}">{{ old('notes', $record?->notes) }}</textarea>
        </div>

        <div class="flex items-center gap-3 pt-2">
            <button type="submit" class="px-5 py-2.5 bg-[#2453d6] text-white rounded-xl text-sm font-semibold hover:bg-[#1f47bb] transition">
                <i class="fas fa-save mr-1"></i> {{ $record ? 'Enregistrer' : 'Créer le dossier' }}
            </button>
            <a href="{{ $record ? route('civil-status.show', $record) : route('civil-status.index') }}"
               class="px-5 py-2.5 border border-gray-300 text-gray-700 rounded-xl text-sm font-semibold hover:bg-gray-50 transition">Annuler</a>
        </div>
        @unless($record)<p class="text-[11px] text-gray-400">Les pièces à fournir s'ajoutent depuis la fiche du dossier, après sa création.</p>@endunless
    </form>
</div>
@endif
@endsection
