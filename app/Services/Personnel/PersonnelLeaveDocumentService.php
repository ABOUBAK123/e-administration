<?php

namespace App\Services\Personnel;

use App\Http\Controllers\SharedTemplateController;
use App\Models\DocumentTemplate;
use App\Models\IssuingAdministration;
use App\Models\PersonnelDocumentBinding;
use App\Models\PersonnelEmployeeDocument;
use App\Models\PersonnelLeaveRequest;
use App\Models\RecipientAdministration;
use App\Models\User;
use App\Services\Templates\TemplateGenerationCoreService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Generation des documents RH produits a la fin de la validation d'un conge
 * (titre de conge, decision de conge) a partir du modele choisi par l'administration de l'agent.
 */
class PersonnelLeaveDocumentService
{
    public const TYPES = [
        'leave_certificate' => ['label' => 'Titre de congé', 'category' => 'certificate'],
        'leave_decision'    => ['label' => 'Décision de congé', 'category' => 'decision'],
    ];

    /** Variables disponibles dans les modeles : cle => description (affichee dans l'ecran de parametrage). */
    public const VARIABLES = [
        'nom_complet'     => 'Nom et prénoms de l\'agent',
        'nom'             => 'Nom de famille',
        'prenoms'         => 'Prénoms',
        'matricule'       => 'Matricule',
        'fonction'        => 'Fonction / emploi',
        'grade'           => 'Grade',
        'service'         => 'Service / entité de l\'agent',
        'administration'  => 'Administration de l\'agent',
        'type_conge'      => 'Type de congé',
        'date_debut'      => 'Date de début',
        'date_fin'        => 'Date de fin',
        'date_reprise'    => 'Date de reprise de service',
        'jours_accordes'  => 'Nombre de jours accordés',
        'jours_demandes'  => 'Nombre de jours demandés',
        'periodes'        => 'Périodes (congé fractionné)',
        'motif'           => 'Motif de la demande',
        'valideurs'       => 'Valideurs (nom et profil)',
        'date_validation' => 'Date de validation finale',
        'commentaire'     => 'Commentaire du valideur',
        'annee'           => 'Année du congé',
        'numero_document' => 'Numéro du document',
        'date_du_jour'    => 'Date de génération',
    ];

    /** Alias acceptes dans les modeles (compares sans tirets bas) => cle principale. */
    private const ALIASES = [
        'nom_complet' => ['nom_employe', 'nom_et_prenoms', 'nom_prenoms', 'nom_prenom', 'nom_du_demandeur', 'agent', 'employe', 'nom_agent', 'nom_de_l_agent', 'beneficiaire'],
        'nom' => ['nom_de_famille', 'nom_agent_seul'],
        'prenoms' => ['prenom', 'prenoms_agent'],
        'matricule' => ['numero_matricule', 'n_matricule', 'no_matricule', 'employee_number'],
        'fonction' => ['poste', 'emploi', 'job_title', 'emploi_fonction'],
        'service' => ['direction', 'entite', 'sous_direction'],
        'administration' => ['structure', 'ministere', 'institution'],
        'type_conge' => ['nature_conge', 'type_de_conge', 'nature_du_conge', 'type_conge_permission'],
        'date_debut' => ['date_de_debut', 'debut', 'date_debut_conge', 'du'],
        'date_fin' => ['date_de_fin', 'fin', 'date_fin_conge', 'au'],
        'date_reprise' => ['date_de_reprise', 'reprise', 'date_reprise_service'],
        'jours_accordes' => ['jours', 'nombre_jours', 'nombre_de_jours', 'duree', 'duree_conge', 'jours_approuves'],
        'jours_demandes' => ['nombre_jours_demandes'],
        'motif' => ['objet', 'raison'],
        'valideurs' => ['valideur', 'visas'],
        'date_validation' => ['date_decision', 'date_approbation'],
        'commentaire' => ['observations', 'observation', 'commentaires'],
        'annee' => ['annee_conge', 'exercice'],
        'numero_document' => ['document_number', 'numero_decision', 'numero_titre', 'numero', 'reference'],
    ];

    private ?SharedTemplateController $sharedController = null;

