<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\DocumentVersion;
use App\Models\DocumentUserPreference;
use App\Models\ActRequestSubmission;
use App\Models\Courrier;
use App\Models\Notification;
use App\Models\RecipientAdministration;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use App\Models\AppSetting;
use App\Models\AdministrationProfile;
use App\Models\AdministrationSmtpSetting;
use App\Services\ClamAvScanner;
use App\Services\NotificationService;
use App\Services\OnlyOfficeServer;
use App\Services\OnlyOfficeServerResolver;
use App\Services\StorageUsageService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use App\Traits\GuardsPermissions;
use Illuminate\Support\Str;
use setasign\Fpdi\Tcpdf\Fpdi;

class DocumentController extends Controller
{
    use GuardsPermissions;

    private function isCourrierDepartTagged(Document $document): bool
    {
        $haystack = mb_strtolower(
            trim((string) ($document->title ?? '')) . ' ' . trim((string) ($document->description ?? '')),
            'UTF-8'
        );

        if ($haystack === '') {
            return false;
        }

        return str_contains($haystack, 'courrier depart')
            || str_contains($haystack, 'courrier-départ')
            || str_contains($haystack, '[courrier_depart]')
            || str_contains($haystack, '#courrier_depart');
    }

    private function currentUserCourrierScope(): ?array
    {
        $user = Auth::user();
        $adminId = (string) ($user?->profile?->administration_id ?? '');
        if ($adminId === '') {
            return null;
        }

        $subEntityCode = strtoupper(trim((string) (UserDirectionAssignment::query()
            ->where('user_id', (string) Auth::id())
            ->value('sub_entity_code') ?? '')));

        if ($subEntityCode === '') {
            return null;
        }

        return [
            'administration_id' => $adminId,
            'sub_entity_code' => $subEntityCode,
        ];
    }

    private function nextCourrierDepartNumber(string $administrationId, string $subEntityCode): string
    {
        $year = (int) date('Y');

        $count = Courrier::query()
            ->where('type', 'depart')
            ->where('administration_id', $administrationId)
            ->whereRaw('UPPER(sub_entity_code) = ?', [strtoupper(trim($subEntityCode))])
            ->whereYear('created_at', $year)
            ->count();

        $seq = str_pad((string) ($count + 1), 5, '0', STR_PAD_LEFT);
        return 'D-' . strtoupper(trim($subEntityCode)) . '-' . $seq . '-' . $year;
    }

    private function upsertSystemCourrierDepartFromDocument(Document $document, string $recipientAdministrationId): ?Courrier
    {
        if (!$this->isCourrierDepartTagged($document)) {
            return null;
        }

        if (!in_array((string) $document->status, ['signed', 'sent'], true)) {
            return null;
        }

        $scope = $this->currentUserCourrierScope();
        if (!$scope) {
            return null;
        }

        $adminId = (string) $scope['administration_id'];
        $subEntityCode = (string) $scope['sub_entity_code'];

        $existing = Courrier::query()
            ->where('type', 'depart')
            ->where('source_document_id', $document->id)
            ->first();

        $filePath = ltrim(str_replace('/storage/', '', (string) ($document->final_file_path ?: $document->file_path ?: '')), '/');
        $piecesJointes = $filePath !== '' ? [$filePath] : null;

        if ($existing) {
            $existing->update([
                'destinataire_administration_id' => $recipientAdministrationId,
                'destinataire' => (string) (RecipientAdministration::query()->whereKey($recipientAdministrationId)->value('name') ?? ''),
                'objet' => (string) ($document->title ?? 'Courrier départ'),
                'pieces_jointes' => $piecesJointes,
            ]);

            return $existing;
        }

        $numero = $this->nextCourrierDepartNumber($adminId, $subEntityCode);

        return Courrier::create([
            'id' => (string) Str::uuid(),
            'numero' => $numero,
            'type' => 'depart',
            'objet' => (string) ($document->title ?? 'Courrier départ'),
            'expediteur' => (string) (Auth::user()?->name ?? ''),
            'destinataire' => (string) (RecipientAdministration::query()->whereKey($recipientAdministrationId)->value('name') ?? ''),
            'urgence' => 'normale',
            'date_emission' => now()->toDateString(),
            'statut' => 'en_attente',
            'enregistre_par' => (string) Auth::id(),
            'administration_id' => $adminId,
            'emetteur_administration_id' => $adminId,
            'destinataire_administration_id' => $recipientAdministrationId,
            'source_document_id' => (string) $document->id,
            'is_system_generated' => true,
            'sub_entity_code' => $subEntityCode,
            'pieces_jointes' => $piecesJointes,
        ]);
    }

