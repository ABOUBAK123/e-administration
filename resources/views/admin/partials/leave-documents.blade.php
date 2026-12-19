{{-- Documents RH d'un conge valide : titre de conge / decision de conge. Variables : $lr, $canRegenerate (bool) --}}
@php
  $docMeta = is_array($lr->metadata) ? $lr->metadata : [];
  $docTypes = \App\Services\Personnel\PersonnelLeaveDocumentService::TYPES;
@endphp
@if(app(\App\Services\Personnel\PersonnelLeaveDocumentService::class)->isFinalized($lr))
<div class="mt-2 flex flex-wrap items-center gap-2">
  @foreach($docTypes as $docType => $docInfo)
    @if(!empty($docMeta['generated_documents'][$docType]['employee_document_id']))
      <a href="{{ route('admin.personnel.leave-documents.download', [$lr, $docType]) }}"
         class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-emerald-700 text-[11px] font-semibold hover:bg-emerald-100">
        <i class="fas fa-download"></i> {{ $docInfo['label'] }}
      </a>
    @elseif(!empty($docMeta['document_errors'][$docType]))
      <span class="text-[11px] text-amber-600" title="{{ $docMeta['document_errors'][$docType] }}"><i class="fas fa-triangle-exclamation"></i> {{ $docInfo['label'] }} : {{ \Illuminate\Support\Str::limit($docMeta['document_errors'][$docType], 60) }}</span>
    @endif
    @if(!empty($canRegenerate))
      <form method="POST" action="{{ route('admin.personnel.leave-documents.regenerate', [$lr, $docType]) }}" class="inline">
        @csrf
        <button type="submit" class="text-[11px] text-gray-500 hover:text-[#2453d6] underline">
          {{ !empty($docMeta['generated_documents'][$docType]) ? 'Régénérer' : 'Générer' }} {{ strtolower($docInfo['label']) }}
        </button>
      </form>
    @endif
  @endforeach
</div>
@endif