    public function binding(string $administrationType, string $administrationId, string $documentType): ?PersonnelDocumentBinding
    {
        return PersonnelDocumentBinding::query()
            ->where('administration_type', $administrationType)
            ->where('administration_id', $administrationId)
            ->where('document_type', $documentType)
            ->where('is_active', true)
            ->whereNotNull('template_id')
            ->first();
    }

    /**
     * Genere tous les documents configures. Ne leve jamais d'exception : le resultat
     * par type est conserve dans metadata['generated_documents'] / ['document_errors'].
     */
    public function generateAll(PersonnelLeaveRequest $leave): array
    {
        $out = [];
        foreach (array_keys(self::TYPES) as $type) {
            try {
                $out[$type] = $this->generate($leave, $type);
            } catch (\Throwable $e) {
                Log::warning('Generation document conge echouee', ['leave' => $leave->id, 'type' => $type, 'error' => $e->getMessage()]);
                $this->rememberError($leave, $type, 'Erreur de génération : ' . $e->getMessage());
                $out[$type] = ['status' => 'error', 'message' => $e->getMessage()];
            }
        }

        return $out;
    }

    public function generate(PersonnelLeaveRequest $leave, string $type, bool $regenerate = false): array
    {
        abort_unless(isset(self::TYPES[$type]), 404);
        $leave->loadMissing(['employee.subEntity', 'leaveType', 'approvedBy']);
        $employee = $leave->employee;
        if (!$employee) {
            return $this->rememberError($leave, $type, 'Agent introuvable.');
        }

        $binding = $this->binding((string) $leave->administration_type, (string) $leave->administration_id, $type);
        $template = $binding ? DocumentTemplate::with('variables')->find($binding->template_id) : null;
        if (!$template) {
            return $this->rememberError($leave, $type, 'Aucun modèle configuré pour votre administration (Congés > Paramètres).');
        }

        $meta = is_array($leave->metadata) ? $leave->metadata : [];
        $previous = $meta['generated_documents'][$type] ?? null;

        $core = app(TemplateGenerationCoreService::class);
        $docNumber = $previous['document_number'] ?? ($core->reserveDocumentNumber($template, null)['document_number'] ?? null);

        $data = $this->buildData($leave, (string) $docNumber);
        $srcPath = $template->storage_path ? $this->resolveAbsPath((string) $template->storage_path) : null;
        $label = self::TYPES[$type]['label'];
        $baseName = Str::slug($label . '-' . $employee->last_name . '-' . ($leave->start_date?->format('Y') ?? now()->year));

        $tmpDir = storage_path('app/tmp/hr-docs');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }

        $finalBytes = null;
        $ext = 'pdf';
        $mime = 'application/pdf';
        $tmpFiles = [];

