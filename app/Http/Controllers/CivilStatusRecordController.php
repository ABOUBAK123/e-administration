<?php

namespace App\Http\Controllers;

use App\Models\AdministrationProfile;
use App\Models\AppSetting;
use App\Models\CivilStatusRecord;
use App\Models\CivilStatusRecordDocument;
use App\Models\CivilStatusRecordStatusHistory;
use App\Models\CivilStatusRecordType;
use App\Models\IssuingAdministration;
use App\Models\RecipientAdministration;
use App\Models\UserDirectionAssignment;
use App\Models\Document;
use App\Models\SignatureRequest;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowExecution;
use App\Models\WorkflowStep;
use App\Services\CivilStatusArchiveService;
use App\Services\NotificationService;
use App\Http\Controllers\SharedTemplateController;
use App\Models\DocumentTemplate;
use App\Services\ClamAvScanner;
use App\Services\Templates\TemplateGenerationCoreService;
use App\Traits\GuardsPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Dossiers d'état civil : base documentaire interne d'une administration
 * (création selon un type paramétré, pièces jointes, workflow de statuts avec historique).
 */
class CivilStatusRecordController extends Controller
{
    use GuardsPermissions;

    /** Transitions de statut autorisées. */
    private const TRANSITIONS = [
        'draft'             => ['pending_documents', 'under_review', 'archived'],
        'pending_documents' => ['under_review', 'rejected', 'archived'],
        'under_review'      => ['validated', 'pending_documents', 'rejected'],
        'validated'         => ['archived'],
        'generated'         => ['archived'],
        'rejected'          => ['draft', 'archived'],
        'archived'          => [],
    ];

    /** Statuts dans lesquels le dossier (données et pièces) peut encore être modifié. */
    private const EDITABLE = ['draft', 'pending_documents', 'rejected'];

    // ── Périmètre ────────────────────────────────────────────────────────────

    /** Administration de l'utilisateur ; null = accès global (super admin). */
    private function scope(): ?array
    {
        $user = auth()->user();
        $profile = $user->profile_id ? AdministrationProfile::find($user->profile_id) : null;
        $profileName = $profile ? preg_replace('/\s+/', ' ', strtoupper(trim(str_replace(['_', '-'], ' ', (string) $profile->name)))) : '';

        if ($profileName === 'SUPER ADMIN' || ($user->role === 'admin' && !$user->profile_id)) {
            return null;
        }

        $assignment = UserDirectionAssignment::where('user_id', $user->id)->first();
        if ($assignment && $assignment->direction_scope_id) {
            return ['type' => $assignment->direction_scope_type === 'recipient' ? 'recipient' : 'emitter', 'id' => (string) $assignment->direction_scope_id];
        }
        if ($profile && $profile->administration_id) {
            return ['type' => ($profile->effective_administration_type ?? 'emitter') === 'recipient' ? 'recipient' : 'emitter', 'id' => (string) $profile->administration_id];
        }

        abort(403, 'Aucune administration associée à votre compte.');
    }

    /** Entité sous tutelle de l'utilisateur (null = aucune : il voit toute son administration). */
    private function userSubEntityId(?array $scope): ?string
    {
        if (!$scope) {
            return null;
        }
        $code = UserDirectionAssignment::where('user_id', auth()->id())->value('sub_entity_code');
        if (!$code) {
            return null;
        }

        return \App\Models\SubEntity::where('scope_type', $scope['type'])->where('scope_id', $scope['id'])
            ->whereRaw('UPPER(code) = ?', [strtoupper(trim((string) $code))])->value('id');
    }

    private function scopedRecords()
    {
        $query = CivilStatusRecord::query();
        if ($scope = $this->scope()) {
            $query->where('administration_type', $scope['type'])->where('administration_id', $scope['id']);
            if ($entity = $this->userSubEntityId($scope)) {
                $query->where(fn ($q) => $q->whereNull('sub_entity_id')->orWhere('sub_entity_id', $entity));
            }
        }

        return $query;
    }

