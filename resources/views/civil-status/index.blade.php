@extends('layouts.app')
@section('title', 'Dossiers État civil')
@section('page-title', 'Dossiers État civil')
@section('page-subtitle', 'Base documentaire des dossiers : naissance, mariage, décès…')
@section('content')
@php
    $badge = [
        'draft' => '#6b7280', 'pending_documents' => '#d97706', 'under_review' => '#2563eb',
        'validated' => '#059669', 'generated' => '#0d9488', 'rejected' => '#dc2626', 'archived' => '#475569',
    ];
@endphp

<div class="flex flex-wrap items-center gap-3 mb-4">
    <form method="GET" action="{{ route('civil-status.index') }}" class="flex flex-wrap gap-2 flex-1">
        <div class="relative flex-1 min-w-[220px] max-w-md">
            <i class="fas fa-search absolute left-3 top-1/2 -translate-y-1/2 text-gray-400 text-sm"></i>
            <input type="text" name="q" value="{{ $search }}" placeholder="Référence, nom du sujet ou déclarant…"
                class="w-full border border-gray-300 rounded-xl pl-9 pr-4 py-2.5 text-sm focus:outline-none focus:ring-2 focus:ring-[#2453d6] bg-white">
        </div>
        <select name="type" onchange="this.form.submit()" class="border border-gray-300 rounded-xl px-3 py-2.5 text-sm bg-white">
            <option value="">Tous les types</option>
            @foreach($types as $t)
            <option value="{{ $t->id }}" {{ $typeId === (string) $t->id ? 'selected' : '' }}>{{ $t->name }}</option>
            @endforeach
        </select>
        @if($status !== '')<input type="hidden" name="status" value="{{ $status }}">@endif
        <button type="submit" class="px-4 py-2.5 bg-[#2453d6] text-white rounded-xl text-sm font-semibold hover:bg-[#1f47bb] transition">Chercher</button>
    </form>
    @if($canManage)
    <a href="{{ route('civil-status.create') }}" class="px-4 py-2.5 bg-[#2453d6] text-white rounded-xl text-sm font-semibold hover:bg-[#1f47bb] transition">
        <i class="fas fa-plus mr-1"></i> Nouveau dossier
    </a>
    @endif
</div>

<div class="flex flex-wrap gap-2 mb-5">
    <a href="{{ route('civil-status.index', array_merge(request()->only('q', 'type'), ['status' => ''])) }}"
       class="px-3 py-2 rounded-xl text-xs font-semibold border transition {{ $status === '' ? 'bg-[#2453d6] text-white border-[#2453d6]' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50' }}">
        Tous ({{ $counts->sum() }})
    </a>
    @foreach(\App\Models\CivilStatusRecord::STATUSES as $key => $label)
    <a href="{{ route('civil-status.index', array_merge(request()->only('q', 'type'), ['status' => $key])) }}"
       class="px-3 py-2 rounded-xl text-xs font-semibold border transition {{ $status === $key ? 'bg-[#2453d6] text-white border-[#2453d6]' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50' }}">
        {{ $label }} ({{ $counts[$key] ?? 0 }})
    </a>
    @endforeach
</div>

@if($errors->any())
<div class="mb-4 bg-red-50 border border-red-200 text-red-700 rounded-xl px-4 py-3 text-sm">{{ $errors->first() }}</div>
@endif

@if($records->isEmpty())
<div class="flex flex-col items-center justify-center py-20 text-center">
    <div class="w-20 h-20 rounded-full bg-gray-100 flex items-center justify-center mb-5">
        <i class="fas fa-folder-open text-4xl text-gray-300"></i>
    </div>
    <h3 class="text-lg font-semibold text-gray-700 mb-1">Aucun dossier</h3>
    <p class="text-sm text-gray-400 max-w-sm">
        @if($canManage) Créez un premier dossier avec « Nouveau dossier ». Les types sont paramétrés dans Administration &gt; Types État civil.
        @else Aucun dossier ne correspond à votre recherche. @endif
    </p>
</div>
@else
<div class="bg-white rounded-2xl border border-gray-100 shadow-sm overflow-auto">
    <table class="w-full text-sm">
        <thead>
            <tr class="text-left text-xs text-gray-500 border-b border-gray-100">
                <th class="px-4 py-3 font-semibold">Référence</th>
                <th class="px-4 py-3 font-semibold">Type</th>
                <th class="px-4 py-3 font-semibold">Sujet</th>
                <th class="px-4 py-3 font-semibold">Date de l'événement</th>
                <th class="px-4 py-3 font-semibold">Statut</th>
                <th class="px-4 py-3 font-semibold">Créé le</th>
            </tr>
        </thead>
        <tbody>
        @foreach($records as $r)
            <tr class="border-b border-gray-50 hover:bg-gray-50 cursor-pointer" onclick="window.location='{{ route('civil-status.show', $r) }}'">
                <td class="px-4 py-3 font-mono text-xs text-gray-700">
                    <a href="{{ route('civil-status.show', $r) }}" class="hover:underline">{{ $r->reference_number }}</a>
                </td>
                <td class="px-4 py-3 text-gray-700">{{ $r->recordType?->name }}</td>
                <td class="px-4 py-3 font-medium text-gray-800">{{ $r->subject_name }}</td>
                <td class="px-4 py-3 text-gray-600">{{ $r->event_date?->format('d/m/Y') ?? '—' }}</td>
                <td class="px-4 py-3">
                    <span class="inline-block text-[11px] font-semibold px-2 py-0.5 rounded-full text-white" style="background: {{ $badge[$r->status] ?? '#6b7280' }}">{{ $r->statusLabel() }}</span>
                </td>
                <td class="px-4 py-3 text-gray-500 text-xs">{{ $r->created_at?->format('d/m/Y') }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
<div class="mt-4">{{ $records->links() }}</div>
@endif
@endsection