        try {
            if ($srcPath && is_file($srcPath) && in_array(strtolower(pathinfo($srcPath, PATHINFO_EXTENSION)), ['docx'], true)) {
                $work = $tmpDir . DIRECTORY_SEPARATOR . $baseName . '-' . Str::random(8) . '.docx';
                copy($srcPath, $work);
                $tmpFiles[] = $work;

                $contentVars = $core->extractContentVariables((string) ($template->content ?? ''));
                $docxVars = $this->shared('extractVarsFromOfficeFile', $work);
                $replacements = $core->buildReplacementMap($template, $contentVars, $docxVars);

                $values = [];
                foreach ($replacements as $slug => $original) {
                    $values[$slug] = $this->lookup($data, (string) $slug) ?? $this->lookup($data, $core->slugify((string) $original)) ?? '';
                }

                $docxOriginalMap = [];
                foreach ($docxVars as $v) {
                    if (!empty($v['key']) && !empty($v['label'])) {
                        $docxOriginalMap[(string) $v['key']] = (string) $v['label'];
                    }
                }

                $autoValues = $core->buildAutoValues($values, (string) $docNumber, '', (string) (auth()->user()->name ?? ''));
                // Les valeurs RH ont priorite sur les valeurs automatiques generiques.
                foreach ($values as $k => $v) {
                    if ($v !== '') {
                        $autoValues[$k] = $v;
                    }
                }
                $autoReplacements = $core->buildAutoReplacements($replacements);
                $this->shared('replaceInOfficeFile', $work, $autoReplacements, $autoValues, $docxOriginalMap);

                $pdf = $this->shared('convertOfficeToPdf', $work);
                if ($pdf && is_file($pdf) && !$this->shared('isSuspiciousPdf', $pdf)) {
                    $tmpFiles[] = $pdf;
                    $finalBytes = file_get_contents($pdf);
                } else {
                    // Conversion indisponible : on conserve le DOCX rempli.
                    $finalBytes = file_get_contents($work);
                    $ext = 'docx';
                    $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
                }
            } else {
                $content = (string) ($template->content ?? '');
                if (trim($content) === '') {
                    return $this->rememberError($leave, $type, 'Le modèle ne contient aucun contenu exploitable.');
                }
                foreach ($core->extractContentVariables($content) as $slug => $original) {
                    $val = (string) ($this->lookup($data, (string) $slug) ?? '');
                    foreach (array_unique([$original, $slug]) as $token) {
                        $content = preg_replace('/\{\{\s*' . preg_quote((string) $token, '/') . '\s*\}\}/u', $val, $content) ?? $content;
                        $content = preg_replace('/\[' . preg_quote((string) $token, '/') . '\]/u', $val, $content) ?? $content;
                    }
                }
                $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>body{font-family:DejaVu Sans,sans-serif;font-size:12pt;line-height:1.6;margin:40pt;}</style></head><body>'
                    . nl2br(e($content)) . '</body></html>';
                $finalBytes = \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4')->output();
            }
        } finally {
            foreach ($tmpFiles as $f) {
                @unlink($f);
            }
        }

        if ($finalBytes === null || $finalBytes === '') {
            return $this->rememberError($leave, $type, 'Le document généré est vide.');
        }

        // Remplace l'eventuel document precedent du meme type.
        if (!empty($previous['employee_document_id'])) {
            $old = PersonnelEmployeeDocument::find($previous['employee_document_id']);
            if ($old) {
                Storage::disk($old->disk)->delete($old->path);
                $old->delete();
            }
        }

        $storedName = Str::uuid() . '_' . $baseName . '.' . $ext;
        $path = 'personnel-documents/' . $employee->id . '/' . $storedName;
        Storage::disk('local')->put($path, $finalBytes);

        $doc = $employee->documents()->create([
            'category' => self::TYPES[$type]['category'],
            'label' => $label . ' - ' . ($leave->leaveType?->name ?? 'Congé') . ' ' . ($leave->start_date?->format('d/m/Y') ?? ''),
            'disk' => 'local',
            'path' => $path,
            'original_name' => $baseName . '.' . $ext,
            'mime_type' => $mime,
            'size' => strlen($finalBytes),
        ]);

        $meta = is_array($leave->metadata) ? $leave->metadata : [];
        $meta['generated_documents'][$type] = [
            'employee_document_id' => $doc->id,
            'document_number' => $docNumber,
            'format' => $ext,
            'generated_at' => now()->toDateTimeString(),
        ];
        unset($meta['document_errors'][$type]);
        if (isset($meta['approval_workflow']) && is_array($meta['approval_workflow'])) {
            $meta['approval_workflow']['certificate_status'] = 'generated';
        }
        $leave->metadata = $meta;
        $leave->save();