    public function index(Request $request)
    {
        $this->guardPermission('documents.view');
        $user = Auth::user();
        $userId = (string) ($user?->id ?? '');
        $userEmail = (string) ($user?->email ?? '');

        $subEntityCodes = UserDirectionAssignment::query()
            ->where('user_id', $userId)
            ->whereNotNull('sub_entity_code')
            ->pluck('sub_entity_code')
            ->map(fn ($code) => strtoupper(trim((string) $code)))
            ->filter()
            ->values();

        $profile = $user?->profile;
        $recipientAdminIds = collect();
        if ($profile && $profile->administration_type === 'recipient' && $profile->administration_id) {
            $recipientAdminIds = collect([$profile->administration_id]);
        } else {
            $adminCode = strtoupper(trim((string) ($profile?->administration?->code ?? '')));
            if ($adminCode !== '') {
                $recipientAdminIds = RecipientAdministration::query()
                    ->whereRaw('UPPER(code) = ?', [$adminCode])
                    ->pluck('id');
            }
        }

        // Documents recus via un partage vers une administration (modes admin / recipient_administration),
        // visibles dans l'onglet Reception : ils apparaissent aussi dans Mes documents.
        $shareModes = ['internal', 'admin', 'recipient_administration'];

        $sharedDocumentIds = DocumentShare::query()
            ->whereIn('mode', $shareModes)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                  ->orWhere('expires_at', '>', now());
            })
            ->where(function ($q) use ($userId, $userEmail, $subEntityCodes, $recipientAdminIds) {
                $q->where('recipient_name', 'user:' . $userId);

                if ($userEmail !== '') {
                    $q->orWhere('recipient_email', $userEmail);
                }

                foreach ($subEntityCodes as $code) {
                    $q->orWhere('recipient_name', 'sub_entity:' . $code);
                }

                if ($recipientAdminIds->isNotEmpty()) {
                    $q->orWhereIn('recipient_administration_id', $recipientAdminIds);
                }
            })
            ->pluck('document_id')
            ->unique()
            ->values();

        $documents = Document::query()
            ->where('owner_id', $userId)
            ->orWhere('created_by', $userId)
            ->orWhereIn('id', $sharedDocumentIds)
            ->latest()
            ->get();

        $courrierScope = $this->currentUserCourrierScope();
        $nextCourrierDepart = $courrierScope
            ? $this->nextCourrierDepartNumber((string) $courrierScope['administration_id'], (string) $courrierScope['sub_entity_code'])
            : null;

        $documentAccessPermissions = [];
        foreach ($documents as $document) {
            if ($this->userCanManageDocument($document, $userId)) {
                $documentAccessPermissions[(string) $document->id] = 'modification';
            }
        }

        if ($sharedDocumentIds->isNotEmpty()) {
            $shareRows = DocumentShare::query()
                ->whereIn('document_id', $sharedDocumentIds)
                ->where(function ($q) {
                    $q->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now());
                })
                ->where(function ($q) use ($userId, $userEmail, $subEntityCodes, $recipientAdminIds) {
                    $q->where('recipient_name', 'user:' . $userId);

                    if ($userEmail !== '') {
                        $q->orWhere('recipient_email', $userEmail);
                    }

                    foreach ($subEntityCodes as $code) {
                        $q->orWhere('recipient_name', 'sub_entity:' . $code);
                    }

                    if ($recipientAdminIds->isNotEmpty()) {
                        $q->orWhereIn('recipient_administration_id', $recipientAdminIds);
                    }
                })
                ->get(['document_id', 'permission']);

            foreach ($shareRows->groupBy('document_id') as $documentId => $rows) {
                $documentAccessPermissions[(string) $documentId] = $this->strongestSharePermission($rows->pluck('permission'));
            }
        }

        // Préférences (favoris + étiquettes) de l'utilisateur connecté
        $preferences = DocumentUserPreference::where('user_id', Auth::id())
            ->get()
            ->keyBy('document_id');

        // Nombre de partages par document
        $sharesCount = DocumentShare::whereIn('document_id', $documents->pluck('id'))
            ->selectRaw('document_id, count(*) as cnt')
            ->groupBy('document_id')
            ->pluck('cnt', 'document_id');

        // Documents déjà paraphés par l'utilisateur connecté (un seul paraphe autorisé par personne)
        $paraphedDocumentIds = DocumentVersion::query()
            ->whereIn('document_id', $documents->pluck('id'))
            ->where('creator_id', $userId)
            ->where('change_log', 'like', 'Paraphe ajouté%')
            ->pluck('document_id')
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->values();

        // Administrations destinataires actives pour le modal de partage
        $recipientAdministrations = RecipientAdministration::where('is_active', true)->get();

        $currentAdminId = Auth::user()?->profile?->administration_id;

        $internalUsersQuery = User::query()
            ->where('status', 'active')
            ->where('id', '!=', Auth::id())
            ->with(['directionAssignments' => function ($q) {
                $q->select('id', 'user_id', 'sub_entity_code', 'direction_label');
            }]);

        if ($currentAdminId) {
            $internalUsersQuery->whereHas('profile', function ($q) use ($currentAdminId) {
                $q->where('administration_id', $currentAdminId);
            });
        }

        $internalUsers = $internalUsersQuery->get(['id', 'name', 'full_name', 'email', 'profile_id']);

        $internalSubEntities = UserDirectionAssignment::query()
            ->whereIn('user_id', $internalUsers->pluck('id'))
            ->whereNotNull('sub_entity_code')
            ->select('user_id', 'sub_entity_code', 'direction_label')
            ->get()
            ->groupBy(function ($row) {
                return strtoupper(trim((string) $row->sub_entity_code));
            })
            ->filter(function ($rows, $code) {
                return $code !== '';
            })
            ->map(function ($rows, $code) {
                $label = trim((string) ($rows->first()->direction_label ?? ''));
                return [
                    'code' => $code,
                    'label' => $label !== '' ? $label : $code,
                    'users_count' => $rows->pluck('user_id')->unique()->count(),
                ];
            })
            ->values();

        $actValidationByDocument = [];
        $documentIds = $documents->pluck('id')->map(fn ($id) => (string) $id)->values();
        if ($documentIds->isNotEmpty()) {
            $linkedSubmissions = ActRequestSubmission::query()
                ->with(['requestedAct'])
                ->whereIn('auto_generated_document_id', $documentIds)
                ->get();

            foreach ($linkedSubmissions as $submission) {
                $documentId = (string) ($submission->auto_generated_document_id ?? '');
                if ($documentId === '') {
                    continue;
                }

                $requestedAct = $submission->requestedAct;
                $templateId = (string) ($requestedAct?->auto_template_id ?? '');
                $sharedUsers = $this->sharedTemplateUserIds($templateId);
                $canValidate = in_array((string) $userId, $sharedUsers, true)
                    && !empty($templateId)
                    && in_array((string) $submission->status, ['in_progress', 'sent', 'recu'], true)
                    && empty($submission->validated_at);

                $actValidationByDocument[$documentId] = [
                    'submission_id' => (string) $submission->id,
                    'tracking_number' => (string) ($submission->tracking_number ?? ''),
                    'status' => (string) ($submission->status ?? ''),
                    'validated_at' => optional($submission->validated_at)->toISOString(),
                    'can_validate' => $canValidate,
                ];
            }
        }

        $storageUsage = app(StorageUsageService::class)->forUser($user);

        return view('documents.index', compact(
            'storageUsage',
            'documents',
            'preferences',
            'sharesCount',
            'recipientAdministrations',
            'internalUsers',
            'internalSubEntities',
            'documentAccessPermissions',
            'nextCourrierDepart',
            'actValidationByDocument',
            'paraphedDocumentIds'
        ));
    }

    private function sharedTemplateUserIds(string $templateId): array
    {
        if ($templateId === '') {
            return [];
        }

        $shareMapRaw = AppSetting::where('key', 'template_share_map')->value('value');
        $shareMap = [];
        if ($shareMapRaw) {
            try {
                $shareMap = json_decode((string) $shareMapRaw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                $shareMap = [];
            }
        }

        $raw = (array) ($shareMap[$templateId] ?? []);
        return array_values(array_unique(array_map('strval', array_filter($raw, fn ($id) => trim((string) $id) !== ''))));
    }

    /** Espace occupé, pour actualiser la barre après un import ou une suppression. */
    public function storageUsage(StorageUsageService $storage)
    {
        $this->guardPermission('documents.view');

        return response()->json($storage->forUser(Auth::user()));
    }

    public function create()
    {
        $this->guardPermission('documents.upload');
        return view('documents.create');
    }

    /**
     * Upload AJAX depuis le modal workflow (retourne JSON)
     */
    public function uploadAjax(Request $request)
    {
        // Toute accès au module documents suffit pour uploader ses propres fichiers
        $this->guardPermission('documents');
        $request->validate([
            // zip est ajouté car Windows/WAMP détecte docx/xlsx/pptx comme application/zip
            'file'   => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,odt,ods,odp,csv,zip|max:51200',
            'title'  => 'nullable|string|max:500',
            'folder' => 'nullable|string|max:500',
        ]);

        $file   = $request->file('file');
        app(StorageUsageService::class)->assertCanStore(Auth::user(), (int) $file->getSize());
        ClamAvScanner::scan($file, 'documents');
        $title  = $request->title ?: pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
        $path   = $file->store('documents', 'public');
        $folder = $request->input('folder');

        $document = Document::create([
            'id'          => Str::uuid(),
            'title'       => $title,
            'description' => $folder ? "Dossier: {$folder}" : null,
            'file_path'   => '/storage/' . $path,
            'final_file_path' => '/storage/' . $path,
            'file_size'   => $file->getSize(),
            'mime_type'   => $file->getMimeType(),
            'status'      => 'draft',
            'owner_id'    => Auth::id(),
            'created_by'  => Auth::id(),
        ]);

        DocumentVersion::create([
            'id'          => Str::uuid(),
            'document_id' => $document->id,
            'version'     => 1,
            'file_path'   => $document->file_path,
            'creator_id'  => Auth::id(),
            'change_log'  => 'Version initiale',
        ]);

        return response()->json([
            'id'               => $document->id,
            'owner_id'         => $document->owner_id,
            'is_owner'         => true,
            'can_share'        => true,
            'share_permission' => 'modification',
            'can_edit_content' => true,
            'title'            => $document->title,
            'description'      => $document->description,
            'file_path'        => $document->file_path,
            'final_file_path'  => $document->final_file_path,
            'file_size'        => $document->file_size,
            'mime_type'        => $document->mime_type,
            'status'           => $document->status,
            'shares_count'     => 0,
            'paraphed_by_me'   => false,
            'is_courrier_depart_tagged' => false,
            'next_courrier_depart_number' => null,
            'act_validation'   => null,
            'created_at'       => $document->created_at->toISOString(),
            'updated_at'       => $document->updated_at->toISOString(),
        ], 201);
    }

    public function store(Request $request)
    {
        $this->guardPermission('documents.upload');
        $request->validate([
            'title'  => 'required|string|max:500',
            'file'   => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,odt,ods,odp,csv,zip|max:51200',
            'folder' => 'nullable|string|max:500',
        ]);

        $file     = $request->file('file');
        app(StorageUsageService::class)->assertCanStore(Auth::user(), (int) $file->getSize());
        ClamAvScanner::scan($file, 'documents');
        $path     = $file->store('documents', 'public');
        $folder   = $request->input('folder');
        $document = Document::create([
            'title'       => $request->title,
            'description' => $folder ? "Dossier: {$folder}" : $request->input('description'),
            'file_path'   => '/storage/' . $path,
            'final_file_path' => '/storage/' . $path,
            'file_size'   => $file->getSize(),
            'mime_type'   => $file->getMimeType(),
            'status'      => 'draft',
            'owner_id'    => Auth::id(),
            'created_by'  => Auth::id(),
        ]);

        DocumentVersion::create([
            'document_id' => $document->id,
            'version'     => 1,
            'file_path'   => $document->file_path,
            'creator_id'  => Auth::id(),
            'change_log'  => 'Version initiale',
        ]);

        return redirect()->route('documents.index')->with('success', 'Document créé avec succès.');
    }

    public function show(Document $document)
    {
        $this->guardPermission('documents.view');
        abort_if(Auth::id() !== $document->owner_id, 403);
        $document->load(['versions', 'signatures.signer', 'qrCodes']);
        return view('documents.show', compact('document'));
    }

    public function edit(Document $document)
    {
        $this->guardPermission('documents.view');
        abort_if(Auth::id() !== $document->owner_id, 403);
        return view('documents.edit', compact('document'));
    }

    public function update(Request $request, Document $document)
    {
        $this->guardPermission('documents.view');
        abort_if(Auth::id() !== $document->owner_id, 403);
        $request->validate(['title' => 'required|string|max:500']);
        $document->update($request->only('title', 'description', 'status'));
        return redirect()->route('documents.show', $document)->with('success', 'Document mis à jour.');
    }

    public function destroy(Document $document)
    {
        $this->guardPermission('documents.delete');
        abort_if(Auth::id() !== $document->owner_id, 403);

        // Déplacer en corbeille (soft delete) sans supprimer le fichier physique
        $document->delete();

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('documents.index')->with('success', 'Document déplacé vers la corbeille.');
    }

    public function trash()
    {
        $this->guardPermission('documents.view');

        $documents = Document::onlyTrashed()
            ->where('owner_id', Auth::id())
            ->orderByDesc('deleted_at')
            ->get();

        return view('documents.trash', compact('documents'));
    }

    public function restore(string $id)
    {
        $this->guardPermission('documents.delete');

        $document = Document::onlyTrashed()
            ->where('owner_id', Auth::id())
            ->findOrFail($id);

        $document->restore();

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('documents.trash')->with('success', 'Document restauré avec succès.');
    }

    public function forceDelete(string $id)
    {
        $this->guardPermission('documents.delete');

        $document = Document::onlyTrashed()
            ->where('owner_id', Auth::id())
            ->findOrFail($id);

        $this->deleteDocumentFiles($document);

        $document->forceDelete();

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('documents.trash')->with('success', 'Document supprimé définitivement.');
    }

    private function deleteDocumentFiles(Document $document): void
    {
        foreach (['file_path', 'signed_file_path', 'final_file_path'] as $field) {
            if (!empty($document->$field)) {
                $rel = ltrim(str_replace('/storage/', '', (string) $document->$field), '/');
                if (Storage::disk('public')->exists($rel)) {
                    Storage::disk('public')->delete($rel);
                }
            }
        }
    }

    /** Éléments cochés dans la corbeille : uniquement les siens. */
    private function selectedTrashedDocuments(Request $request): \Illuminate\Support\Collection
    {
        $this->guardPermission('documents.delete');

        $validated = $request->validate([
            'ids'   => 'required|array|min:1|max:500',
            'ids.*' => 'required|string|max:64',
        ], [
            'ids.max' => 'Sélectionnez au maximum 500 éléments à la fois.',
        ]);

        return Document::onlyTrashed()
            ->where('owner_id', Auth::id())
            ->whereIn('id', $validated['ids'])
            ->get();
    }

    /** Restaurer les documents sélectionnés dans la corbeille. */
    public function bulkRestore(Request $request)
    {
        $documents = $this->selectedTrashedDocuments($request);

        if ($documents->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'Aucun document à restaurer dans la sélection.'], 404);
        }

        DB::transaction(fn () => $documents->each->restore());

        return response()->json(['ok' => true, 'ids' => $documents->pluck('id')]);
    }

    /** Supprimer définitivement les documents sélectionnés dans la corbeille. */
    public function bulkForceDelete(Request $request)
    {
        $documents = $this->selectedTrashedDocuments($request);

        if ($documents->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'Aucun document à supprimer dans la sélection.'], 404);
        }

        $deleted = [];
        $failed = 0;
        foreach ($documents as $document) {
            try {
                // La ligne d'abord : si la base refuse, les fichiers sont conservés.
                $document->forceDelete();
                $deleted[] = $document->id;
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Suppression définitive impossible', ['document_id' => $document->id, 'error' => $e->getMessage()]);
                continue;
            }
            $this->deleteDocumentFiles($document);
        }

        return response()->json(['ok' => true, 'ids' => $deleted, 'failed' => $failed]);
    }

    public function download(Request $request, Document $document)
    {
        abort_if(!$this->userCanAccessDocument($document), 403);

        if ($document->mime_type === 'application/x-folder' || ($document->description ?? '') === '[folder]') {
            return $this->downloadFolder($request, $document);
        }

        $user = Auth::user();
        if ($user && (string) $user->id !== (string) $document->owner_id) {
            $userEmail = (string) ($user->email ?? '');
            $profile = $user->profile;

            $recipientAdminIds = collect();
            if ($profile && $profile->administration_type === 'recipient' && $profile->administration_id) {
                $recipientAdminIds = collect([$profile->administration_id]);
            } else {
                $adminCode = strtoupper(trim((string) ($profile?->administration?->code ?? '')));
                if ($adminCode !== '') {
                    $recipientAdminIds = RecipientAdministration::query()
                        ->whereRaw('UPPER(code) = ?', [$adminCode])
                        ->pluck('id');
                }
            }

            $recipientShares = DocumentShare::query()
                ->where('document_id', $document->id)
                ->where(function ($q) {
                    $q->whereNull('expires_at')
                      ->orWhere('expires_at', '>', now());
                })
                ->where(function ($q) use ($user, $userEmail, $recipientAdminIds) {
                    $q->where('recipient_name', 'user:' . $user->id);

                    if ($userEmail !== '') {
                        $q->orWhere('recipient_email', $userEmail);
                    }

                    if ($recipientAdminIds->isNotEmpty()) {
                        $q->orWhereIn('recipient_administration_id', $recipientAdminIds);
                    }
                })
                ->get(['tracking_number', 'recipient_administration_id', 'applicant_email', 'applicant_full_name']);

            $fromReception = $request->boolean('from_reception');

            $treatedUpdated = false;

            foreach ($recipientShares as $share) {
                $trackingNumber = strtoupper(trim((string) ($share->tracking_number ?? '')));
                $submission = null;

                if ($trackingNumber !== '') {
                    $submission = ActRequestSubmission::query()
                        ->whereRaw('UPPER(tracking_number) = ?', [$trackingNumber])
                        ->first();
                }

                if (!$submission && !empty($share->recipient_administration_id)) {
                    $submission = ActRequestSubmission::query()
                        ->where('recipient_administration_id', $share->recipient_administration_id)
                        ->where('applicant_email', (string) ($share->applicant_email ?? ''))
                        ->where('applicant_full_name', (string) ($share->applicant_full_name ?? ''))
                        ->whereIn('status', ['pending', 'in_progress', 'sent', 'recu'])
                        ->latest()
                        ->first();
                }

                // La demande passe a "terminee" uniquement lors d'un telechargement
                // effectue depuis l'onglet Reception, et uniquement depuis l'etat "recu".
                if ($fromReception && $submission && $submission->status === 'recu') {
                    $submission->status = 'treated';
                    $submission->save();
                    $treatedUpdated = true;
                }
            }

            // Fallback: certains shares utilisateur n'embarquent pas le tracking_number.
            // On tente alors de retrouver la demande via les shares du document.
            if ($fromReception && !$treatedUpdated) {
                $trackingQuery = DocumentShare::query()
                    ->where('document_id', $document->id)
                    ->whereNotNull('tracking_number');

                if ($recipientAdminIds->isNotEmpty()) {
                    $trackingQuery->whereIn('recipient_administration_id', $recipientAdminIds);
                }

                $fallbackTracking = strtoupper(trim((string) ($trackingQuery->latest()->value('tracking_number') ?? '')));

                if ($fallbackTracking !== '') {
                    $fallbackSubmissionQuery = ActRequestSubmission::query()
                        ->whereRaw('UPPER(tracking_number) = ?', [$fallbackTracking]);

                    if ($recipientAdminIds->isNotEmpty()) {
                        $fallbackSubmissionQuery->whereIn('recipient_administration_id', $recipientAdminIds->all());
                    }

                    $fallbackSubmission = $fallbackSubmissionQuery->latest('created_at')->first();

                    if ($fallbackSubmission && $fallbackSubmission->status === 'recu') {
                        $fallbackSubmission->status = 'treated';
                        $fallbackSubmission->save();
                    }
                }
            }
        }

        $preferSource = $request->boolean('source');
        $sourcePath = $preferSource
            ? (string) ($document->file_path ?: $document->final_file_path ?: $document->signed_file_path ?: '')
            : (string) ($document->final_file_path ?: $document->signed_file_path ?: $document->file_path ?: '');
        $path = ltrim(str_replace('/storage/', '', $sourcePath), '/');
        $ext  = pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'bin';

        if ($path === '' || !Storage::disk('public')->exists($path)) {
            abort(404, 'Fichier introuvable sur le serveur.');
        }

        // Sanitiser le titre : supprimer / \ et caractères de contrôle
        $safeTitle = preg_replace('/[\/\\\\\x00-\x1f]+/', '-', $document->title);
        $safeTitle = trim($safeTitle, '-') ?: 'document';

        $name = pathinfo($safeTitle, PATHINFO_EXTENSION) === $ext
            ? $safeTitle
            : $safeTitle . '.' . $ext;

        if ($request->boolean('inline')) {
            return Storage::disk('public')->response($path, $name, [
                'Content-Type' => ($preferSource ? ($document->mime_type ?: 'application/octet-stream') : (strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'pdf' ? 'application/pdf' : ($document->mime_type ?: 'application/octet-stream'))),
                'Content-Disposition' => 'inline; filename="' . addslashes($name) . '"',
            ]);
        }

        return Storage::disk('public')->download($path, $name);
    }

    /**
     * Téléchargement d'un dossier sous forme d'archive ZIP contenant tous les
     * documents qu'il contient (convention "Dossier: {nom}" dans `description`).
     */
    public function downloadFolder(Request $request, Document $document)
    {
        abort_if(!$this->userCanAccessDocument($document), 403);

        $wantsJson = $request->wantsJson() || $request->ajax() || $request->boolean('ajax');

        $fail = function (int $status, string $message) use ($wantsJson) {
            if ($wantsJson) {
                return response()->json(['ok' => false, 'message' => $message], $status);
            }
            abort($status, $message);
        };

        $isFolder = $document->mime_type === 'application/x-folder' || ($document->description ?? '') === '[folder]';
        if (!$isFolder) {
            return $fail(422, "Ce document n'est pas un dossier.");
        }

        if (!class_exists('ZipArchive')) {
            return $fail(500, "L'extension PHP ZipArchive est requise pour télécharger un dossier.");
        }

        $folderName = (string) $document->title;

        $children = Document::query()
            ->where('description', 'Dossier: ' . $folderName)
            ->where(function ($q) use ($document) {
                $q->where('owner_id', $document->owner_id)
                  ->orWhere('created_by', $document->created_by);
            })
            ->get();

        if ($children->isEmpty()) {
            return $fail(404, 'Ce dossier est vide : aucun fichier à télécharger.');
        }

        $safeFolderName = preg_replace('/[\/\\\\\x00-\x1f]+/', '-', $folderName);
        $safeFolderName = trim((string) $safeFolderName, '-') ?: 'dossier';

        [$zipPath, $addedCount] = $this->buildDocumentsZip($children);

        if ($zipPath === null) {
            return $fail(500, "Impossible de créer l'archive ZIP.");
        }
        if ($addedCount === 0) {
            return $fail(404, 'Aucun fichier valide trouvé dans ce dossier (fichiers manquants sur le serveur).');
        }

        return response()->download($zipPath, $safeFolderName . '.zip')->deleteFileAfterSend(true);
    }

    /**
     * Archive ZIP temporaire des fichiers des documents ; les fichiers absents sont ignorés.
     *
     * @return array{0: string|null, 1: int} [chemin (null si aucun fichier ou échec), nombre ajouté (-1 si échec)]
     */
    private function buildDocumentsZip(iterable $documents): array
    {
        $tmpDir = storage_path('app/tmp/folder-zip');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        $zipPath = $tmpDir . DIRECTORY_SEPARATOR . Str::uuid() . '.zip';

        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            return [null, -1];
        }

        $usedNames = [];
        foreach ($documents as $document) {
            $sourcePath = (string) ($document->final_file_path ?: $document->signed_file_path ?: $document->file_path ?: '');
            $relPath = ltrim(str_replace('/storage/', '', $sourcePath), '/');

            if ($relPath === '' || !Storage::disk('public')->exists($relPath)) {
                continue;
            }

            $ext = pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'bin';
            $safeTitle = preg_replace('/[\/\\\\\x00-\x1f]+/', '-', (string) $document->title);
            $safeTitle = trim((string) $safeTitle, '-') ?: 'document';
            $name = pathinfo($safeTitle, PATHINFO_EXTENSION) === $ext ? $safeTitle : $safeTitle . '.' . $ext;

            // Éviter les collisions de noms au sein du ZIP (sans tenir compte de la casse, comme Windows).
            $finalName = $name;
            $suffix = 1;
            while (isset($usedNames[mb_strtolower($finalName)])) {
                $finalName = pathinfo($name, PATHINFO_FILENAME) . " ({$suffix})." . pathinfo($name, PATHINFO_EXTENSION);
                $suffix++;
            }
            $usedNames[mb_strtolower($finalName)] = true;

            $zip->addFile(Storage::disk('public')->path($relPath), $finalName);
        }

        $addedCount = $zip->numFiles;
        $closed = $zip->close();

        if (!$closed || $addedCount === 0) {
            @unlink($zipPath);
            return [null, $closed ? 0 : -1];
        }

        return [$zipPath, $addedCount];
    }

    /** Fichiers cochés dans « Mes Documents » (les dossiers sont exclus). */
    private function selectedDocuments(Request $request): \Illuminate\Support\Collection
    {
        $validated = $request->validate([
            'ids'   => 'required|array|min:1|max:500',
            'ids.*' => 'required|string|max:64',
        ], [
            'ids.max' => 'Sélectionnez au maximum 500 fichiers à la fois.',
        ]);

        return Document::query()
            ->whereIn('id', $validated['ids'])
            ->orderBy('title')
            ->get()
            ->reject(fn (Document $d) => $d->mime_type === 'application/x-folder' || ($d->description ?? '') === '[folder]')
            ->values();
    }

    /** Télécharger les fichiers sélectionnés dans une archive ZIP. */
    public function bulkDownload(Request $request)
    {
        $documents = $this->selectedDocuments($request)
            ->filter(fn (Document $d) => $this->userCanAccessDocument($d));

        if ($documents->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'Aucun fichier accessible dans la sélection.'], 404);
        }
        if (!class_exists('ZipArchive')) {
            return response()->json(['ok' => false, 'message' => "L'extension PHP ZipArchive est requise."], 500);
        }

        [$zipPath, $addedCount] = $this->buildDocumentsZip($documents);

        if ($zipPath === null) {
            return response()->json([
                'ok' => false,
                'message' => $addedCount === 0
                    ? 'Les fichiers sélectionnés sont introuvables sur le serveur.'
                    : "Impossible de créer l'archive ZIP.",
            ], $addedCount === 0 ? 404 : 500);
        }

        return response()
            ->download($zipPath, 'documents-' . now()->format('Ymd-His') . '.zip', [
                'X-Skipped-Files' => (string) ($documents->count() - $addedCount),
            ])
            ->deleteFileAfterSend(true);
    }

    /** Déplacer les fichiers sélectionnés dans un dossier (créé au besoin) ou à la racine. */
    public function bulkMove(Request $request)
    {
        $request->validate(['folder' => 'nullable|string|max:255']);
        $folder = trim((string) $request->input('folder', ''));

        // Comme pour le déplacement unitaire : uniquement ses propres fichiers.
        $documents = $this->selectedDocuments($request)
            ->filter(fn (Document $d) => (string) $d->owner_id === (string) Auth::id())
            ->values();

        if ($documents->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'Vous ne pouvez déplacer que vos propres documents.'], 403);
        }

        $createdFolder = null;
        DB::transaction(function () use ($documents, $folder, &$createdFolder): void {
            // Sans ligne « dossier », les fichiers déplacés n'apparaîtraient plus nulle part.
            if ($folder !== '' && !Document::query()
                ->where('owner_id', Auth::id())
                ->where('description', '[folder]')
                ->where('title', $folder)
                ->exists()) {
                $createdFolder = Document::create([
                    'id'          => (string) Str::uuid(),
                    'title'       => $folder,
                    'description' => '[folder]',
                    'file_path'   => '',
                    'final_file_path' => '',
                    'mime_type'   => 'application/x-folder',
                    'status'      => 'draft',
                    'owner_id'    => Auth::id(),
                    'created_by'  => Auth::id(),
                ]);
            }

            foreach ($documents as $document) {
                $document->update(['description' => $folder !== '' ? "Dossier: {$folder}" : null]);
            }
        });

        return response()->json([
            'ok'     => true,
            'ids'    => $documents->pluck('id'),
            'folder' => $folder,
            'created_folder' => $createdFolder ? [
                'id'          => $createdFolder->id,
                'owner_id'    => $createdFolder->owner_id,
                'is_owner'    => true,
                'can_share'   => true,
                'share_permission' => 'modification',
                'can_edit_content' => true,
                'title'       => $createdFolder->title,
                'description' => $createdFolder->description,
                'file_path'   => '',
                'final_file_path' => '',
                'file_size'   => null,
                'mime_type'   => $createdFolder->mime_type,
                'status'      => $createdFolder->status,
                'shares_count' => 0,
                'created_at'  => $createdFolder->created_at?->toISOString(),
                'updated_at'  => $createdFolder->updated_at?->toISOString(),
            ] : null,
        ]);
    }

    /** Mettre à la corbeille les fichiers sélectionnés (les fichiers restent sur le serveur). */
    public function bulkDelete(Request $request)
    {
        $this->guardPermission('documents.delete');

        $documents = $this->selectedDocuments($request)
            ->filter(fn (Document $d) => (string) $d->owner_id === (string) Auth::id())
            ->values();

        if ($documents->isEmpty()) {
            return response()->json(['ok' => false, 'message' => 'Vous ne pouvez supprimer que vos propres documents.'], 403);
        }

        DB::transaction(fn () => $documents->each->delete());

        return response()->json(['ok' => true, 'ids' => $documents->pluck('id')]);
    }

    /**
     * Téléchargement externe via lien signé (partage externe).
     */
    public function sharedDownload(Request $request, DocumentShare $share)
    {
        if (!$request->hasValidSignature()) {
            abort(403, 'Lien invalide ou expiré');
        }

        if ($share->mode !== 'external') {
            abort(403, 'Accès non autorisé pour ce partage');
        }

        if ($share->expires_at && $share->expires_at->isPast()) {
            abort(410, 'Ce lien de téléchargement a expiré');
        }

        $document = Document::findOrFail($share->document_id);
        $sourcePath = (string) ($document->final_file_path ?: $document->signed_file_path ?: $document->file_path ?: '');
        $path = ltrim(str_replace('/storage/', '', $sourcePath), '/');
        $ext  = pathinfo($sourcePath, PATHINFO_EXTENSION) ?: 'bin';

        if ($path === '' || !Storage::disk('public')->exists($path)) {
            abort(404, 'Fichier introuvable');
        }

        $safeTitle = preg_replace('/[\/\\\\\x00-\x1f]+/', '-', $document->title);
        $safeTitle = trim((string) $safeTitle, '-') ?: 'document';
        $name = pathinfo($safeTitle, PATHINFO_EXTENSION) === $ext ? $safeTitle : ($safeTitle . '.' . $ext);

        return Storage::disk('public')->download($path, $name);
    }

    /**
     * Fichier document pour OnlyOffice via URL signée temporaire (sans session utilisateur).
     */
    public function onlyofficeFile(Request $request, Document $document)
    {
        $expires = (int) $request->query('expires', 0);
        $access  = (string) $request->query('access', '');

        if ($expires <= 0 || $expires < time()) {
            Log::warning('OnlyOffice file access rejected: expired link', [
                'document_id' => (string) $document->id,
                'expires' => $expires,
                'now' => time(),
                'ip' => $request->ip(),
                'ua' => (string) $request->userAgent(),
            ]);
            abort(403, 'Lien expiré ou invalide');
        }

        $signKey = (string) config('app.key');
        $expected = hash_hmac('sha256', $document->id . '|' . $expires, $signKey);

        if (!hash_equals($expected, $access)) {
            Log::warning('OnlyOffice file access rejected: bad signature', [
                'document_id' => (string) $document->id,
                'ip' => $request->ip(),
                'ua' => (string) $request->userAgent(),
            ]);
            abort(403, 'Lien expiré ou invalide');
        }

        $path = ltrim(str_replace('/storage/', '', (string) $document->file_path), '/');
        $ext  = pathinfo((string) $document->file_path, PATHINFO_EXTENSION) ?: 'bin';

        if ($path === '' || !Storage::disk('public')->exists($path)) {
            Log::warning('OnlyOffice file access rejected: source not found', [
                'document_id' => (string) $document->id,
                'path' => $path,
            ]);
            abort(404, 'Fichier introuvable');
        }

        $safeTitle = preg_replace('/[\/\\\\\x00-\x1f]+/', '-', $document->title);
        $safeTitle = trim($safeTitle, '-') ?: 'document';

        $name = pathinfo($safeTitle, PATHINFO_EXTENSION) === $ext
            ? $safeTitle
            : $safeTitle . '.' . $ext;

        return Storage::disk('public')->response($path, $name, [
            'Content-Type' => $document->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => 'inline; filename="' . addslashes($name) . '"',
            'Cache-Control' => 'no-store',
            'Access-Control-Allow-Origin' => '*',
        ]);
    }

    private function resolveOnlyOfficePublicBaseUrl(Request $request): string
    {
        $candidate = trim((string) AppSetting::where('key', 'onlyoffice_app_base_url')->value('value'));
        if ($candidate === '') {
            $candidate = trim((string) AppSetting::where('key', 'app_public_url')->value('value'));
        }
        if ($candidate === '') {
            $candidate = trim((string) config('app.url'));
        }
        if ($candidate === '') {
            $candidate = $request->getSchemeAndHttpHost();
        }

        return rtrim($candidate, '/');
    }

    /**
     * Callback OnlyOffice pour les documents (sauvegarde du fichier édité).
     */
    public function onlyofficeCallback(Request $request, Document $document)
    {
        $access = (string) $request->query('access', '');
        $canEdit = (int) $request->query('can_edit', 0);
        $expires = (int) $request->query('expires', 0);
        $expected = hash_hmac(
            'sha256',
            'cb|' . $document->id . '|' . $canEdit . '|' . $expires,
            (string) config('app.key')
        );

        if (!hash_equals($expected, $access) || $expires <= 0 || $expires < time()) {
            return response()->json(['error' => 1], 403);
        }

        if ($canEdit !== 1) {
            return response()->json(['error' => 0]);
        }

        $status  = (int) $request->input('status', 0);
        $fileUrl = (string) $request->input('url', '');

        // 2 = must save, 6 = must force save (OnlyOffice callbacks)
        if (in_array($status, [2, 6], true) && $fileUrl !== '') {
            // ── Validation SSRF : l'URL doit provenir du serveur OO configuré ──
            try {
                $resolver = app(OnlyOfficeServerResolver::class);
                $content = $resolver->download($resolver->forDocument($document), $fileUrl);
                $path = ltrim(str_replace('/storage/', '', (string) $document->file_path), '/');
                Storage::disk('public')->put($path, $content);
                $document->touch();
            } catch (\Throwable $e) {
                Log::warning('OnlyOffice callback : document non enregistré', [
                    'document_id' => (string) $document->id,
                    'status' => $status,
                    'message' => $e->getMessage(),
                ]);
                // Signale l'échec à OnlyOffice au lieu de laisser croire que le document est enregistré.
                return response()->json(['error' => 1]);
            }
        }

        // Protocole OnlyOffice: 0 = OK
        return response()->json(['error' => 0]);
    }

    public function toggleFavorite(Request $request, Document $document)
    {
        abort_if(!$this->userCanAccessDocument($document), 403);

        $pref = DocumentUserPreference::firstOrCreate(
            ['user_id' => Auth::id(), 'document_id' => $document->id],
            ['is_favorite' => false, 'label_codes' => []]
        );
        $pref->update(['is_favorite' => !$pref->is_favorite]);
        return response()->json(['is_favorite' => $pref->is_favorite]);
    }

    public function updateLabels(Request $request, Document $document)
    {
        abort_if(!$this->userCanAccessDocument($document), 403);

        $codes = collect(explode(',', $request->input('codes', '')))
            ->map(fn($c) => strtoupper(trim($c)))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $pref = DocumentUserPreference::firstOrCreate(
            ['user_id' => Auth::id(), 'document_id' => $document->id],
            ['is_favorite' => false, 'label_codes' => []]
        );
        $pref->update(['label_codes' => $codes]);
        return response()->json(['label_codes' => $codes]);
    }

    public function rename(Request $request, Document $document)
    {
        abort_if(Auth::id() !== $document->owner_id, 403);

        $request->validate(['title' => 'required|string|max:500']);
        $document->update(['title' => $request->title]);
        return response()->json(['title' => $document->title]);
    }

    public function move(Request $request, Document $document)
    {
        abort_if(Auth::id() !== $document->owner_id, 403);

        $folder = $request->input('folder', '');
        $document->update(['description' => $folder ? "Dossier: {$folder}" : null]);
        return response()->json(['ok' => true]);
    }

    public function share(Request $request, Document $document)
    {
        $this->guardPermission('documents.share');
        // Propriétaire/créateur, ou utilisateur ayant reçu le droit « partage » (repartage en lecture/partage uniquement).
        $isManager = $this->userCanManageDocument($document, Auth::id());
        if (!$isManager) {
            abort_if($this->resolveCurrentUserSharePermission($document, Auth::user()) !== 'partage', 403);
            if ($request->input('permission', 'lecture') === 'modification') {
                return response()->json(['ok' => false, 'message' => 'Vous pouvez partager ce document en lecture ou avec droit de partage, pas en modification.'], 422);
            }
        }

        $request->validate([
            'mode'       => 'required|in:internal,external,admin,recipient_administration',
            'permission' => 'nullable|in:lecture,partage,modification',
            'trackingNumber' => 'nullable|string|max:60',
        ]);

        $mode = $request->input('mode') === 'recipient_administration' ? 'admin' : $request->input('mode');

        try {
        if (in_array($mode, ['internal', 'external'], true)) {
            $smtpError = $this->configureShareMailerForCurrentUser();
            if ($smtpError !== null) {
                return response()->json(['ok' => false, 'message' => $smtpError], 422);
            }
        }

        $hasDelay = $request->boolean('hasDelay') || $request->boolean('has_delay');
        $delayValue = (int) ($request->input('delayValue', $request->input('delay_value', 0)) ?: 0);
        $delayUnit = (string) ($request->input('delayUnit', $request->input('delay_unit', 'hours')) ?: 'hours');
        $delayUnit = $delayUnit === 'days' ? 'days' : 'hours';

        $expiresAt = null;
        if ($hasDelay && $delayValue > 0) {
            $expiresAt = now()->add($delayUnit, $delayValue);
        }

        $shareTrackingNumber = strtoupper(trim((string) $request->input('trackingNumber', '')));
        $nniFromSubmission = $shareTrackingNumber !== ''
            ? ActRequestSubmission::query()
                ->whereRaw('UPPER(tracking_number) = ?', [$shareTrackingNumber])
                ->whereNotNull('nni_hash')
                ->latest('created_at')
                ->first(['nni_hash', 'nni_masked'])
            : null;

        $basePayload = [
            'document_id'                  => $document->id,
            'shared_by'                    => Auth::id(),
            'mode'                         => $mode,
            'permission'                   => $request->input('permission', 'lecture'),
            'has_delay'                    => $hasDelay,
            'delay_value'                  => $delayValue > 0 ? $delayValue : null,
            'delay_unit'                   => $delayValue > 0 ? $delayUnit : null,
            'expires_at'                   => $expiresAt,
            // Toujours null par defaut; renseigne explicitement uniquement en mode admin.
            'recipient_administration_id'  => null,
            'applicant_full_name'          => $request->input('applicantFullName'),
            'applicant_matricule'          => $request->input('applicantMatricule'),
            'applicant_email'              => $request->input('applicantEmail'),
            'applicant_phone'              => $request->input('applicantPhone'),
            'applicant_rib'               => $request->input('applicantRib') ? strtoupper(trim((string) $request->input('applicantRib'))) : null,
            'nni_hash'                      => $nniFromSubmission?->nni_hash,
            'nni_masked'                    => $nniFromSubmission?->nni_masked,
            'tracking_number'              => $shareTrackingNumber,
        ];

        $createdShares = collect();
        $failedInternalEmailRecipients = [];
        $updatedTrackingStatus = false;
        $submissionToUpdate = null;

        if ($mode === 'internal') {
            $targetType = (string) $request->input('internalTargetType', 'user');

            if ($targetType === 'user') {
                $targetUserId = (string) $request->input('internalUserId', '');
                $targetUser = User::query()
                    ->where('id', $targetUserId)
                    ->where('status', 'active')
                    ->first();

                if (!$targetUser) {
                    return response()->json(['ok' => false, 'message' => 'Utilisateur destinataire introuvable.'], 422);
                }

                $createdShares->push(DocumentShare::create($this->filterDocumentSharePayload($basePayload + [
                    'recipient_name'  => 'user:' . $targetUser->id,
                    'recipient_email' => $targetUser->email,
                ])));

                $this->createShareNotification([
                    'recipient_id' => $targetUser->id,
                    'title' => 'Nouveau document partagé',
                    'message' => 'Le document "' . $document->title . '" vous a été partagé.',
                    'type' => 'info',
                    'action_url' => route('documents.index'),
                    'is_read' => false,
                ]);

                if (!$this->sendInternalShareEmail($targetUser->email, $document->title)) {
                    $failedInternalEmailRecipients[] = $targetUser->email;
                }
            } else {
                $subEntityCode = strtoupper(trim((string) $request->input('internalSubEntityCode', '')));
                if ($subEntityCode === '') {
                    return response()->json(['ok' => false, 'message' => 'Veuillez sélectionner une entité sous tutelle.'], 422);
                }

                $currentAdminId = Auth::user()?->profile?->administration_id;

                $targetUserIds = UserDirectionAssignment::query()
                    ->whereRaw('UPPER(sub_entity_code) = ?', [$subEntityCode])
                    ->pluck('user_id')
                    ->unique();

                $targetUsersQuery = User::query()
                    ->whereIn('id', $targetUserIds)
                    ->where('status', 'active')
                    ->where('id', '!=', Auth::id());

                if ($currentAdminId) {
                    $targetUsersQuery->whereHas('profile', function ($q) use ($currentAdminId) {
                        $q->where('administration_id', $currentAdminId);
                    });
                }

                $targetUsers = $targetUsersQuery->get(['id', 'email']);

                if ($targetUsers->isEmpty()) {
                    return response()->json(['ok' => false, 'message' => 'Aucun utilisateur actif trouvé pour cette entité sous tutelle.'], 422);
                }

                foreach ($targetUsers as $targetUser) {
                    $createdShares->push(DocumentShare::create($this->filterDocumentSharePayload($basePayload + [
                        'recipient_name'  => 'user:' . $targetUser->id,
                        'recipient_email' => $targetUser->email,
                    ])));

                    $this->createShareNotification([
                        'recipient_id' => $targetUser->id,
                        'title' => 'Nouveau document partagé',
                        'message' => 'Le document "' . $document->title . '" a été partagé à votre entité sous tutelle.',
                        'type' => 'info',
                        'action_url' => route('documents.index'),
                        'is_read' => false,
                    ]);

                    if (!$this->sendInternalShareEmail($targetUser->email, $document->title)) {
                        $failedInternalEmailRecipients[] = $targetUser->email;
                    }
                }
            }
        } elseif ($mode === 'external') {
            $recipientEmail = trim((string) $request->input('recipientEmail', ''));
            if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                return response()->json(['ok' => false, 'message' => 'Adresse email externe invalide.'], 422);
            }

            $share = DocumentShare::create($this->filterDocumentSharePayload($basePayload + [
                'recipient_name'  => trim((string) $request->input('recipientName', 'Destinataire externe')),
                'recipient_email' => $recipientEmail,
            ]));
            $createdShares->push($share);

            $linkExpiry = $share->expires_at ?: now()->addDays(7);
            $downloadLink = URL::temporarySignedRoute('documents.shared-download', $linkExpiry, ['share' => $share->id]);

            if (!$this->sendExternalShareEmail($recipientEmail, $document->title, $downloadLink)) {
                try {
                    $share->delete();
                } catch (\Throwable $e) {
                    Log::warning('Impossible de supprimer le partage externe apres echec email', [
                        'share_id' => (string) $share->id,
                        'error' => $e->getMessage(),
                    ]);
                }

                return response()->json([
                    'ok' => false,
                    'message' => "Le document n'a pas ete partage: echec de l'envoi de l'email externe.",
                ], 500);
            }
        } else {
            $recipientAdministrationId = (string) $request->input('recipientAdministrationId', '');
            if ($recipientAdministrationId === '') {
                return response()->json(['ok' => false, 'message' => 'Veuillez sélectionner une administration destinataire.'], 422);
            }

            $trackingNumber = strtoupper(trim((string) $request->input('trackingNumber', '')));
            if ($trackingNumber === '') {
                return response()->json(['ok' => false, 'message' => 'Numero de suivi obligatoire pour ce type de partage.'], 422);
            }

            $recipientAdministration = RecipientAdministration::find($recipientAdministrationId);
            if (!$recipientAdministration) {
                return response()->json(['ok' => false, 'message' => 'Administration destinataire introuvable.'], 422);
            }

            $adminSector = strtolower((string) ($recipientAdministration->metadata['sector'] ?? ''));
            if ($adminSector === 'banques') {
                $normalizedRib = $this->normalizeBankRib((string) $request->input('applicantRib', ''));

                if ($normalizedRib === '' || !$this->isValidBankRib($normalizedRib)) {
                    return response()->json(['ok' => false, 'message' => 'veuillez saisir unr RIB corret'], 422);
                }

                $basePayload['applicant_rib'] = $normalizedRib;
            }

            $submissionToUpdate = ActRequestSubmission::query()
                ->whereRaw('UPPER(tracking_number) = ?', [$trackingNumber])
                ->where('recipient_administration_id', $recipientAdministrationId)
                ->latest('created_at')
                ->first();

            if (!$submissionToUpdate) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Numero de suivi introuvable pour cette administration destinataire.',
                ], 422);
            }

            // Trace de partage administration (audit)
            $createdShares->push(DocumentShare::create($this->filterDocumentSharePayload($basePayload + [
                'recipient_name' => 'admin:' . $recipientAdministration->id,
                'recipient_email' => $request->input('applicantEmail'),
                'recipient_administration_id' => $recipientAdministration->id,
            ])));

            // Chercher les utilisateurs dont le profil appartient directement à cette administration destinataire
            $targetUsers = User::query()
                ->where('status', 'active')
                ->whereHas('profile', function ($q) use ($recipientAdministrationId) {
                    $q->where('administration_id', $recipientAdministrationId)
                      ->where('administration_type', 'recipient');
                })
                ->get(['id', 'email']);

            foreach ($targetUsers as $targetUser) {
                // Créer un share individuel pour que le document apparaisse dans /reception
                // même si le profil n'est pas parfaitement configuré côté requête
                $alreadyShared = DocumentShare::where('document_id', $document->id)
                    ->where('recipient_name', 'user:' . $targetUser->id)
                    ->exists();

                if (!$alreadyShared) {
                    DocumentShare::create($this->filterDocumentSharePayload([
                        'document_id'                 => $document->id,
                        'shared_by'                   => Auth::id(),
                        'mode'                        => 'admin',
                        'permission'                  => 'lecture',
                        'has_delay'                   => $hasDelay,
                        'delay_value'                 => $delayValue > 0 ? $delayValue : null,
                        'delay_unit'                  => $delayValue > 0 ? $delayUnit : null,
                        'expires_at'                  => $expiresAt,
                        'recipient_name'              => 'user:' . $targetUser->id,
                        'recipient_email'             => $targetUser->email,
                        'recipient_administration_id' => $recipientAdministration->id,
                    ]));
                }

                $this->createShareNotification([
                    'recipient_id' => $targetUser->id,
                    'title' => 'Document recu (administration)',
                    'message' => 'Le document "' . $document->title . '" a ete partage a votre administration.',
                    'type' => 'info',
                    'action_url' => route('reception.index'),
                    'is_read' => false,
                ]);
            }

            try {
                // Lors du partage a l'administration destinataire avec numero de suivi,
                // la demande passe de "en cours" a "envoyee".
                $submissionToUpdate->status = 'sent';
                $submissionToUpdate->save();
                $updatedTrackingStatus = true;

                Log::info('DocumentController@share submission status set to sent', [
                    'submission_id' => $submissionToUpdate->id,
                    'tracking_number' => $trackingNumber,
                    'recipient_administration_id' => $recipientAdministrationId,
                    'document_id' => (string) $document->id,
                ]);
            } catch (\Throwable $e) {
                Log::warning('DocumentController@share unable to update submission status', [
                    'submission_id' => (string) ($submissionToUpdate->id ?? ''),
                    'tracking_number' => $trackingNumber,
                    'recipient_administration_id' => $recipientAdministrationId,
                    'error' => $e->getMessage(),
                ]);
            }

            // Le document est considere comme envoye a l'administration destinataire.
            if ($document->status !== 'sent') {
                $document->update(['status' => 'sent']);
            }

            $this->upsertSystemCourrierDepartFromDocument($document, (string) $recipientAdministration->id);

            // Règles de routage : achemine aussi le document vers la cible (entité sous tutelle, utilisateur...).
            $routed = app(\App\Services\RoutingRuleService::class)->route(
                $document,
                $submissionToUpdate,
                (string) $recipientAdministration->id,
                (string) Auth::id()
            );
            if ($routed && $routed['created'] > 0) {
                $routingNote = ' Routé vers : ' . $routed['label'] . ' (' . $routed['created'] . ' destinataire(s)).';
            }
        }

        $sharesTotal = DocumentShare::where('document_id', $document->id)->count();

        // Notifier le destinataire interne
        // TODO: Implement NotificationService::documentShared() when available
        // NotificationService::documentShared($document, $share, Auth::user()->name);

        $message = 'Document partagé avec succès.' . ($routingNote ?? '');
        if (!empty($failedInternalEmailRecipients)) {
            $failedCount = count(array_unique($failedInternalEmailRecipients));
            $message .= " ({$failedCount} email(s) interne(s) non envoye(s), consultez les logs)";
        }
        if ($mode === 'admin' && !$updatedTrackingStatus) {
            $message .= ' (Statut de la demande non mis à jour — numéro de suivi introuvable)';
        }

        return response()->json([
            'ok'           => true,
            'message'      => $message,
            'shares_count' => $sharesTotal,
            'created_shares' => $createdShares->count(),
            'document_status' => $document->status,
            'tracking_status_updated' => $updatedTrackingStatus,
        ]);
        } catch (\Throwable $e) {
            Log::error('DocumentController@share failed', [
                'document_id' => (string) $document->id,
                'user_id' => (string) Auth::id(),
                'mode' => $request->input('mode'),
                'internal_target_type' => $request->input('internalTargetType'),
                'recipient_administration_id' => $request->input('recipientAdministrationId'),
                'tracking_number' => $request->input('trackingNumber'),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'ok' => false,
                'message' => 'Erreur interne lors du partage du document.',
            ], 500);
        }
    }

    /**
     * Partages en cours d'un document : le propriétaire voit tous les partages,
     * un utilisateur qui a repartagé ne voit que ceux qu'il a créés.
     */
    public function listShares(Document $document)
    {
        $this->guardPermission('documents.share');
        $isManager = $this->userCanManageDocument($document, Auth::id());

        $query = DocumentShare::query()->where('document_id', $document->id)->orderByDesc('created_at');
        if (!$isManager) {
            $query->where('shared_by', Auth::id());
        }

        $shares = $query->get();
        $userIds = $shares->map(fn ($s) => str_starts_with((string) $s->recipient_name, 'user:') ? substr((string) $s->recipient_name, 5) : null)
            ->filter()->unique()->values();
        $users = User::query()->whereIn('id', $userIds)->get(['id', 'name', 'email'])->keyBy('id');
        $sharers = User::query()->whereIn('id', $shares->pluck('shared_by')->filter()->unique())->get(['id', 'name'])->keyBy('id');

        $rows = [];
        $seenAdminGroups = [];
        foreach ($shares as $s) {
            $name = (string) $s->recipient_name;
            $label = $s->recipient_email ?: $name;

            if (str_starts_with($name, 'user:')) {
                $u = $users->get(substr($name, 5));
                $label = $u ? trim(($u->name ?: '') . ' (' . $u->email . ')') : $label;
            } elseif (str_starts_with($name, 'admin:')) {
                // Un partage « administration » crée une ligne d'audit + une ligne par agent : on ne montre que la ligne d'audit.
                $key = $s->shared_by . '|' . $s->recipient_administration_id;
                $label = 'Administration : ' . ($s->recipientAdministration?->name ?? $s->recipient_administration_id);
                if (isset($seenAdminGroups[$key])) {
                    continue;
                }
                $seenAdminGroups[$key] = true;
            } elseif ($s->mode === 'admin' && $s->recipient_administration_id) {
                // Ligne par agent d'un partage administration : regroupée avec la ligne d'audit.
                $key = $s->shared_by . '|' . $s->recipient_administration_id;
                if (isset($seenAdminGroups[$key])) {
                    continue;
                }
            }

            $rows[] = [
                'id' => (string) $s->id,
                'recipient' => $label,
                'mode' => $s->mode,
                'permission' => $s->permission,
                'expires_at' => $s->expires_at?->format('d/m/Y H:i'),
                'shared_by' => $sharers->get($s->shared_by)?->name ?? '',
                'is_mine' => (string) $s->shared_by === (string) Auth::id(),
                'created_at' => $s->created_at?->format('d/m/Y H:i'),
            ];
        }

        return response()->json(['ok' => true, 'shares' => $rows]);
    }

    /** Retire un partage (le propriétaire retire n'importe lequel, un utilisateur seulement ceux qu'il a créés). */
    public function revokeShare(Document $document, DocumentShare $share)
    {
        $this->guardPermission('documents.share');
        abort_if((string) $share->document_id !== (string) $document->id, 404);

        $isManager = $this->userCanManageDocument($document, Auth::id());
        abort_if(!$isManager && (string) $share->shared_by !== (string) Auth::id(), 403);

        // Partage « administration » : retirer aussi les lignes par agent créées avec lui.
        if ($share->mode === 'admin' && $share->recipient_administration_id) {
            DocumentShare::query()
                ->where('document_id', $document->id)
                ->where('shared_by', $share->shared_by)
                ->where('mode', 'admin')
                ->where('recipient_administration_id', $share->recipient_administration_id)
                ->delete();
        } else {
            $share->delete();
        }

        return response()->json([
            'ok' => true,
            'message' => 'Partage retiré.',
            'shares_count' => DocumentShare::where('document_id', $document->id)->count(),
        ]);
    }

    private function sendInternalShareEmail(string $recipientEmail, string $documentTitle): bool
    {
        if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $documentsUrl = route('documents.index');

        try {
            Mail::raw(
                "Bonjour,\n\nUn document vous a ete partage en interne.\nTitre: {$documentTitle}\nAcces: {$documentsUrl}\n\nConnectez-vous pour le consulter dans l'onglet Mes documents.",
                function ($message) use ($recipientEmail, $documentTitle) {
                    $message->to($recipientEmail)->subject('Nouveau document partage: ' . $documentTitle);
                }
            );
            return true;
        } catch (\Throwable $e) {
            Log::error('Echec envoi email partage interne', [
                'recipient_email' => $recipientEmail,
                'document_title' => $documentTitle,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function sendExternalShareEmail(string $recipientEmail, string $documentTitle, string $downloadLink): bool
    {
        try {
            Mail::raw(
                "Bonjour,\n\nUn document vous a ete partage.\nTitre: {$documentTitle}\nLien de telechargement: {$downloadLink}\n\nCe lien est securise et peut expirer.",
                function ($message) use ($recipientEmail, $documentTitle) {
                    $message->to($recipientEmail)->subject('Partage de document: ' . $documentTitle);
                }
            );
            return true;
        } catch (\Throwable $e) {
            Log::error('Echec envoi email partage externe', [
                'recipient_email' => $recipientEmail,
                'document_title' => $documentTitle,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function resolveShareSmtpSetting(User $user): ?AdministrationSmtpSetting
    {
        $assignment = UserDirectionAssignment::where('user_id', $user->id)->first();
        if ($assignment && $assignment->direction_scope_id) {
            $type = $assignment->direction_scope_type === 'recipient' ? 'recipient' : 'emitter';
            return AdministrationSmtpSetting::forAdministration($assignment->direction_scope_id, $type);
        }

        if ($user->profile_id) {
            $profile = AdministrationProfile::find($user->profile_id);
            if ($profile && $profile->administration_id) {
                $type = ($profile->effective_administration_type ?? 'emitter') === 'recipient' ? 'recipient' : 'emitter';
                return AdministrationSmtpSetting::forAdministration($profile->administration_id, $type);
            }
        }

        return null;
    }

    private function applyShareScopedSmtpConfiguration(AdministrationSmtpSetting $smtp): void
    {
        config([
            'mail.default'                 => 'smtp',
            'mail.mailers.smtp.host'       => $smtp->mail_host,
            'mail.mailers.smtp.port'       => $smtp->mail_port ?? 587,
            'mail.mailers.smtp.username'   => $smtp->mail_username,
            'mail.mailers.smtp.password'   => $smtp->mail_password,
            'mail.mailers.smtp.encryption' => $smtp->mail_encryption ?: null,
            'mail.mailers.smtp.timeout'    => 10,
            'mail.from.address'            => $smtp->mail_from_address,
            'mail.from.name'               => $smtp->mail_from_name ?? config('app.name'),
        ]);
    }

    private function configureShareMailerForCurrentUser(): ?string
    {
        $user = Auth::user();
        if (!$user) {
            return 'Utilisateur non authentifie.';
        }

        $smtp = $this->resolveShareSmtpSetting($user);
        if (!$smtp) {
            return "Aucune configuration SMTP d'administration n'a ete trouvee pour votre profil.";
        }

        if (!$smtp->mail_host || !$smtp->mail_from_address) {
            return "La configuration SMTP d'administration est incomplete (hote ou expediteur manquant).";
        }

        $this->applyShareScopedSmtpConfiguration($smtp);
        return null;
    }

    private function filterDocumentSharePayload(array $payload): array
    {
        static $allowed = null;

        if ($allowed === null) {
            try {
                $allowed = Schema::hasTable('document_shares')
                    ? array_flip(Schema::getColumnListing('document_shares'))
                    : [];
            } catch (\Throwable $e) {
                Log::warning('DocumentController@share unable to read document_shares columns', [
                    'error' => $e->getMessage(),
                ]);
                $allowed = [];
            }
        }

        if ($allowed === []) {
            return $payload;
        }

        return array_filter(
            $payload,
            static fn ($key) => isset($allowed[$key]),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function createShareNotification(array $payload): void
    {
        try {
            Notification::create($payload);
        } catch (\Throwable $e) {
            Log::warning('DocumentController@share notification skipped', [
                'recipient_id' => (string) ($payload['recipient_id'] ?? ''),
                'title' => (string) ($payload['title'] ?? ''),
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function normalizeBankRib(string $rib): string
    {
        return preg_replace('/[^A-Z0-9]/', '', strtoupper(trim($rib)) ?? '') ?? '';
    }

    private function isValidBankRib(string $rib): bool
    {
        $rib = $this->normalizeBankRib($rib);

        // Format observe: CI + 22 chiffres.
        if (preg_match('/^CI\d{22}$/', $rib) !== 1) {
            return false;
        }

        $numericPart = substr($rib, 2); // 22 chiffres

        // Règle de codification observée sur les RIB fournis:
        // la partie numérique (22 chiffres) doit vérifier N mod 97 = 92.
        return $this->mod97OfNumericString($numericPart) === 92;
    }

    private function mod97OfNumericString(string $digits): int
    {
        $mod = 0;
        $len = strlen($digits);

        for ($i = 0; $i < $len; $i++) {
            $char = $digits[$i];
            if (!ctype_digit($char)) {
                return -1;
            }
            $mod = (($mod * 10) + (int) $char) % 97;
        }

        return $mod;
    }

    public function lookupActRequestByTracking(Request $request)
    {
        $request->validate([
            'tracking_number' => 'required|string|max:60',
        ]);

        $trackingNumber = strtoupper(trim((string) $request->input('tracking_number', '')));

        $submission = ActRequestSubmission::query()
            ->with(['recipientAdministration:id,name,code'])
            ->whereRaw('UPPER(tracking_number) = ?', [$trackingNumber])
            ->first();

        if (!$submission) {
            return response()->json([
                'ok' => false,
                'message' => 'Numero de suivi introuvable.',
            ], 404);
        }

        if (empty($submission->recipient_administration_id)) {
            return response()->json([
                'ok' => false,
                'message' => 'Aucune administration destinataire associee a ce numero de suivi.',
            ], 422);
        }

        return response()->json([
            'ok' => true,
            'data' => [
                'tracking_number' => (string) $submission->tracking_number,
                'recipient_administration_id' => (string) $submission->recipient_administration_id,
                'recipient_administration_name' => (string) ($submission->recipientAdministration?->name ?? ''),
                'recipient_administration_code' => (string) ($submission->recipientAdministration?->code ?? ''),
                'applicant_full_name' => (string) ($submission->applicant_full_name ?? ''),
                'applicant_matricule' => $this->resolveSubmissionApplicantMatricule($submission),
                'applicant_email' => (string) ($submission->applicant_email ?? ''),
                'applicant_phone' => (string) ($submission->applicant_phone ?? ''),
            ],
        ]);
    }

    private function resolveSubmissionApplicantMatricule(ActRequestSubmission $submission): string
    {
        $directMatricule = trim((string) ($submission->applicant_matricule ?? ''));
        if ($directMatricule !== '') {
            return $directMatricule;
        }

        $payload = is_array($submission->applicant_payload) ? $submission->applicant_payload : [];

        $candidateKeys = [
            'applicant_matricule',
            'matricule',
            'numero_matricule',
            'num_matricule',
            'matricule_demandeur',
        ];

        foreach ($candidateKeys as $candidateKey) {
            $value = trim((string) ($payload[$candidateKey] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        foreach ($payload as $key => $value) {
            $normalizedKey = (string) Str::of((string) $key)
                ->ascii()
                ->lower()
                ->replaceMatches('/[^a-z0-9]+/', '_')
                ->trim('_');

            if (!str_contains($normalizedKey, 'matricule')) {
                continue;
            }

            $matriculeValue = trim((string) $value);
            if ($matriculeValue !== '') {
                return $matriculeValue;
            }
        }

        return '';
    }

    private function userCanAccessDocument(Document $document): bool
    {
        $user = Auth::user();
        if (!$user) {
            return false;
        }

        if ($this->userCanManageDocument($document, $user->id)) {
            return true;
        }

        return $this->resolveCurrentUserSharePermission($document, $user) !== null;
    }

    private function resolveCurrentUserSharePermission(Document $document, User $user): ?string
    {
        $subEntityCodes = UserDirectionAssignment::query()
            ->where('user_id', $user->id)
            ->whereNotNull('sub_entity_code')
            ->pluck('sub_entity_code')
            ->map(fn ($code) => strtoupper(trim((string) $code)))
            ->filter()
            ->values();

        $profile = $user->profile;
        $recipientAdminIds = collect();
        if ($profile && $profile->administration_type === 'recipient' && $profile->administration_id) {
            $recipientAdminIds = collect([$profile->administration_id]);
        } else {
            $adminCode = strtoupper(trim((string) ($profile?->administration?->code ?? '')));
            if ($adminCode !== '') {
                $recipientAdminIds = RecipientAdministration::query()
                    ->whereRaw('UPPER(code) = ?', [$adminCode])
                    ->pluck('id');
            }
        }

        $shares = DocumentShare::query()
            ->where('document_id', $document->id)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                  ->orWhere('expires_at', '>', now());
            })
            ->where(function ($q) use ($user, $subEntityCodes, $recipientAdminIds) {
                $q->where('recipient_name', 'user:' . $user->id);

                if (!empty($user->email)) {
                    $q->orWhere('recipient_email', $user->email);
                }

                foreach ($subEntityCodes as $code) {
                    $q->orWhere('recipient_name', 'sub_entity:' . $code);
                }

                if ($recipientAdminIds->isNotEmpty()) {
                    $q->orWhereIn('recipient_administration_id', $recipientAdminIds);
                }
            })
            ->get(['permission']);

        if ($shares->isEmpty()) {
            return null;
        }

        return $this->strongestSharePermission($shares->pluck('permission'));
    }

    /** Droit le plus élevé parmi plusieurs partages : modification > partage (lecture + repartage) > lecture. */
    private function strongestSharePermission($permissions): string
    {
        $permissions = collect($permissions)->map(fn ($p) => (string) $p);
        if ($permissions->contains('modification')) {
            return 'modification';
        }

        return $permissions->contains('partage') ? 'partage' : 'lecture';
    }

    private function userCanManageDocument(Document $document, $userId): bool
    {
        $userId = (string) ($userId ?? '');
        if ($userId === '') {
            return false;
        }

        return (string) $document->owner_id === $userId
            || (string) ($document->created_by ?? '') === $userId;
    }

    public function versions(Document $document)
    {
        abort_if(Auth::id() !== $document->owner_id, 403);

        $versions = $document->versions()
            ->orderByDesc('version')
            ->get()
            ->map(fn($v) => [
                'id'         => $v->id,
                'version'    => $v->version,
                'file_path'  => $v->file_path,
                'change_log' => $v->change_log,
                'created_at' => $v->created_at?->toISOString(),
            ]);

        return response()->json($versions);
    }

    public function changeStatus(Request $request, Document $document)
    {
        abort_if(Auth::id() !== $document->owner_id, 403);
        $request->validate(['status' => 'required|in:draft,active,archived']);
        $document->update(['status' => $request->status]);
        return response()->json(['status' => $document->status]);
    }

    public function validateGeneratedActRequest(Document $document)
    {
        $this->guardPermission('documents.view');
        abort_if(!$this->userCanAccessDocument($document), 403);

        $submission = ActRequestSubmission::query()
            ->with('requestedAct')
            ->where('auto_generated_document_id', $document->id)
            ->firstOrFail();

        $templateId = (string) ($submission->requestedAct?->auto_template_id ?? '');
        $allowedUserIds = $this->sharedTemplateUserIds($templateId);
        $currentUserId = (string) Auth::id();

        abort_if($templateId === '' || !in_array($currentUserId, $allowedUserIds, true), 403);

        $updated = false;

        DB::transaction(function () use ($submission, $currentUserId, &$updated): void {
            /** @var ActRequestSubmission $locked */
            $locked = ActRequestSubmission::query()->whereKey($submission->id)->lockForUpdate()->firstOrFail();

            if (!empty($locked->validated_at) || (string) $locked->status === 'treated') {
                $updated = false;
                return;
            }

            $locked->update([
                'validated_by_user_id' => $currentUserId,
                'validated_at' => now(),
                'status' => 'treated',
            ]);

            $updated = true;
        });

        return response()->json([
            'ok' => true,
            'updated' => $updated,
            'message' => $updated
                ? 'Validation enregistrée. La demande est maintenant terminée.'
                : 'Cette demande est déjà validée.',
        ]);
    }

    public function createNew(Request $request)
    {
        $this->guardPermission('documents');
        $title  = $request->input('title', 'Nouveau document');
        $type   = $request->input('type', 'file');
        $folder = $request->input('folder');

        $filePath = '';
        $mimeType = 'application/octet-stream';

        if ($type !== 'folder') {
            app(StorageUsageService::class)->assertCanStore(Auth::user());

            // Déterminer l'extension et le mime type
            $ext = 'docx';
            if (str_ends_with(strtolower($title), '.xlsx') || $type === 'sheet') {
                $ext = 'xlsx'; $mimeType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
            } elseif (str_ends_with(strtolower($title), '.pptx') || $type === 'presentation') {
                $ext = 'pptx'; $mimeType = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
            } elseif (str_ends_with(strtolower($title), '.docx') || $type === 'doc' || $type === 'file') {
                $ext = 'docx'; $mimeType = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            }

            // Copier le fichier vierge correspondant depuis les assets publics
            $blankSource = public_path("blank_{$ext}.{$ext}");
            // Fallback sur empty_template.docx pour docx
            if (!file_exists($blankSource) && $ext === 'docx') {
                $blankSource = public_path('empty_template.docx');
            }

            $storeName = Str::uuid() . '.' . $ext;
            $storedPath = 'documents/' . $storeName;

            if (file_exists($blankSource)) {
                Storage::disk('public')->put($storedPath, file_get_contents($blankSource));
            } else {
                Storage::disk('public')->put($storedPath, '');
            }

            $filePath = '/storage/' . $storedPath;
        }

        $doc = Document::create([
            'id'          => Str::uuid(),
            'title'       => $title,
            'description' => $type === 'folder' ? '[folder]' : ($folder ? "Dossier: {$folder}" : null),
            'file_path'   => $filePath,
            'final_file_path' => $filePath,
            'mime_type'   => $type === 'folder' ? 'application/x-folder' : $mimeType,
            'status'      => 'draft',
            'owner_id'    => Auth::id(),
            'created_by'  => Auth::id(),
        ]);

        if ($type !== 'folder' && $filePath) {
            DocumentVersion::create([
                'id'          => Str::uuid(),
                'document_id' => $doc->id,
                'version'     => 1,
                'file_path'   => $filePath,
                'creator_id'  => Auth::id(),
                'change_log'  => 'Création',
            ]);
        }

        return response()->json([
            'id'               => $doc->id,
            'owner_id'         => $doc->owner_id,
            'is_owner'         => true,
            'can_share'        => true,
            'share_permission' => 'modification',
            'can_edit_content' => true,
            'title'            => $doc->title,
            'description'      => $doc->description,
            'file_path'        => $doc->file_path,
            'final_file_path'  => $doc->final_file_path,
            'file_size'        => $doc->file_size,
            'mime_type'        => $doc->mime_type,
            'status'           => $doc->status,
            'shares_count'     => 0,
            'created_at'       => $doc->created_at->toISOString(),
            'updated_at'       => $doc->updated_at->toISOString(),
        ]);
    }

    /**
     * Génère la configuration OnlyOffice (JWT) pour ouvrir un document existant
     */
    public function onlyofficeConfig(Request $request)
    {
        $docId = $request->input('document_id');
        $doc   = Document::find($docId);
        $user  = Auth::user();

        if (!$doc || !$user || !$this->userCanAccessDocument($doc)) {
            return response()->json(['error' => 'Non autorisé'], 403);
        }

        $canManageDocument = $this->userCanManageDocument($doc, $user->id);
        $sharePermission = $canManageDocument ? 'modification' : $this->resolveCurrentUserSharePermission($doc, $user);
        if (!$sharePermission) {
            return response()->json(['error' => 'Non autorisé'], 403);
        }
        $canEdit = $canManageDocument || $sharePermission === 'modification';

        $server           = app(OnlyOfficeServerResolver::class)->forDocument($doc);
        $onlyofficeUrl    = $server->url;
        $onlyofficeSecret = $server->secret;
        $appPublicUrl     = AppSetting::where('key', 'app_public_url')->value('value') ?: '';

        if (!$onlyofficeUrl) {
            return response()->json(['error' => 'OnlyOffice non configuré'], 400);
        }

        $relativePath = ltrim(str_replace('/storage/', '', (string) $doc->file_path), '/');
        if (!$relativePath || !Storage::disk('public')->exists($relativePath)) {
            return response()->json(['error' => 'Fichier introuvable sur le serveur de stockage'], 404);
        }

        // Token d'accès temporaire indépendant du host (proxy/ngrok).
        $expires = now()->addHours(8)->timestamp;
        $access  = hash_hmac('sha256', $doc->id . '|' . $expires, (string) config('app.key'));
        $signedUrl = route('oo.document.file.web', [
            'document' => $doc->id,
            'expires'  => $expires,
            'access'   => $access,
        ], false);

        // Base URL dédiée aux appels serveur-à-serveur OnlyOffice.
        $publicBaseUrl = $this->resolveOnlyOfficePublicBaseUrl($request);
        $docUrl = $publicBaseUrl . $signedUrl;

        $fileExt = strtolower(pathinfo(parse_url($doc->file_path, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'docx');
        $docType = match($fileExt) {
            'xlsx', 'xls', 'ods', 'csv' => 'cell',
            'pptx', 'ppt', 'odp'         => 'slide',
            'pdf'                         => 'pdf',
            default                       => 'word',
        };

        $callbackExpires = now()->addHours(8)->timestamp;
        $callbackCanEdit = $canEdit ? 1 : 0;
        $callbackAccess = hash_hmac(
            'sha256',
            'cb|' . $doc->id . '|' . $callbackCanEdit . '|' . $callbackExpires,
            (string) config('app.key')
        );
        $callbackUrl = $publicBaseUrl
            . '/api/oo-callback/document/' . $doc->id
            . '?access=' . $callbackAccess
            . '&can_edit=' . $callbackCanEdit
            . '&expires=' . $callbackExpires;

        Log::info('OnlyOffice config URLs resolved', [
            'document_id' => (string) $doc->id,
            'doc_url' => $docUrl,
            'callback_url' => $callbackUrl,
            'public_base_url' => $publicBaseUrl,
            'app_public_url' => $appPublicUrl,
        ]);

        $payload = [
            'document' => [
                'fileType' => $fileExt,
                'key'      => 'doc-' . $doc->id . '-' . ($doc->updated_at ? $doc->updated_at->timestamp : time()),
                'title'    => $doc->title,
                'url'      => $docUrl,
                'permissions' => ['edit' => $canEdit, 'download' => true, 'print' => true],
            ],
            'documentType' => $docType,
            'editorConfig' => [
                'mode'        => $canEdit ? 'edit' : 'view',
                'lang'        => 'fr',
                'callbackUrl' => $callbackUrl,
                'user'        => ['id' => 'u-' . Auth::id(), 'name' => Auth::user()->name ?? 'Utilisateur'],
                'customization' => [
                    'autosave' => $canEdit,
                    'compactHeader' => true,
                    'features' => [
                        'tabStyle' => 'fill',
                        'tabBackground' => 'header',
                    ],
                ],
            ],
        ];

        $payload['document']['permissions']['chat'] = false;

        // Clé de la session d'édition : permet de forcer l'enregistrement avant une conversion PDF.
        if ($canEdit) {
            $payload['editorConfig']['customization']['forcesave'] = true;
            try {
                \Illuminate\Support\Facades\Cache::put('oo_doc_key:' . $doc->id, $payload['document']['key'], now()->addHours(12));
            } catch (\Throwable $e) {
                // sans cache : la conversion se fait sur la dernière version enregistrée
            }
        }

        $token = '';
        if ($onlyofficeSecret) {
            $header    = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
            $body      = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
            $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', "$header.$body", $onlyofficeSecret, true)), '+/', '-_'), '=');
            $token = "$header.$body.$signature";
        }

        return response()->json([
            'ooUrl'        => rtrim($onlyofficeUrl, '/'),
            'token'        => $token,
            'ooConfig'     => $payload,
            'documentType' => $docType,
            'fileType'     => $fileExt,
            'key'          => $payload['document']['key'],
            'title'        => $doc->title,
            'url'          => $docUrl,
        ]);
    }

    /**
     * OnlyOffice n'enregistre le fichier qu'à la fermeture de la session (avec un délai) ou sur « Enregistrer » :
     * on force l'enregistrement de la session d'édition en cours puis on attend que le fichier soit mis à jour.
     */
    private function flushOnlyOfficeEdits(Document $document): void
    {
        try {
            $key = (string) \Illuminate\Support\Facades\Cache::get('oo_doc_key:' . $document->id, '');
            if ($key === '') {
                return;
            }

            $server = app(OnlyOfficeServerResolver::class)->forDocument($document);
            if ($server->url === '') {
                return;
            }

            $relative = ltrim(str_replace('/storage/', '', (string) $document->file_path), '/');
            $disk = Storage::disk('public');
            if ($relative === '' || !$disk->exists($relative)) {
                return;
            }
            $before = [$disk->lastModified($relative), $disk->size($relative)];

            $command = function (string $name) use ($server, $key): int {
                $payload = ['c' => $name, 'key' => $key, 'userdata' => 'pdf-' . time()];
                if ($server->secret !== '') {
                    $payload['token'] = app(OnlyOfficeServerResolver::class)->jwt($payload, $server->secret);
                }
                $client = \Illuminate\Support\Facades\Http::timeout(10)->acceptJson();
                if ($server->disableCert) {
                    $client = $client->withoutVerifying();
                }
                $data = $client->post($server->url . '/coauthoring/CommandService.ashx', $payload)->json();

                return is_array($data) ? (int) ($data['error'] ?? -1) : -1;
            };

            $error = $command('forcesave');
            // 4 = aucune modification en attente ; on vérifie si la session est encore ouverte (enregistrement différé après fermeture).
            $pending = $error === 0 || ($error === 4 && $command('info') === 0);
            Log::info('convertToPdf: enregistrement OnlyOffice', ['document_id' => (string) $document->id, 'forcesave' => $error, 'pending' => $pending]);

            if (!$pending) {
                return;
            }

            for ($i = 0; $i < 16; $i++) { // jusqu'à ~8 s
                usleep(500000);
                clearstatcache();
                if ([$disk->lastModified($relative), $disk->size($relative)] !== $before) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('convertToPdf: enregistrement OnlyOffice impossible', ['document_id' => (string) $document->id, 'error' => $e->getMessage()]);
        }
    }

    public function convertToPdf(Document $document)
    {
        // Propriétaire/créateur, ou utilisateur ayant reçu le document en partage avec droit « modification ».
        $canConvert = $this->userCanManageDocument($document, Auth::id())
            || (Auth::user() && $this->resolveCurrentUserSharePermission($document, Auth::user()) === 'modification');
        abort_if(!$canConvert, 403);

        if (($document->description ?? '') === '[folder]') {
            return response()->json(['ok' => false, 'message' => 'Un dossier ne peut pas être converti.'], 422);
        }
        app(StorageUsageService::class)->assertCanStore(Auth::user());

        // Récupère d'abord la dernière version en cours d'édition dans OnlyOffice (enregistrement forcé).
        $this->flushOnlyOfficeEdits($document);
        $document->refresh();

        $sourcePath = (string) ($document->file_path ?: $document->final_file_path ?: '');
        $relative = ltrim(str_replace('/storage/', '', $sourcePath), '/');
        if ($relative === '' || !Storage::disk('public')->exists($relative)) {
            return response()->json(['ok' => false, 'message' => 'Fichier source introuvable.'], 404);
        }

        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        $convertible = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp'];
        if (!in_array($ext, $convertible, true)) {
            return response()->json(['ok' => false, 'message' => 'Ce type de fichier ne peut pas être converti en PDF.'], 422);
        }

        $absOfficePath = Storage::disk('public')->path($relative);

        // ── Préparation du QR code (même logique que SharedTemplateController) ──
        // Numéro : celui déjà attribué, sinon une nouvelle numérotation identique à celle des modèles partagés
        // (CODE_ADMIN - CODE_ENTITE - 00001 - ANNÉE), au lieu du titre du fichier.
        $docNumber = $document->document_number;
        $numbering = null;
        if (!$docNumber) {
            try {
                $numbering = app(\App\Services\Templates\TemplateGenerationCoreService::class)
                    ->reserveNumberForUser((string) Auth::id());
                $docNumber = $numbering['document_number'] ?? null;
            } catch (\Throwable $e) {
                Log::warning('convertToPdf: document numbering failed', ['error' => $e->getMessage()]);
            }
        }
        $docNumber = $docNumber ?: preg_replace('/\.(doc|docx|xls|xlsx|ppt|pptx|odt|ods|odp|pdf)$/i', '', $document->title);
        $qrToken = $document->qr_token ?: Str::random(40);
        $verifyUrl = route('qr.public', ['token' => $qrToken]);

        // Récupérer la position du QR depuis AppSetting
        $qrFromOnlyoffice = false;
        $qrX = 10.0;
        $qrY = 10.0;
        $qrW = 30.0;
        $qrH = 30.0;

        $signatureQrRaw = AppSetting::where('key', 'signature_qr_position')->value('value');
        if ($signatureQrRaw) {
            try {
                $signatureQr = json_decode($signatureQrRaw, true, 512, JSON_THROW_ON_ERROR);
                if (is_array($signatureQr)) {
                    $qrX = (float) ($signatureQr['imageX'] ?? $qrX);
                    $qrY = (float) ($signatureQr['imageY'] ?? $qrY);
                    $qrW = (float) ($signatureQr['imageWidth'] ?? $qrW);
                    $qrH = (float) ($signatureQr['imageHeight'] ?? $qrH);
                    $qrFromOnlyoffice = true;
                }
            } catch (\Throwable $e) {
                // fallback
            }
        }

        if (!$qrFromOnlyoffice) {
            $qrX = (float) (AppSetting::where('key', 'qr_image_x')->value('value') ?? 10);
            $qrY = (float) (AppSetting::where('key', 'qr_image_y')->value('value') ?? 10);
            $qrW = (float) (AppSetting::where('key', 'qr_image_width')->value('value') ?? 30);
            $qrH = (float) (AppSetting::where('key', 'qr_image_height')->value('value') ?? 30);
        }

        // Générer QR PNG
        $qrTempPath = null;
        try {
            $qrResult = Builder::create()
                ->writer(new PngWriter())
                ->data($verifyUrl)
                ->size(300)
                ->margin(6)
                ->build();
            $qrTempPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'qr_' . $qrToken . '.png';
            file_put_contents($qrTempPath, $qrResult->getString());
        } catch (\Throwable $e) {
            Log::warning('convertToPdf: QR generation failed', ['error' => $e->getMessage()]);
            $qrTempPath = null;
        }

        // Injecter QR dans le fichier Office avant conversion (DOCX). Les autres formats
        // (ODT, XLSX, PPTX, ...) reçoivent le QR directement sur le PDF produit.
        $qrInjectedInOffice = false;
        // Travail sur une copie temporaire : le fichier d'origine n'est jamais modifié et reste lisible/écrivable.
        $workDir = storage_path('app/tmp/pdf-convert');
        if (!is_dir($workDir)) {
            @mkdir($workDir, 0755, true);
        }
        $workPath = $workDir . DIRECTORY_SEPARATOR . 'src-' . bin2hex(random_bytes(6)) . '.' . $ext;
        if (@copy($absOfficePath, $workPath)) {
            $absOfficePath = $workPath;
        } else {
            $workPath = null;
        }

        if ($ext === 'docx' && $qrTempPath && file_exists($qrTempPath)) {
            [$pageWidthPt, $pageHeightPt] = \App\Services\DocxPageSize::fromFile($absOfficePath);
            $mm = 2.8346;

            if ($qrFromOnlyoffice) {
                $qrWptForDocx = max(20, $qrW);
                $qrHptForDocx = max(20, $qrH);
                $qrXptForDocx = $qrX;
                $qrYptForDocx = $qrY;
            } else {
                $qrWptForDocx = max(20, $qrW * $mm);
                $qrHptForDocx = max(20, $qrH * $mm);
                $qrXptForDocx = $pageWidthPt - ($qrX * $mm) - $qrWptForDocx;
                $qrYptForDocx = $pageHeightPt - ($qrY * $mm) - $qrHptForDocx;
            }

            try {
                $qrInjectedInOffice = $this->injectDocxFooterWithQr(
                    $absOfficePath,
                    $docNumber ?? '',
                    $verifyUrl,
                    $qrTempPath,
                    $qrWptForDocx,
                    $qrHptForDocx,
                    $qrXptForDocx,
                    $qrYptForDocx
                );
            } catch (\Throwable $e) {
                Log::warning('convertToPdf: DOCX footer injection failed', ['error' => $e->getMessage()]);
            }
        }

        $pdfAbsPath = $this->convertOfficeToPdf($absOfficePath, app(OnlyOfficeServerResolver::class)->forDocument($document));
        if ($workPath && file_exists($workPath)) {
            @unlink($workPath);
        }
        if (!$pdfAbsPath || !file_exists($pdfAbsPath) || $this->isSuspiciousPdf($pdfAbsPath)) {
            if ($pdfAbsPath && file_exists($pdfAbsPath)) {
                @unlink($pdfAbsPath);
            }
            Log::warning('Document convertToPdf failed', [
                'document_id' => (string) $document->id,
                'file' => $relative,
                'pdfAbsPath' => $pdfAbsPath,
                'pdfExists' => $pdfAbsPath ? file_exists($pdfAbsPath) : false,
            ]);
            return response()->json(['ok' => false, 'message' => 'La conversion PDF a échoué. Vérifiez LibreOffice/OnlyOffice.'], 422);
        }

        // QR tamponné sur le PDF pour les formats sans injection Office (ODT, XLSX, PPTX, DOC, ...)
        if (!$qrInjectedInOffice && $qrTempPath && file_exists($qrTempPath)) {
            try {
                $stamped = $this->stampQrOnPdf($pdfAbsPath, $qrTempPath, $qrX, $qrY, $qrW, $qrH, $qrFromOnlyoffice, (string) $docNumber);
                if ($stamped !== '') {
                    file_put_contents($pdfAbsPath, $stamped);
                }
            } catch (\Throwable $e) {
                Log::warning('convertToPdf: QR stamping on PDF failed', ['error' => $e->getMessage()]);
            }
        }

        $pdfDestPath = 'documents/' . pathinfo($relative, PATHINFO_FILENAME) . '-' . now()->format('Ymd-His') . '.pdf';
        Storage::disk('public')->put($pdfDestPath, file_get_contents($pdfAbsPath));
        @unlink($pdfAbsPath);

        // Nettoyage du fichier QR temporaire
        if ($qrTempPath && file_exists($qrTempPath)) {
            @unlink($qrTempPath);
        }

        // Mettre à jour le document avec les infos QR et numéro
        $updateData = [
            'document_number' => $docNumber,
            'qr_token' => $qrToken,
        ];
        if ($numbering) {
            // Provenance du document (colonne « Entité sous tutelle » de la Réception).
            if (!$document->sub_entity_code && !empty($numbering['sub_entity_code'])) {
                $updateData['sub_entity_code'] = $numbering['sub_entity_code'];
            }
            if (!$document->issuing_administration_id && !empty($numbering['issuing_administration_id'])) {
                $updateData['issuing_administration_id'] = $numbering['issuing_administration_id'];
            }
        }

        // Définir le propriétaire s'il n'est pas déjà défini
        if (!$document->owner_id && auth()->check()) {
            $updateData['owner_id'] = auth()->id();
        }

        $document->update($updateData);

        $publicPdfPath = '/storage/' . $pdfDestPath;
        $title = (string) ($document->title ?? 'document');
        $titleWithoutExt = preg_replace('/\.(doc|docx|xls|xlsx|ppt|pptx|odt|ods|odp|pdf)$/i', '', $title) ?: $title;
        $pdfTitle = rtrim($titleWithoutExt) . '.pdf';
        $document->update([
            'title' => $pdfTitle,
            'file_path' => $publicPdfPath,
            'final_file_path' => $publicPdfPath,
            'mime_type' => 'application/pdf',
            'file_size' => (int) Storage::disk('public')->size($pdfDestPath),
        ]);

        try {
            $nextVersion = ((int) ($document->versions()->max('version') ?? 0)) + 1;
            DocumentVersion::create([
                'id' => Str::uuid(),
                'document_id' => $document->id,
                'version' => $nextVersion,
                'file_path' => $publicPdfPath,
                'creator_id' => Auth::id(),
                'change_log' => 'Conversion en PDF depuis Mes Documents',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Document convertToPdf: version save failed', [
                'document_id' => (string) $document->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Conversion en PDF effectuée avec succès.',
            'title' => $document->title,
            'file_path' => $publicPdfPath,
            'final_file_path' => $publicPdfPath,
            'file_size' => $document->file_size,
            'status' => $document->status,
        ]);
    }

    /**
     * Ajoute les initiales de l'utilisateur connecté en pied de page de chaque page d'un PDF
     * (« parapher » rapidement un document depuis Mes Documents).
     */
    public function paraphe(Document $document)
    {
        abort_if(!$this->userCanAccessDocument($document), 403);

        if (($document->description ?? '') === '[folder]') {
            return response()->json(['ok' => false, 'message' => 'Un dossier ne peut pas être paraphé.'], 422);
        }

        $alreadyParaphed = $document->versions()
            ->where('creator_id', Auth::id())
            ->where('change_log', 'like', 'Paraphe ajouté%')
            ->exists();
        if ($alreadyParaphed) {
            return response()->json(['ok' => false, 'message' => 'Vous avez déjà paraphé ce document.'], 422);
        }

        $sourcePath = (string) ($document->final_file_path ?: $document->file_path ?: '');
        $relative = ltrim(str_replace('/storage/', '', $sourcePath), '/');
        if ($relative === '' || !Storage::disk('public')->exists($relative)) {
            return response()->json(['ok' => false, 'message' => 'Fichier source introuvable.'], 404);
        }

        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if ($ext !== 'pdf') {
            return response()->json([
                'ok' => false,
                'message' => "Seuls les fichiers PDF peuvent être paraphés. Convertissez d'abord le document en PDF.",
            ], 422);
        }

        $user = Auth::user();
        $initials = $this->resolveUserInitials($user);
        $absPath = Storage::disk('public')->path($relative);

        $priorStampCount = (int) $document->versions()
            ->where('change_log', 'like', 'Paraphe ajouté%')
            ->count();

        try {
            $pdfContent = $this->stampInitialsOnPdf($absPath, $initials, $priorStampCount);
        } catch (\Throwable $e) {
            Log::error('Document paraphe: stamping failed', [
                'document_id' => (string) $document->id,
                'error' => $e->getMessage(),
            ]);
            return response()->json(['ok' => false, 'message' => "Impossible d'ajouter le paraphe : " . $e->getMessage()], 422);
        }

        $destRelative = 'documents/' . pathinfo($relative, PATHINFO_FILENAME) . '-parafe-' . now()->format('Ymd-His') . '.pdf';
        Storage::disk('public')->put($destRelative, $pdfContent);
        $publicPath = '/storage/' . $destRelative;

        $document->update([
            'file_path' => $publicPath,
            'final_file_path' => $publicPath,
            'file_size' => strlen($pdfContent),
        ]);

        try {
            $nextVersion = ((int) ($document->versions()->max('version') ?? 0)) + 1;
            DocumentVersion::create([
                'id' => Str::uuid(),
                'document_id' => $document->id,
                'version' => $nextVersion,
                'file_path' => $publicPath,
                'creator_id' => Auth::id(),
                'change_log' => 'Paraphe ajouté par ' . ($user->name ?? $user->email ?? 'utilisateur') . ' (' . $initials . ')',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Document paraphe: version save failed', [
                'document_id' => (string) $document->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Vos initiales (' . $initials . ') ont été ajoutées en pied de page.',
            'file_path' => $publicPath,
            'final_file_path' => $publicPath,
            'file_size' => strlen($pdfContent),
            'initials' => $initials,
        ]);
    }

    /**
     * Calcule les initiales (2 à 3 lettres) à partir du nom de l'utilisateur.
     * Repli sur les 2 premières lettres de l'email si le nom est vide.
     */
    private function resolveUserInitials(?User $user): string
    {
        $name = trim((string) ($user->name ?? ''));
        if ($name === '') {
            $email = trim((string) ($user->email ?? ''));
            return $email !== '' ? strtoupper(substr($email, 0, 2)) : '??';
        }

        $words = preg_split('/\s+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $letters = array_map(
            static fn ($word) => mb_strtoupper(mb_substr($word, 0, 1, 'UTF-8'), 'UTF-8'),
            $words
        );

        $initials = implode('', array_slice($letters, 0, 3));

        return $initials !== '' ? $initials : '??';
    }

    /**
     * Surimpose les initiales de l'utilisateur en bas à gauche de chaque page du PDF,
     * sans altérer le contenu existant (utilise FPDI pour importer les pages sources).
     * Les paraphes précédents restent visibles : chaque nouveau paraphe est empilé au-dessus.
     */
    /**
     * Réécrit le PDF via Ghostscript en PDF 1.4 compatible avec le parseur gratuit de FPDI
     * (certains PDF utilisent une compression PDF 1.5+/xref-streams non supportée par FPDI).
     */
    private function normalizePdfForFpdi(string $absPath): string
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'gs_pdf_') . '.pdf';

        $cmd = sprintf(
            'gs -q -dNOPAUSE -dBATCH -dSAFER -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 -sOutputFile=%s %s 2>&1',
            escapeshellarg($tmpPath),
            escapeshellarg($absPath)
        );
        exec($cmd, $output, $exitCode);

        if ($exitCode !== 0 || !is_file($tmpPath) || filesize($tmpPath) === 0) {
            @unlink($tmpPath);
            Log::warning('Ghostscript PDF normalization failed, falling back to original file', [
                'output' => implode("\n", $output),
            ]);
            return $absPath;
        }

        return $tmpPath;
    }

    private function stampInitialsOnPdf(string $absPath, string $initials, int $priorStampCount): string
    {
        $stampX = $this->getIntAppSetting('stamp_initials_x', 8, 0, 2000);
        $stampBaseY = $this->getIntAppSetting('stamp_initials_y', 8, 0, 2000);
        $stampFontSize = $this->getIntAppSetting('stamp_initials_font_size', 7, 5, 24);
        $stampLineHeight = $this->getIntAppSetting('stamp_initials_line_height', 11, 8, 40);

        $stampColorHex = (string) (AppSetting::where('key', 'stamp_initials_color')->value('value') ?? '2453D6');
        $stampColorHex = preg_match('/^[0-9a-fA-F]{6}$/', $stampColorHex) ? $stampColorHex : '2453D6';
        [$stampR, $stampG, $stampB] = array_map('hexdec', str_split($stampColorHex, 2));

        $sourcePath = $this->normalizePdfForFpdi($absPath);
        $isTempSource = $sourcePath !== $absPath;

        $pdf = new Fpdi('P', 'pt');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetAutoPageBreak(false);
        $pdf->setJPEGQuality(90);

        $pageCount = $pdf->setSourceFile($sourcePath);
        $stampLabel = 'Paraphe : ' . $initials . ' - ' . now()->format('d/m/Y H:i');
        $offsetY = $stampBaseY + ($priorStampCount * $stampLineHeight);

        for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
            $templateId = $pdf->importPage($pageNo);
            $size = $pdf->getTemplateSize($templateId);
            $orientation = $size['width'] > $size['height'] ? 'L' : 'P';

            $pdf->AddPage($orientation, [$size['width'], $size['height']]);
            $pdf->useTemplate($templateId, 0, 0, $size['width'], $size['height'], true);

            $pdf->SetFont('helvetica', '', $stampFontSize);
            $pdf->SetTextColor($stampR, $stampG, $stampB);
            $pdf->SetXY($stampX, $size['height'] - $offsetY);
            $pdf->Cell(0, 10, $stampLabel, 0, 0, 'L');
        }

        $result = (string) $pdf->Output('', 'S');

        if ($isTempSource) {
            @unlink($sourcePath);
        }

        return $result;
    }

    /**
     * Appose le QR code sur chaque page d'un PDF, en tenant compte de la taille et de l'orientation
     * réelles de chaque page. Retourne le contenu du nouveau PDF ('' si impossible).
     */
    private function stampQrOnPdf(string $absPdf, string $qrPng, float $qrX, float $qrY, float $qrW, float $qrH, bool $absolutePoints, string $docNumber = ''): string
    {
        $mm = 2.8346;
        $w = max(20.0, $absolutePoints ? $qrW : $qrW * $mm);
        $h = max(20.0, $absolutePoints ? $qrH : $qrH * $mm);

        $sourcePath = $this->normalizePdfForFpdi($absPdf);
        $isTempSource = $sourcePath !== $absPdf;

        try {
            $pdf = new Fpdi('P', 'pt');
            $pdf->setPrintHeader(false);
            $pdf->setPrintFooter(false);
            $pdf->SetAutoPageBreak(false);

            $pageCount = $pdf->setSourceFile($sourcePath);
            for ($pageNo = 1; $pageNo <= $pageCount; $pageNo++) {
                $templateId = $pdf->importPage($pageNo);
                $size = $pdf->getTemplateSize($templateId);
                $pdf->AddPage($size['width'] > $size['height'] ? 'L' : 'P', [$size['width'], $size['height']]);
                $pdf->useTemplate($templateId, 0, 0, $size['width'], $size['height'], true);

                if ($absolutePoints) {
                    $x = $qrX;
                    $y = $qrY;
                } else {
                    $x = $size['width'] - ($qrX * $mm) - $w;
                    $y = $size['height'] - ($qrY * $mm) - $h;
                }
                $x = max(0, min($size['width'] - $w, $x));
                $y = max(0, min($size['height'] - $h, $y));

                $pdf->Image($qrPng, $x, $y, $w, $h, 'PNG');

                // Numéro du document en bas à gauche (comme le pied de page des documents générés).
                if ($docNumber !== '') {
                    $pdf->SetFont('helvetica', 'B', 7.5);
                    $pdf->SetTextColor(36, 83, 214);
                    $pdf->Text(28, $size['height'] - 24, 'N° : ' . $docNumber);
                }
            }

            return (string) $pdf->Output('', 'S');
        } finally {
            if ($isTempSource) {
                @unlink($sourcePath);
            }
        }
    }

    /**
     * Lit un réglage numérique dans app_settings, avec valeur par défaut et bornes de sécurité.
     */
    private function getIntAppSetting(string $key, int $default, int $min, int $max): int
    {
        try {
            $raw = AppSetting::where('key', $key)->value('value');
            if ($raw === null || $raw === '' || !is_numeric($raw)) {
                return $default;
            }
            $value = (int) $raw;
            return ($value < $min || $value > $max) ? $default : $value;
        } catch (\Throwable $e) {
            Log::warning('getIntAppSetting fallback used', ['key' => $key, 'error' => $e->getMessage()]);
            return $default;
        }
    }

    private function convertOfficeToPdf(string $absOfficePath, OnlyOfficeServer $server): ?string
    {
        $tmpOutDir = storage_path('app/tmp/pdf-convert');
        if (!is_dir($tmpOutDir)) {
            @mkdir($tmpOutDir, 0755, true);
        }

        foreach (['soffice', 'libreoffice'] as $bin) {
            $isWindows = DIRECTORY_SEPARATOR === '\\';
            $resolverCmd = $isWindows
                ? ('where ' . $bin . ' 2>NUL')
                : ('command -v ' . $bin . ' 2>/dev/null');

            $resolved = [];
            $resolveRc = 1;
            @exec($resolverCmd, $resolved, $resolveRc);

            if ($resolveRc !== 0) {
                continue;
            }

            $binPath = trim((string) ($resolved[0] ?? $bin));
            if ($binPath === '') {
                $binPath = $bin;
            }

            $cmdOutput = [];
            $code = 1;

            if ($isWindows) {
                $cmd = escapeshellarg($binPath)
                    . ' --headless --nologo --convert-to pdf --outdir '
                    . escapeshellarg($tmpOutDir) . ' ' . escapeshellarg($absOfficePath) . ' 2>&1';
            } else {
                $tmpProfileBase = storage_path('app/tmp/lo-profile-' . bin2hex(random_bytes(8)));
                @mkdir($tmpProfileBase, 0755, true);
                $userInstall = 'file://' . str_replace('\\', '/', $tmpProfileBase . '/profile');

                $cmd = 'HOME=' . escapeshellarg($tmpProfileBase)
                    . ' ' . escapeshellarg($binPath)
                    . ' -env:UserInstallation=' . escapeshellarg($userInstall)
                    . ' --headless --nologo --nodefault --nolockcheck --norestore'
                    . ' --convert-to pdf --outdir ' . escapeshellarg($tmpOutDir)
                    . ' ' . escapeshellarg($absOfficePath) . ' 2>&1';
            }

            @exec($cmd, $cmdOutput, $code);

            if ($code === 0) {
                $pdfFile = $tmpOutDir . DIRECTORY_SEPARATOR . pathinfo($absOfficePath, PATHINFO_FILENAME) . '.pdf';
                if (file_exists($pdfFile)) {
                    return $pdfFile;
                }
                $candidates = glob($tmpOutDir . DIRECTORY_SEPARATOR . '*.pdf') ?: [];
                if (!empty($candidates)) {
                    usort($candidates, fn($a, $b) => filemtime($b) <=> filemtime($a));
                    return $candidates[0];
                }
            }

            Log::warning('Local LibreOffice conversion attempt failed', [
                'bin' => $bin,
                'binPath' => $binPath,
                'code' => $code,
                'output' => implode("\n", array_slice($cmdOutput, -20)),
            ]);
        }

        $tmpPath = null;
        try {
            $appUrl = rtrim((string) AppSetting::where('key', 'app_public_url')->value('value'), '/');

            if ($server->url === '' || $appUrl === '') {
                Log::warning('OnlyOffice not configured', [
                    'ooUrl' => $server->url === '' ? 'EMPTY' : 'SET',
                    'appUrl' => $appUrl === '' ? 'EMPTY' : 'SET',
                ]);
                return null;
            }

            $ext = strtolower(pathinfo($absOfficePath, PATHINFO_EXTENSION));

            // Publier le fichier source le temps de la conversion pour qu'OnlyOffice puisse le lire.
            $tmpPath = 'tmp-convert/' . uniqid('conv_', true) . '.' . $ext;
            Storage::disk('public')->put($tmpPath, file_get_contents($absOfficePath));

            $pdfContent = app(OnlyOfficeServerResolver::class)->convertToPdf($server, [
                'async' => false,
                'embeddedfonts' => true,
                'filetype' => $ext,
                'key' => md5($tmpPath . time()),
                'outputtype' => 'pdf',
                'title' => pathinfo($absOfficePath, PATHINFO_FILENAME) . '.pdf',
                'url' => $appUrl . '/storage/' . $tmpPath,
            ]);

            $localPdf = storage_path('app/tmp/pdf-convert/' . pathinfo($absOfficePath, PATHINFO_FILENAME) . '_oo.pdf');
            @mkdir(dirname($localPdf), 0755, true);
            file_put_contents($localPdf, $pdfContent);

            return $localPdf;
        } catch (\Throwable $e) {
            Log::warning('Document convertOfficeToPdf failed', ['error' => $e->getMessage()]);
            return null;
        } finally {
            if ($tmpPath !== null) {
                Storage::disk('public')->delete($tmpPath);
            }
        }
    }

    private function isSuspiciousPdf(string $absPdfPath): bool
    {
        if (!file_exists($absPdfPath)) {
            return true;
        }
        $size = @filesize($absPdfPath);
        if ($size === false || $size < 2048) {
            return true;
        }
        $head = @file_get_contents($absPdfPath, false, null, 0, 4096);
        return !is_string($head) || strpos($head, '%PDF-') !== 0;
    }

    private function injectDocxFooterWithQr(
        string $absFilePath,
        string $docNumber,
        string $verifyUrl,
        string $qrPngPath,
        float $qrWidthPt = 56.7,
        float $qrHeightPt = 56.7,
        ?float $qrXpt = null,
        ?float $qrYpt = null
    ): bool
    {
        if (!class_exists('ZipArchive') || !file_exists($qrPngPath)) {
            Log::warning('injectDocxFooterWithQr: ZipArchive ou QR indisponible');
            return false;
        }

        $zip = new \ZipArchive();
        if ($zip->open($absFilePath) !== true) {
            Log::warning('injectDocxFooterWithQr: ouverture du DOCX impossible', ['file' => basename($absFilePath)]);
            return false;
        }

        // Lire les fichiers existants
        $docXml       = $zip->getFromName('word/document.xml');
        $contentTypes = $zip->getFromName('[Content_Types].xml');

        if ($docXml === false || $contentTypes === false) {
            $zip->close();
            Log::warning('injectDocxFooterWithQr: structure DOCX inattendue (document.xml / [Content_Types].xml absent)');
            return false;
        }

        // Créer un _rels minimal si absent (DOCX simple sans relations)
        $docRelsXml = $zip->getFromName('word/_rels/document.xml.rels');
        if ($docRelsXml === false) {
            $docRelsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '</Relationships>';
        }

        // Ajouter un <w:sectPr> minimal si absent (requis pour la référence footer)
        if (strpos($docXml, '<w:sectPr') === false) {
            $docXml = str_replace('</w:body>', '<w:sectPr/></w:body>', $docXml);
        }

        // S'assurer que le namespace "r" (relationships) est déclaré sur l'élément racine
        // (requis pour r:id sur <w:footerReference>, absent des DOCX simples sans liens/images).
        if (strpos($docXml, 'xmlns:r=') === false) {
            $docXml = preg_replace(
                '/<w:document\b/',
                '<w:document xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"',
                $docXml,
                1
            );
        }

        $qrPngBytes  = file_get_contents($qrPngPath);
        $footerRelId = 'rIdFtrE-Admin1';
        $imgRelId    = 'rIdQrFtrImg1';
        $footerFile  = 'word/footer_eadmin.xml';
        $footerRels  = 'word/_rels/footer_eadmin.xml.rels';
        $mediaFile   = 'word/media/qr_eadmin.png';

        // 1. Ajouter l'image QR dans le ZIP
        $zip->addFromString($mediaFile, $qrPngBytes);

        // 2. Créer le fichier de relations du footer
        $footerRelsContent = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="' . $imgRelId . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image"'
            . ' Target="media/qr_eadmin.png"/>'
            . '</Relationships>';
        $zip->addFromString($footerRels, $footerRelsContent);

        // 3. Construire le footer XML Word
        // Taille image en EMU (1pt = 12700 EMU)
        $cx  = (int) max(12700, round($qrWidthPt * 12700));
        $cy  = (int) max(12700, round($qrHeightPt * 12700));
        $num = htmlspecialchars($docNumber, ENT_XML1, 'UTF-8');
        $url = htmlspecialchars($verifyUrl,  ENT_XML1, 'UTF-8');

        // Par défaut, conserver le mode historique (inline dans la ligne de footer).
        // Si des coordonnées X/Y sont fournies, utiliser un ancrage absolu sur la page.
        if ($qrXpt !== null && $qrYpt !== null) {
            [$pageWidthPt, $pageHeightPt] = \App\Services\DocxPageSize::fromXml($docXml);

            $xPt = max(0, min($pageWidthPt  - $qrWidthPt,  $qrXpt));
            $yPt = max(0, min($pageHeightPt - $qrHeightPt, $qrYpt));

            $xEmu = (int) round($xPt * 12700);
            $yEmu = (int) round($yPt * 12700);

            $qrDrawingXml =
                '<w:r><w:rPr/>' .
                '<w:drawing>' .
                '<wp:anchor distT="0" distB="0" distL="0" distR="0" simplePos="0" relativeHeight="251659264" behindDoc="0" locked="0" layoutInCell="1" allowOverlap="1">' .
                '<wp:simplePos x="0" y="0"/>' .
                '<wp:positionH relativeFrom="page"><wp:posOffset>' . $xEmu . '</wp:posOffset></wp:positionH>' .
                '<wp:positionV relativeFrom="page"><wp:posOffset>' . $yEmu . '</wp:posOffset></wp:positionV>' .
                '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>' .
                '<wp:effectExtent l="0" t="0" r="0" b="0"/>' .
                '<wp:wrapNone/>' .
                '<wp:docPr id="101" name="QR-eAdmin"/>' .
                '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>' .
                '<a:graphic>' .
                '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">' .
                '<pic:pic>' .
                '<pic:nvPicPr>' .
                '<pic:cNvPicPr id="0" name="QR-eAdmin"/>' .
                '<pic:cNvPicPr><a:picLocks noChangeAspect="1"/></pic:cNvPicPr>' .
                '</pic:nvPicPr>' .
                '<pic:blipFill>' .
                '<a:blip r:embed="' . $imgRelId . '"/>' .
                '<a:stretch><a:fillRect/></a:stretch>' .
                '</pic:blipFill>' .
                '<pic:spPr>' .
                '<a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>' .
                '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>' .
                '</pic:spPr>' .
                '</pic:pic>' .
                '</a:graphicData>' .
                '</a:graphic>' .
                '</wp:anchor>' .
                '</w:drawing>' .
                '</w:r>';
        } else {
            $qrDrawingXml =
                '<w:r><w:rPr/>' .
                '<w:drawing>' .
                '<wp:inline distT="0" distB="0" distL="0" distR="0">' .
                '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/>' .
                '<wp:effectExtent l="0" t="0" r="0" b="0"/>' .
                '<wp:docPr id="101" name="QR-eAdmin"/>' .
                '<wp:cNvGraphicFramePr><a:graphicFrameLocks noChangeAspect="1"/></wp:cNvGraphicFramePr>' .
                '<a:graphic>' .
                '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">' .
                '<pic:pic>' .
                '<pic:nvPicPr>' .
                '<pic:cNvPicPr id="0" name="QR-eAdmin"/>' .
                '<pic:cNvPicPr><a:picLocks noChangeAspect="1"/></pic:cNvPicPr>' .
                '</pic:nvPicPr>' .
                '<pic:blipFill>' .
                '<a:blip r:embed="' . $imgRelId . '"/>' .
                '<a:stretch><a:fillRect/></a:stretch>' .
                '</pic:blipFill>' .
                '<pic:spPr>' .
                '<a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>' .
                '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>' .
                '</pic:spPr>' .
                '</pic:pic>' .
                '</a:graphicData>' .
                '</a:graphic>' .
                '</wp:inline>' .
                '</w:drawing>' .
                '</w:r>';
        }

        $footerXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:ftr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing"'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'

            // Ligne séparatrice (bordure haut du paragraphe)
            . '<w:p>'
            . '<w:pPr>'
            . '<w:pBdr><w:top w:val="single" w:sz="4" w:space="1" w:color="CCCCCC"/></w:pBdr>'
            . '<w:tabs><w:tab w:val="center" w:pos="4680"/><w:tab w:val="right" w:pos="9360"/></w:tabs>'
            . '</w:pPr>'
            // Numéro (gauche)
            . '<w:r><w:rPr><w:sz w:val="16"/><w:color w:val="2453D6"/><w:b/></w:rPr>'
            . '<w:t xml:space="preserve">N° : ' . $num . '</w:t></w:r>'
            // Tab → centre
            . '<w:r><w:tab/></w:r>'
            // Texte vérification (centre)
            . '<w:r><w:rPr><w:sz w:val="14"/><w:color w:val="888888"/></w:rPr>'
            . '<w:t>Authenticité vérifiable par QR code</w:t></w:r>'
            // Tab → droite
            . '<w:r><w:tab/></w:r>'
            // QR code image (inline historique ou anchor absolu)
            . $qrDrawingXml
            . '</w:p>'
            . '</w:ftr>';

        $zip->addFromString($footerFile, $footerXml);

        // 4. Ajouter la relation footer dans document.xml.rels (sans doublon si le fichier a déjà été traité)
        $docRelsXml = preg_replace('/<Relationship\b[^>]*\bId="' . preg_quote($footerRelId, '/') . '"[^>]*\/>/', '', $docRelsXml);
        $docRelsXml = str_replace(
            '</Relationships>',
            '<Relationship Id="' . $footerRelId . '"'
            . ' Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer"'
            . ' Target="footer_eadmin.xml"/>'
            . '</Relationships>',
            $docRelsXml
        );
        $zip->addFromString('word/_rels/document.xml.rels', $docRelsXml);

        // 5. Ajouter la référence footer dans sectPr du document.xml
        // IMPORTANT: injecter dans le DERNIER <w:sectPr> (le sectPr principal du corps du document,
        // pas les sectPr des sauts de section à l'intérieur du texte).
        $footerRef = '<w:footerReference w:type="default" r:id="' . $footerRelId . '"/>';
        if (strpos($docXml, 'w:footerReference') === false) {
            // Trouver la DERNIÈRE occurrence de </w:sectPr> ou <w:sectPr ... />
            $lastClose = strrpos($docXml, '</w:sectPr>');
            if ($lastClose !== false) {
                // Insérer footerRef juste avant le dernier </w:sectPr>
                $docXml = substr($docXml, 0, $lastClose) . $footerRef . substr($docXml, $lastClose);
            } else {
                // Pas de </w:sectPr> : chercher un self-closing <w:sectPr ... /> et l'expanser
                $expanded = preg_replace('/<w:sectPr([^>]*)\/>/s', '<w:sectPr$1>' . $footerRef . '</w:sectPr>', $docXml, 1, $cnt);
                if ($cnt > 0 && is_string($expanded)) {
                    $docXml = $expanded;
                } else {
                    // Dernier recours : insérer avant </w:body>
                    $docXml = str_replace('</w:body>', '<w:sectPr>' . $footerRef . '</w:sectPr></w:body>', $docXml);
                }
            }
        } else {
            // Remplacer le footer default existant pour garantir l'affichage du QR
            // → remplacer dans le dernier footerReference default
            $pattern = '/<w:footerReference\s+[^>]*w:type="default"[^>]*\/>/';
            preg_match_all($pattern, $docXml, $allMatches, PREG_OFFSET_CAPTURE);
            if (!empty($allMatches[0])) {
                $last = end($allMatches[0]);
                $docXml = substr($docXml, 0, $last[1]) . $footerRef . substr($docXml, $last[1] + strlen($last[0]));
            } else {
                // Injecter avant le dernier </w:sectPr>
                $lastClose = strrpos($docXml, '</w:sectPr>');
                if ($lastClose !== false) {
                    $docXml = substr($docXml, 0, $lastClose) . $footerRef . substr($docXml, $lastClose);
                }
            }
        }
        // « Première page différente » (titlePg) : la 1re page ignorerait le pied de page par défaut (numéro + QR absents).
        $lastSect = strrpos($docXml, '<w:sectPr');
        if ($lastSect !== false) {
            $tail = preg_replace('/<w:titlePg\b[^>]*\/>/', '', substr($docXml, $lastSect));
            if (is_string($tail)) {
                $docXml = substr($docXml, 0, $lastSect) . $tail;
            }
        }
        $zip->addFromString('word/document.xml', $docXml);

        // 6. Déclarer le footer dans [Content_Types].xml
        if (strpos($contentTypes, 'footer_eadmin.xml') === false) {
            $contentTypes = str_replace(
                '</Types>',
                '<Override PartName="/word/footer_eadmin.xml"'
                . ' ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
                . '</Types>',
                $contentTypes
            );
            $zip->addFromString('[Content_Types].xml', $contentTypes);
        }

        if (!$zip->close()) {
            Log::warning('injectDocxFooterWithQr: écriture du DOCX impossible (droits sur le fichier ?)', ['file' => basename($absFilePath)]);
            return false;
        }

        return true;
    }
}