    private function scopedTypes(bool $onlyActive = true)
    {
        $query = CivilStatusRecordType::query()->orderBy('name');
        if ($onlyActive) {
            $query->where('is_active', true);
        }
        if ($scope = $this->scope()) {
            $query->where('administration_type', $scope['type'])->where('administration_id', $scope['id']);
            if ($entity = $this->userSubEntityId($scope)) {
                $query->where(fn ($q) => $q->whereNull('sub_entity_id')->orWhere('sub_entity_id', $entity));
            }
        }

        return $query;
    }

    private function guardView(): void
    {
        abort_unless($this->canPermission('civil-status.view') || $this->canPermission('civil-status.manage'), 403, 'Accès refusé.');
    }

    private function guardManage(): void
    {
        $this->guardPermission('civil-status.manage');
    }

    private function findInScope(CivilStatusRecord $record): CivilStatusRecord
    {
        $scope = $this->scope();
        abort_if($scope && ($record->administration_type !== $scope['type'] || (string) $record->administration_id !== $scope['id']), 403);
        $entity = $this->userSubEntityId($scope);
        abort_if($entity && $record->sub_entity_id && (string) $record->sub_entity_id !== $entity, 403);

        return $record;
    }

    // ── Champs dynamiques du type ───────────────────────────────────────────

    /** Clé de stockage d'un champ du schéma (slug du libellé, dédoublonnée). */
    private function fieldKeys(CivilStatusRecordType $type): array
    {
        $keys = [];
        foreach (($type->fields_schema ?? []) as $i => $field) {
            $base = Str::slug((string) ($field['label'] ?? ''), '_') ?: 'champ_' . ($i + 1);
            $key = $base;
            while (in_array($key, $keys, true)) {
                $key = $base . '_' . ($i + 1);
            }
            $keys[$i] = $key;
        }

        return $keys;
    }

    private function dataRules(CivilStatusRecordType $type): array
    {
        $rules = [];
        foreach ($this->fieldKeys($type) as $i => $key) {
            $field = $type->fields_schema[$i];
            $rules['data.' . $key] = match ($field['inputType'] ?? 'text') {
                'date'     => ['nullable', 'date'],
                'number'   => ['nullable', 'numeric'],
                'phone'    => ['nullable', 'string', 'max:30'],
                'email'    => ['nullable', 'email', 'max:191'],
                'textarea' => ['nullable', 'string', 'max:5000'],
                'list'     => ['nullable', 'string', Rule::in($field['options'] ?? [])],
                default    => ['nullable', 'string', 'max:255'],
            };
        }

        return $rules;
    }

    private function cleanData(CivilStatusRecordType $type, array $input): array
    {
        $data = [];
        foreach ($this->fieldKeys($type) as $key) {
            $value = $input[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $data[$key] = trim($value);
            }
        }

        return $data;
    }

    private function nextReference(CivilStatusRecordType $type): string
    {
        return DB::transaction(function () use ($type) {
            $year = now()->year;
            $admin = $type->administration_type === 'recipient'
                ? RecipientAdministration::find($type->administration_id)
                : IssuingAdministration::find($type->administration_id);
            $adminCode = strtoupper((string) ($admin?->code ?: 'ADM'));

            $key = 'cs_counter_' . $type->administration_id . '_' . $year;
            $setting = AppSetting::lockForUpdate()->where('key', $key)->first();
            if ($setting) {
                $seq = (int) $setting->value + 1;
                $setting->update(['value' => (string) $seq]);
            } else {
                $seq = 1;
                AppSetting::create(['key' => $key, 'value' => '1', 'description' => 'Compteur dossiers état civil ' . $adminCode . ' ' . $year]);
            }

            return sprintf('%s-EC-%s-%d-%05d', $adminCode, strtoupper($type->code), $year, $seq);
        });
    }

    private function addHistory(CivilStatusRecord $record, ?string $from, string $to, ?string $note = null): void
    {
        CivilStatusRecordStatusHistory::create([
            'record_id'   => $record->id,
            'from_status' => $from,
            'to_status'   => $to,
            'changed_by'  => auth()->id(),
            'note'        => $note,
            'created_at'  => now(),
        ]);
    }