        return ['status' => 'ok', 'document_id' => $doc->id];
    }

    // ── Donnees ───────────────────────────────────────────────────────────

    private function buildData(PersonnelLeaveRequest $leave, string $docNumber): array
    {
        $e = $leave->employee;
        $meta = is_array($leave->metadata) ? $leave->metadata : [];
        $empMeta = is_array($e->metadata) ? $e->metadata : [];

        $fmt = fn ($d) => $d ? \Carbon\Carbon::parse($d)->locale('fr')->isoFormat('D MMMM YYYY') : '';
        $num = fn ($n) => $n === null ? '' : rtrim(rtrim(number_format((float) $n, 2, ',', ''), '0'), ',');

        $validators = [];
        $wf = is_array($meta['approval_workflow'] ?? null) ? $meta['approval_workflow'] : [];
        $history = array_values(array_filter((array) ($wf['history'] ?? []), fn ($h) => ($h['status'] ?? '') === 'approved'));
        if ($history) {
            $users = User::whereIn('id', array_filter(array_column($history, 'acted_by_user_id')))->pluck('name', 'id');
            foreach ($history as $h) {
                $name = $users[$h['acted_by_user_id'] ?? ''] ?? null;
                if ($name) {
                    $validators[] = $name . (!empty($h['step_profile']) ? ' (' . $h['step_profile'] . ')' : '');
                }
            }
        } elseif ($leave->approvedBy) {
            $validators[] = $leave->approvedBy->name;
        }

        $segments = [];
        foreach ((array) ($meta['annual_segments'] ?? []) as $s) {
            if (!empty($s['start_date']) && !empty($s['end_date'])) {
                $segments[] = 'du ' . $fmt($s['start_date']) . ' au ' . $fmt($s['end_date']);
            }
        }

        $adminName = $leave->administration_type === 'recipient'
            ? RecipientAdministration::find($leave->administration_id)?->name
            : IssuingAdministration::find($leave->administration_id)?->name;

        return [
            'nom_complet' => trim(mb_strtoupper((string) $e->last_name) . ' ' . $e->first_name),
            'nom' => (string) $e->last_name,
            'prenoms' => (string) $e->first_name,
            'matricule' => (string) $e->employee_number,
            'fonction' => (string) ($e->job_title ?: ($empMeta['function'] ?? ($empMeta['emploi'] ?? ''))),
            'grade' => (string) ($empMeta['grade'] ?? ''),
            'service' => (string) ($e->subEntity?->name ?? ''),
            'administration' => (string) ($adminName ?? ''),
            'type_conge' => (string) ($leave->leaveType?->name ?? ''),
            'date_debut' => $fmt($leave->start_date),
            'date_fin' => $fmt($leave->end_date),
            'date_reprise' => $fmt($leave->return_date),
            'jours_accordes' => $num($leave->approved_days ?? $leave->requested_days),
            'jours_demandes' => $num($leave->requested_days),
            'periodes' => implode(' ; ', $segments),
            'motif' => (string) $leave->reason,
            'valideurs' => implode(' ; ', $validators),
            'date_validation' => $fmt($leave->approved_at ?? now()),
            'commentaire' => (string) ($leave->hr_comments ?? ''),
            'annee' => (string) ($leave->start_date?->format('Y') ?? now()->year),
            'numero_document' => $docNumber,
            'date_du_jour' => now()->locale('fr')->isoFormat('D MMMM YYYY'),
        ];
    }

    private function lookup(array $data, string $slug): ?string
    {
        $squash = fn (string $s) => str_replace('_', '', $s);
        $target = $squash($slug);

        foreach ($data as $key => $value) {
            if ($squash((string) $key) === $target) {
                return (string) $value;
            }
        }
        foreach (self::ALIASES as $key => $aliases) {
            foreach ($aliases as $alias) {
                if ($squash($alias) === $target) {
                    return (string) ($data[$key] ?? '');
                }
            }
        }

        return null;
    }

    // ── Utilitaires ───────────────────────────────────────────────────────

    private function rememberError(PersonnelLeaveRequest $leave, string $type, string $message): array
    {
        $meta = is_array($leave->metadata) ? $leave->metadata : [];
        $meta['document_errors'][$type] = $message;
        $leave->metadata = $meta;
        $leave->save();

        return ['status' => 'error', 'message' => $message];
    }

    private function resolveAbsPath(string $storagePath): string
    {
        return str_starts_with($storagePath, 'images/')
            ? public_path($storagePath)
            : Storage::disk('public')->path($storagePath);
    }

    /** Appelle une methode privee du moteur de generation des modeles partages (reutilise sans duplication). */
    private function shared(string $method, ...$args)
    {
        $this->sharedController ??= app(SharedTemplateController::class);

        return \Closure::bind(function () use ($method, $args) {
            return $this->{$method}(...$args);
        }, $this->sharedController, SharedTemplateController::class)();
    }
}