    // ── Pages ───────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $this->guardView();

        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $typeId = (string) $request->query('type', '');

        $query = $this->scopedRecords()->with(['recordType', 'assignedUser'])->latest();
        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
            $query->where(fn ($q) => $q->where('reference_number', 'like', $like)->orWhere('subject_name', 'like', $like)->orWhere('declarant_name', 'like', $like)->orWhere('identification_number', 'like', $like));
        }
        if (array_key_exists($status, CivilStatusRecord::STATUSES)) {
            $query->where('status', $status);
        }
        if ($typeId !== '') {
            $query->where('record_type_id', $typeId);
        }

        $counts = $this->scopedRecords()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return view('civil-status.index', [
            'records'  => $query->paginate(20)->withQueryString(),
            'types'    => $this->scopedTypes(false)->get(['id', 'name']),
            'counts'   => $counts,
            'search'   => $search,
            'status'   => $status,
            'typeId'   => $typeId,
            'canManage' => $this->canPermission('civil-status.manage'),
        ]);
    }

    public function create(Request $request)
    {
        $this->guardManage();
        $types = $this->scopedTypes()->get();

        return view('civil-status.form', [
            'record' => null,
            'types'  => $types,
            'type'   => $types->firstWhere('id', (string) $request->query('type')) ?? $types->first(),
            'fieldKeys' => [],
        ]);
    }

    public function store(Request $request)
    {
        $this->guardManage();

        $type = $this->scopedTypes()->whereKey((string) $request->input('record_type_id'))->first();
        if (!$type) {
            return back()->withInput()->withErrors(['record_type_id' => 'Type de dossier invalide ou inactif.']);
        }

        $validated = $request->validate($this->baseRules() + $this->dataRules($type));

        $record = CivilStatusRecord::create([
            'record_type_id'      => $type->id,
            'administration_type' => $type->administration_type,
            'administration_id'   => $type->administration_id,
            'sub_entity_id'       => $type->sub_entity_id,
            'reference_number'    => $this->nextReference($type),
            'subject_name'        => $validated['subject_name'],
            'identification_number' => CivilStatusRecord::normalizeIdentification($validated['identification_number'] ?? null),
            'event_date'          => $validated['event_date'] ?? null,
            'event_place'         => $validated['event_place'] ?? null,
            'declarant_name'      => $validated['declarant_name'] ?? null,
            'declarant_contact'   => $validated['declarant_contact'] ?? null,
            'notes'               => $validated['notes'] ?? null,
            'data'                => $this->cleanData($type, $validated['data'] ?? []),
            'status'              => 'draft',
            'created_by'          => auth()->id(),
            'assigned_to'         => auth()->id(),
        ]);
        $this->addHistory($record, null, 'draft', 'Création du dossier');

        return redirect()->route('civil-status.show', $record)->with('success', 'Dossier ' . $record->reference_number . ' créé.');
    }

    public function show(CivilStatusRecord $record)
    {
        $this->guardView();
        $this->findInScope($record);
        $record->load(['recordType', 'documents.uploader', 'statusHistory', 'creator', 'assignedUser', 'validator', 'subEntity']);

        $type = $record->recordType;
        $fieldKeys = $this->fieldKeys($type);
        $required = collect($type->required_documents ?? [])->map(fn ($label) => [
            'label' => (string) $label,
            'done'  => $record->documents->contains('category', (string) $label),
        ]);
        $users = \App\Models\User::whereIn('id', $record->statusHistory->pluck('changed_by')->filter()->unique())->pluck('name', 'id');

        return view('civil-status.show', [
            'record'      => $record,
            'type'        => $type,
            'fieldKeys'   => $fieldKeys,
            'required'    => $required,
            'transitions' => $this->canPermission('civil-status.manage') ? self::TRANSITIONS[$record->status] ?? [] : [],
            'editable'    => in_array($record->status, self::EDITABLE, true),
            'canManage'   => $this->canPermission('civil-status.manage'),
            'userNames'   => $users,
            'signers'     => $this->signerCandidates($record),
            'archivedAct' => in_array($record->status, ['archived', 'generated'], true) ? null : CivilStatusArchiveService::findArchivedAct($record),
            'signingInProgress' => $record->signature_execution_id && WorkflowExecution::where('id', $record->signature_execution_id)->where('status', 'in_progress')->exists(),
        ]);
    }

    public function edit(CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);
        abort_unless(in_array($record->status, self::EDITABLE, true), 403, 'Ce dossier n\'est plus modifiable.');

        return view('civil-status.form', [
            'record' => $record,
            'types'  => collect([$record->recordType]),
            'type'   => $record->recordType,
            'fieldKeys' => $this->fieldKeys($record->recordType),
        ]);
    }

    public function update(Request $request, CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);
        abort_unless(in_array($record->status, self::EDITABLE, true), 403, 'Ce dossier n\'est plus modifiable.');

        $type = $record->recordType;
        $validated = $request->validate($this->baseRules() + $this->dataRules($type));

        $record->update([
            'subject_name'      => $validated['subject_name'],
            'identification_number' => CivilStatusRecord::normalizeIdentification($validated['identification_number'] ?? null),
            'event_date'        => $validated['event_date'] ?? null,
            'event_place'       => $validated['event_place'] ?? null,
            'declarant_name'    => $validated['declarant_name'] ?? null,
            'declarant_contact' => $validated['declarant_contact'] ?? null,
            'notes'             => $validated['notes'] ?? null,
            'data'              => $this->cleanData($type, $validated['data'] ?? []),
        ]);

        return redirect()->route('civil-status.show', $record)->with('success', 'Dossier mis à jour.');
    }

    public function destroy(CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);
        abort_unless($record->status === 'draft', 403, 'Seul un dossier en brouillon peut être supprimé (sinon archivez-le).');

        foreach ($record->documents as $document) {
            Storage::disk($document->disk ?: 'local')->delete($document->path);
        }
        $record->delete();

        return redirect()->route('civil-status.index')->with('success', 'Dossier supprimé.');
    }

    // ── Statuts ─────────────────────────────────────────────────────────────

    public function changeStatus(Request $request, CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);

        $data = $request->validate([
            'to_status' => ['required', Rule::in(array_keys(CivilStatusRecord::STATUSES))],
            'note'      => ['nullable', 'string', 'max:1000'],
        ]);
        $to = $data['to_status'];
        $note = trim((string) ($data['note'] ?? ''));

        if (!in_array($to, self::TRANSITIONS[$record->status] ?? [], true)) {
            return back()->with('error', 'Changement de statut non autorisé depuis « ' . $record->statusLabel() . ' ».');
        }
        if (in_array($to, ['rejected', 'pending_documents'], true) && $note === '') {
            return back()->with('error', 'Indiquez un motif pour ce changement de statut.');
        }
        if ($to === 'under_review') {
            $missing = collect($record->recordType->required_documents ?? [])
                ->filter(fn ($label) => !$record->documents()->where('category', (string) $label)->exists())
                ->values();
            if ($missing->isNotEmpty()) {
                return back()->with('error', 'Pièces manquantes : ' . $missing->implode(', ') . '.');
            }
        }

        $from = $record->status;
        $update = ['status' => $to];
        if ($to === 'validated') {
            $update += ['validated_by' => auth()->id(), 'validated_at' => now()];
        }
        $record->update($update);
        $this->addHistory($record, $from, $to, $note !== '' ? $note : null);

        return back()->with('success', 'Statut mis à jour : ' . $record->statusLabel() . '.');
    }

    // ── Génération de l'acte ────────────────────────────────────────────────

    /**
     * Valeurs proposées au template : champs standards du dossier + champs propres au type.
     * Les clés sont les « slugs » des variables (ex. [sujet], [date_evenement], [nom_du_pere]).
     */
    public function templateValues(CivilStatusRecord $record): array
    {
        $core = app(TemplateGenerationCoreService::class);
        $type = $record->recordType;
        $iso = fn ($d) => $d?->format('Y-m-d') ?? '';

        $values = [
            'reference'         => $record->reference_number,
            'numero_dossier'    => $record->reference_number,
            'type_dossier'      => $type->name,
            'sujet'             => $record->subject_name,
            'nom_du_sujet'      => $record->subject_name,
            'numero_identification' => (string) $record->identification_number,
            'n_identification'  => (string) $record->identification_number,
            'date_evenement'    => $iso($record->event_date),
            'date_de_l_evenement' => $iso($record->event_date),
            'lieu_evenement'    => (string) $record->event_place,
            'lieu_de_l_evenement' => (string) $record->event_place,
            'declarant'         => (string) $record->declarant_name,
            'nom_du_declarant'  => (string) $record->declarant_name,
            'contact_declarant' => (string) $record->declarant_contact,
            'contact_du_declarant' => (string) $record->declarant_contact,
            'notes'             => (string) $record->notes,
        ];

        foreach (($type->fields_schema ?? []) as $i => $field) {
            $key = $this->fieldKeys($type)[$i] ?? null;
            $value = (string) ($record->data[$key] ?? '');
            foreach (array_filter([$key, $core->slugify((string) ($field['label'] ?? ''))]) as $alias) {
                $values[$alias] = $value;
            }
        }

        return $values;
    }

    public function generateAct(CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);

        if ($record->status !== 'validated') {
            return back()->with('error', 'L\'acte ne peut être généré que pour un dossier validé.');
        }
        $template = $record->recordType->auto_template_id
            ? DocumentTemplate::query()->with('variables')->find($record->recordType->auto_template_id)
            : null;
        if (!$template) {
            return back()->with('error', 'Aucun template n\'est lié à ce type de dossier (Administration > Types État civil).');
        }

        $request = Request::create('/', 'POST', ['values' => $this->templateValues($record), 'output_format' => 'pdf'], [], [], ['HTTP_ACCEPT' => 'application/json']);

        try {
            $response = app(SharedTemplateController::class)->generate($request, $template);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->with('error', 'Génération impossible : ' . collect($e->errors())->flatten()->first());
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return back()->with('error', $e->getStatusCode() === 403
                ? 'Ce template n\'est pas partagé avec vous : demandez à votre administrateur de vous le partager (Administration > Templates).'
                : 'Génération impossible : ' . $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', 'Échec de la génération de l\'acte : ' . $e->getMessage());
        }

        $payload = method_exists($response, 'getData') ? (array) $response->getData(true) : [];
        $documentId = $payload['document_id'] ?? null;
        if (!$documentId) {
            return back()->with('error', 'Échec de la génération de l\'acte.');
        }

        $from = $record->status;
        $record->update(['status' => 'generated', 'generated_document_id' => $documentId]);
        $this->addHistory($record, $from, 'generated', 'Acte généré : ' . ($payload['document_number'] ?? $payload['title'] ?? ''));

        return back()->with('success', 'Acte généré et enregistré dans Mes Documents' . (!empty($payload['warning']) ? ' (' . $payload['warning'] . ')' : '.'));
    }

    // ── Signature et archivage automatique ──────────────────────────────────

    /** Utilisateurs de l'administration du dossier pouvant recevoir l'acte à signer. */
    private function signerCandidates(CivilStatusRecord $record)
    {
        $ids = UserDirectionAssignment::where('direction_scope_type', $record->administration_type)
            ->where('direction_scope_id', $record->administration_id)
            ->pluck('user_id');

        return User::whereIn('id', $ids)->orderBy('name')->get(['id', 'name']);
    }

    /** Lance un circuit de signature (un signataire) pour l'acte du dossier. */
    private function startSignature(CivilStatusRecord $record, Document $document, string $signerId): WorkflowExecution
    {
        $label = 'Acte ' . $record->reference_number;

        $workflow = Workflow::create([
            'id'          => (string) Str::uuid(),
            'name'        => $label . ' — signature',
            'description' => 'Signature de l\'acte du dossier d\'état civil ' . $record->reference_number . '.',
            'status'      => 'active',
            'created_by'  => (string) auth()->id(),
            'docs_to_sign' => [(string) $document->id],
        ]);
        WorkflowStep::create([
            'id'                 => (string) Str::uuid(),
            'workflow_id'        => (string) $workflow->id,
            'order'              => 1,
            'name'               => 'Signature de l\'acte',
            'type'               => 'sign',
            'assignee_id'        => $signerId,
            'description'        => 'Signature de l\'acte d\'état civil',
            'requires_signature' => true,
        ]);

        $zone = ['page' => 1, 'x' => 60, 'y' => 82, 'width' => 34, 'height' => 12, 'label' => 'Signé par'];

        $execution = WorkflowExecution::create([
            'id'           => (string) Str::uuid(),
            'workflow_id'  => (string) $workflow->id,
            'document_id'  => (string) $document->id,
            'current_step' => 1,
            'status'       => 'in_progress',
            'step_data'    => [
                'doc_zones'              => [(string) $document->id => $zone],
                'workflow_type'          => CivilStatusArchiveService::WORKFLOW_TYPE,
                'civil_status_record_id' => (string) $record->id,
            ],
            'started_at'   => now(),
        ]);

        SignatureRequest::create([
            'id'           => (string) Str::uuid(),
            'document_id'  => (string) $document->id,
            'requested_by' => (string) auth()->id(),
            'requested_to' => $signerId,
            'message'      => 'Workflow: ' . $workflow->name . ' — Étape 1: Signature de l\'acte',
            'status'       => 'pending',
            'zone_page'    => $zone['page'],
            'zone_x'       => $zone['x'],
            'zone_y'       => $zone['y'],
            'zone_width'   => $zone['width'],
            'zone_height'  => $zone['height'],
            'zone_label'   => $zone['label'],
        ]);

        NotificationService::notify(
            recipientId: $signerId,
            type: 'workflow',
            title: 'Acte à signer',
            message: 'L\'acte du dossier ' . $record->reference_number . ' (' . $record->subject_name . ') vous est transmis pour signature.',
            actionUrl: route('signatures.index'),
            workflowId: (string) $workflow->id,
            executionId: (string) $execution->id
        );

        $record->update(['signature_execution_id' => $execution->id]);

        return $execution;
    }

    private function validatedSigner(Request $request, CivilStatusRecord $record): string
    {
        $data = $request->validate(['signer_id' => ['required', 'string']]);
        abort_unless($this->signerCandidates($record)->contains('id', $data['signer_id']), 422, 'Signataire invalide : choisissez un utilisateur de l\'administration du dossier.');

        return $data['signer_id'];
    }

    private function signingInProgress(CivilStatusRecord $record): bool
    {
        return $record->signature_execution_id
            && WorkflowExecution::where('id', $record->signature_execution_id)->where('status', 'in_progress')->exists();
    }

    /** Envoie l'acte généré du dossier au signataire choisi. */
    public function sendToSignature(Request $request, CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);
        $signerId = $this->validatedSigner($request, $record);

        $document = $record->status === 'generated' ? $record->generatedDocument : null;
        if (!$document) {
            return back()->with('error', 'Aucun acte généré à signer pour ce dossier.');
        }
        if ($this->signingInProgress($record)) {
            return back()->with('error', 'Un circuit de signature est déjà en cours pour cet acte.');
        }

        $this->startSignature($record, $document, $signerId);
        $this->addHistory($record, 'generated', 'generated', 'Acte envoyé en signature à ' . User::find($signerId)?->name . '. Il sera archivé automatiquement une fois signé.');

        return back()->with('success', 'Acte envoyé en signature. Il sera archivé automatiquement une fois signé.');
    }

    /** Réutilise l'acte déjà signé et archivé du même usager : copie envoyée directement en signature. */
    public function reuseArchived(Request $request, CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);
        $signerId = $this->validatedSigner($request, $record);

        if ($record->status !== 'validated') {
            return back()->with('error', 'Le dossier doit être validé avant d\'envoyer l\'acte archivé en signature.');
        }
        $archived = CivilStatusArchiveService::findArchivedAct($record);
        $original = $archived?->archivedDocument;
        if (!$archived || !$original) {
            return back()->with('error', 'Aucun acte archivé trouvé pour ce numéro d\'identification.');
        }

        DB::transaction(function () use ($record, $archived, $original, $signerId) {
            $copy = $original->replicate(['qr_token', 'signed_file_path', 'signed_at']);
            $copy->id = (string) Str::uuid();
            $copy->status = 'draft';
            $copy->owner_id = (string) auth()->id();
            $copy->created_by = (string) auth()->id();
            $copy->final_file_path = $original->file_path;
            $copy->save();

            $record->update(['status' => 'generated', 'generated_document_id' => $copy->id, 'source_record_id' => $archived->id]);
            $this->startSignature($record, $copy, $signerId);
            $this->addHistory($record, 'validated', 'generated', 'Acte archivé du dossier ' . $archived->reference_number . ' réutilisé et envoyé en signature à ' . User::find($signerId)?->name . '.');
        });

        return back()->with('success', 'L\'acte archivé a été envoyé en signature, sans régénération.');
    }

    // ── Pièces jointes ──────────────────────────────────────────────────────

    public function uploadDocument(Request $request, CivilStatusRecord $record)
    {
        $this->guardManage();
        $this->findInScope($record);
        abort_unless(in_array($record->status, self::EDITABLE, true), 403, 'Ce dossier n\'est plus modifiable.');

        $data = $request->validate([
            'category' => ['required', 'string', 'max:100'],
            'label'    => ['nullable', 'string', 'max:191'],
            'document' => ['required', 'file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,doc,docx'],
        ]);

        $file = $request->file('document');
        ClamAvScanner::scan($file, 'etat-civil');
        $stored = Str::uuid() . '_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $file->getClientOriginalName());
        $path = $file->storeAs('civil-status-records/' . $record->id, $stored, 'local');

        $record->documents()->create([
            'category'      => $data['category'],
            'label'         => trim((string) ($data['label'] ?? '')) ?: $data['category'],
            'disk'          => 'local',
            'path'          => $path,
            'original_name' => $file->getClientOriginalName(),
            'mime_type'     => $file->getClientMimeType(),
            'size'          => $file->getSize(),
            'uploaded_by'   => auth()->id(),
        ]);

        return back()->with('success', 'Pièce ajoutée.');
    }

    public function downloadDocument(CivilStatusRecord $record, CivilStatusRecordDocument $document)
    {
        $this->guardView();
        $this->findInScope($record);
        abort_if((string) $document->record_id !== (string) $record->id, 404);

        $disk = Storage::disk($document->disk ?: 'local');
        abort_unless($disk->exists($document->path), 404);

        return $disk->download($document->path, $document->original_name);
    }

    public function destroyDocument(CivilStatusRecord $record, CivilStatusRecordDocument $document)
    {
        $this->guardManage();
        $this->findInScope($record);
        abort_if((string) $document->record_id !== (string) $record->id, 404);
        abort_unless(in_array($record->status, self::EDITABLE, true), 403, 'Ce dossier n\'est plus modifiable.');

        Storage::disk($document->disk ?: 'local')->delete($document->path);
        $document->delete();

        return back()->with('success', 'Pièce supprimée.');
    }

    private function baseRules(): array
    {
        return [
            'record_type_id'    => ['nullable', 'string'],
            'subject_name'      => ['required', 'string', 'max:255'],
            'identification_number' => ['nullable', 'string', 'max:100'],
            'event_date'        => ['nullable', 'date'],
            'event_place'       => ['nullable', 'string', 'max:191'],
            'declarant_name'    => ['nullable', 'string', 'max:191'],
            'declarant_contact' => ['nullable', 'string', 'max:191'],
            'notes'             => ['nullable', 'string', 'max:5000'],
            'data'              => ['nullable', 'array'],
        ];
    }
}
