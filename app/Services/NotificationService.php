<?php

namespace App\Services;

use App\Models\AdministrationSmtpSetting;
use App\Models\Notification;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class NotificationService
{
    /**
     * Notification générique.
     */
    public static function notify(
        string $recipientId,
        string $type,
        string $title,
        string $message,
        ?string $actionUrl = null,
        ?string $workflowId = null,
        ?string $executionId = null
    ): void {
        if (trim($recipientId) === '') {
            return;
        }

        Notification::create([
            'id' => (string) Str::uuid(),
            'recipient_id' => $recipientId,
            'type' => self::sanitizeType($type),
            'title' => $title,
            'message' => $message,
            'action_url' => $actionUrl,
            'workflow_id' => $workflowId,
            'execution_id' => $executionId,
            'is_read' => false,
        ]);
    }

    /** SMTP de l'administration à laquelle l'utilisateur est rattaché. */
    public static function resolveWorkflowSmtpSetting(?string $userId): ?AdministrationSmtpSetting
    {
        $normalizedUserId = trim((string) ($userId ?? ''));
        if ($normalizedUserId === '') {
            return null;
        }

        $assignment = UserDirectionAssignment::query()
            ->where('user_id', $normalizedUserId)
            ->first();

        if ($assignment && $assignment->direction_scope_id) {
            $type = $assignment->direction_scope_type === 'recipient' ? 'recipient' : 'emitter';
            $smtp = AdministrationSmtpSetting::forAdministration((string) $assignment->direction_scope_id, $type);
            if ($smtp) {
                return $smtp;
            }
        }

        $user = User::query()->with('profile')->find($normalizedUserId);
        if ($user?->profile && $user->profile->administration_id) {
            $type = (string) ($user->profile->effective_administration_type ?? $user->profile->administration_type ?? 'emitter');
            $normalizedType = strtolower(trim($type)) === 'recipient' ? 'recipient' : 'emitter';
            $smtp = AdministrationSmtpSetting::forAdministration((string) $user->profile->administration_id, $normalizedType);
            if ($smtp) {
                return $smtp;
            }
        }

        return null;
    }

    private static function applyWorkflowScopedSmtpConfiguration(AdministrationSmtpSetting $smtp): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => $smtp->mail_host,
            'mail.mailers.smtp.port' => $smtp->mail_port ?? 587,
            'mail.mailers.smtp.username' => $smtp->mail_username,
            'mail.mailers.smtp.password' => $smtp->mail_password,
            'mail.mailers.smtp.encryption' => $smtp->mail_encryption ?: null,
            'mail.mailers.smtp.timeout' => 10,
            'mail.from.address' => $smtp->mail_from_address,
            'mail.from.name' => $smtp->mail_from_name ?? config('app.name'),
        ]);

        // Le gestionnaire de courrier met les transports en cache : on le purge pour que
        // la configuration SMTP de cette administration soit réellement utilisée.
        Mail::purge('smtp');
    }

    /**
     * Applique le SMTP de l'administration de l'utilisateur. Sans configuration (ou incomplète),
     * on garde le courrier par défaut de l'application (.env) au lieu de ne rien envoyer.
     */
    private static function configureWorkflowMailerForUserId(?string $userId): ?string
    {
        $smtp = self::resolveWorkflowSmtpSetting($userId);
        if (!$smtp || !$smtp->mail_host || !$smtp->mail_from_address) {
            Log::notice('Workflow e-mail: SMTP d\'administration absent ou incomplet, courrier par défaut utilisé.', [
                'user_id' => $userId,
                'mailer'  => config('mail.default'),
            ]);
            return null;
        }

        self::applyWorkflowScopedSmtpConfiguration($smtp);
        return null;
    }

    // ── Réglages de l'étape « Notifications » du workflow ────────────────────

    /** Nettoie la configuration reçue du formulaire (adresses valides, événements booléens). */
    public static function sanitizeNotificationConfig($raw, ?array $allowedToEmails = null): array
    {
        if (!is_array($raw) || empty($raw['enabled'])) {
            return ['enabled' => false];
        }

        $clean = function ($value): array {
            $list = is_array($value) ? $value : preg_split('/[,;\s]+/', (string) $value);
            $list = array_map(fn ($e) => strtolower(trim((string) $e)), $list ?: []);
            return array_values(array_unique(array_filter($list, fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL))));
        };

        $stages = [];
        foreach (['onValidationStep', 'onSignatureStep', 'onApproved', 'onRejected', 'onCompleted'] as $key) {
            $stages[$key] = !empty($raw['stages'][$key]);
        }

        return [
            'enabled'          => true,
            // Destinataires (To) : limités aux adresses autorisées (utilisateurs de l'administration) si une liste est fournie.
            'emails'           => $allowedToEmails === null
                ? $clean($raw['emails'] ?? [])
                : array_values(array_intersect($clean($raw['emails'] ?? []), array_map('strtolower', $allowedToEmails))),
            'cc'               => $clean($raw['cc'] ?? []),
            'stages'           => $stages,
            'sendDownloadLink' => !empty($raw['sendDownloadLink']),
        ];
    }

    private static function notificationConfigFor(object $workflow): ?array
    {
        $executions = \App\Models\WorkflowExecution::query()->where('workflow_id', $workflow->id)->get(['id', 'step_data']);
        foreach ($executions as $execution) {
            $cfg = is_array($execution->step_data) ? ($execution->step_data['notification_config'] ?? null) : null;
            if (is_array($cfg) && !empty($cfg['enabled'])) {
                return $cfg;
            }
        }
        return null;
    }

    /**
     * Bouton de téléchargement pour l'e-mail de fin de workflow : lien direct vers le PDF signé
     * (un seul document) ou vers une archive ZIP (plusieurs documents). Null si aucun PDF signé n'est disponible.
     *
     * @return array{label:string,url:string,count:int}|null
     */
    private static function signedDownloadButton(object $workflow): ?array
    {
        $links = self::signedDocumentLinks($workflow);
        if (count($links) === 0) {
            return null;
        }
        if (count($links) === 1) {
            return ['label' => 'Télécharger une copie du document signé', 'url' => $links[0]['url'], 'count' => 1];
        }

        return [
            'label' => 'Télécharger les documents signés (ZIP)',
            'url'   => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'workflows.signed-download-zip', now()->addDays(7), ['workflowId' => $workflow->id]
            ),
            'count' => count($links),
        ];
    }

    /** Liens sécurisés (7 jours) vers les documents signés du workflow. */
    private static function signedDocumentLinks(object $workflow): array
    {
        $links = [];
        $executions = \App\Models\WorkflowExecution::query()
            ->where('workflow_id', $workflow->id)
            ->whereNotNull('document_id')
            ->with('document')
            ->get();

        $seen = [];
        foreach ($executions as $execution) {
            $doc = $execution->document;
            if (!$doc || empty($doc->signed_file_path) || isset($seen[$doc->id])) {
                continue;
            }
            $seen[$doc->id] = true;
            $links[] = [
                'label' => (string) ($doc->title ?: 'Document signé'),
                'url'   => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                    'workflows.signed-download', now()->addDays(7), ['executionId' => $execution->id]
                ),
            ];
        }
        return $links;
    }

    /**
     * Envoie l'e-mail « parties prenantes » (destinataires To/Cc de l'étape Notifications) si l'événement est activé.
     * Dédoublonné 60 s par workflow/événement/étape (plusieurs documents = plusieurs exécutions).
     */
    private static function notifyStakeholders(object $workflow, string $stageKey, \Closure $buildMail, string $dedupeKey = ''): void
    {
        try {
            $cfg = self::notificationConfigFor($workflow);
            if (!$cfg || empty($cfg['stages'][$stageKey])) {
                return;
            }

            $to = array_values($cfg['emails'] ?? []);
            $cc = array_values($cfg['cc'] ?? []);
            if (empty($to)) {
                $to = $cc;
                $cc = [];
            }
            if (empty($to)) {
                self::reportStakeholderMail($workflow, $stageKey, false, 'aucun destinataire valide (To/Cc vides ou adresses refusées)');
                return;
            }

            if (!\Illuminate\Support\Facades\Cache::add("wf-stage-mail:{$workflow->id}:{$stageKey}:{$dedupeKey}", 1, 60)) {
                return;
            }

            $mailable = $buildMail($cfg);
            if (!$mailable) {
                return;
            }

            self::configureWorkflowMailerForUserId((string) ($workflow->created_by ?? ''));

            $pending = Mail::to($to);
            if (!empty($cc)) {
                $pending->cc($cc);
            }
            $pending->send($mailable);

            self::reportStakeholderMail(
                $workflow, $stageKey, true,
                'To : ' . implode(', ', $to) . ($cc ? ' — Cc : ' . implode(', ', $cc) : '')
            );
        } catch (\Throwable $e) {
            Log::error('Workflow e-mail parties prenantes échoué', [
                'workflow_id' => $workflow->id ?? null,
                'stage'       => $stageKey,
                'error'       => $e->getMessage(),
            ]);
            self::reportStakeholderMail($workflow, $stageKey, false, \Illuminate\Support\Str::limit($e->getMessage(), 220));
        }
    }

    /**
     * Compte rendu visible (cloche) pour le créateur du workflow : e-mail de notification envoyé, ou raison de l'échec.
     */
    private static function reportStakeholderMail(object $workflow, string $stageKey, bool $sent, string $detail): void
    {
        try {
            $labels = [
                'onValidationStep' => 'étape de validation', 'onSignatureStep' => 'étape de signature',
                'onApproved' => 'workflow approuvé', 'onRejected' => 'workflow rejeté', 'onCompleted' => 'document signé disponible',
            ];
            self::notify(
                recipientId: (string) ($workflow->created_by ?? ''),
                type: $sent ? 'info' : 'system',
                title: $sent ? 'E-mail de notification envoyé' : 'E-mail de notification NON envoyé',
                message: sprintf('Workflow « %s » (%s) — %s', $workflow->name ?? 'Sans nom', $labels[$stageKey] ?? $stageKey, $detail),
                actionUrl: route('workflows.index'),
                workflowId: (string) ($workflow->id ?? '') ?: null
            );
        } catch (\Throwable $e) {
            // Le compte rendu ne doit jamais bloquer le workflow.
        }
    }

    private static function userDisplayName(?string $userId): string
    {
        $user = $userId ? User::query()->find($userId) : null;
        return (string) ($user?->full_name ?: $user?->name ?: 'Non renseigné');
    }

    private static function stageMail(
        string $subject, string $headline, string $tone, string $recipient,
        array $paragraphs, array $details, ?string $buttonLabel = null, ?string $buttonUrl = null,
        array $links = [], ?string $note = null
    ): \App\Mail\WorkflowNotificationMail {
        return new \App\Mail\WorkflowNotificationMail(
            $subject, $headline, $tone, $recipient, $paragraphs, $details, $buttonLabel, $buttonUrl, $links, $note
        );
    }

    /**
     * E-mail HTML d'invitation à signer, avec un lien direct vers la plateforme de signature
     * pour chaque document en attente (repli sur le lien de l'application si indisponible).
     */
    private static function buildSignatureInvitationMailable(object $workflow, object $step, string $assigneeId, string $actorName, string $fallbackUrl): ?\App\Mail\WorkflowSignatureInvitationMail
    {
        $user = User::query()->whereKey($assigneeId)->first();
        if (!$user) {
            return null;
        }

        // UN seul lien de signature pour tous les documents du workflow à cette étape.
        $titles = [];
        $signatureUrl = null;
        try {
            $executions = \App\Models\WorkflowExecution::query()
                ->where('workflow_id', $workflow->id)
                ->where('status', 'in_progress')
                ->where('current_step', (int) ($step->order ?? 1))
                ->whereNotNull('document_id')
                ->with('document')
                ->get()
                ->filter(fn ($e) => $e->document);

            foreach ($executions as $execution) {
                $titles[] = (string) ($execution->document->title ?? 'Document');
            }

            if ($executions->isNotEmpty()) {
                $signatureUrl = app(\App\Http\Controllers\SignatureController::class)
                    ->prepareWorkflowSignatureLink($executions, $user, (string) ($workflow->name ?? ''));

                // Échec de génération : lien signé qui créera le lien Safy au clic et redirigera vers la plateforme
                // (jamais le lien de l'application).
                if (!$signatureUrl) {
                    $signatureUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute(
                        'signatures.direct',
                        now()->addDays(7),
                        ['executionId' => $executions->first()->id, 'userId' => $user->id]
                    );
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Invitation signature: lien direct indisponible', ['workflow_id' => $workflow->id ?? null, 'error' => $e->getMessage()]);
        }

        return new \App\Mail\WorkflowSignatureInvitationMail(
            (string) ($user->full_name ?: $user->name ?: $user->email),
            $actorName,
            (string) ($workflow->name ?? 'Sans nom'),
            $titles,
            $signatureUrl ?: $fallbackUrl
        );
    }

    private static function sendWorkflowEmailToUser(?string $userId, string $subject, string $body, string $context, ?string $actionUrl = null, ?\Illuminate\Mail\Mailable $mailable = null): void
    {
        $normalizedUserId = trim((string) ($userId ?? ''));
        if ($normalizedUserId === '') {
            return;
        }

        $user = User::query()->whereKey($normalizedUserId)->first();
        if (!$user || !trim((string) ($user->email ?? '')) || !filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $smtpError = self::configureWorkflowMailerForUserId($normalizedUserId);
        if ($smtpError !== null) {
            Log::error($context, [
                'recipient_user_id' => $normalizedUserId,
                'recipient_email' => $user->email,
                'error' => $smtpError,
            ]);
            return;
        }

        try {
            if ($mailable) {
                Mail::to($user->email)->send($mailable);
            } else {
                Mail::raw($body, function ($message) use ($user, $subject): void {
                    $message->to($user->email)->subject($subject);
                });
            }
        } catch (\Throwable $e) {
            Log::error($context, [
                'recipient_user_id' => $normalizedUserId,
                'recipient_email' => $user->email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private static function buildSignatureInvitationEmailBody(string $creatorName, string $workflowName, ?string $actionUrl = null): string
    {
        $body = "Bonjour,\n\nVous venez de recevoir une demande de signature sur la plateforme E-administration de la part de {$creatorName} concernant le workflow \"{$workflowName}\".\n\nAfin de signer le(s) document(s) en question, cliquez sur le lien ci-dessous ou recopiez-le dans la barre d'adresse de votre navigateur :\n";

        if (is_string($actionUrl) && trim($actionUrl) !== '') {
            $body .= trim($actionUrl) . "\n";
        }

        return $body . "\n";
    }

    /**
     * Notifie un utilisateur qu'un template lui a ete partage.
     */
    public static function templateShared(object $template, string $recipientId, string $sharedByName): void
    {
        self::notify(
            recipientId: $recipientId,
            type: 'info',
            title: 'Template partage',
            message: sprintf('Le template "%s" vous a ete partage par %s.', $template->name ?? 'Sans nom', $sharedByName),
            actionUrl: route('shared-templates.index')
        );
    }

    /**
     * Notifie le destinataire d'un message chat direct.
     */
    public static function chatMessageReceived(object $message, string $senderName): void
    {
        $recipientId = (string) ($message->recipient_id ?? '');
        $senderId = (string) ($message->sender_id ?? '');
        if ($recipientId === '' || $recipientId === $senderId) {
            return;
        }

        self::notify(
            recipientId: $recipientId,
            type: 'info',
            title: 'Nouveau message',
            message: sprintf('%s vous a envoye un message.', $senderName),
            // Ouvre directement la conversation avec l'expéditeur
            actionUrl: route('chat.index', ['with' => $senderId])
        );
    }

    /**
     * Notifie les assignees des etapes lors de la creation d'un workflow.
     */
    public static function workflowStepsAssigned(object $workflow, iterable $steps, string $actorName): void
    {
        $notified = [];
        foreach ($steps as $step) {
            $assigneeId = (string) ($step->assignee_id ?? '');
            if ($assigneeId === '' || isset($notified[$assigneeId])) {
                continue;
            }

            $notified[$assigneeId] = true;

            self::notify(
                recipientId: $assigneeId,
                type: 'workflow',
                title: 'Etape de workflow assignee',
                message: sprintf('Vous etes assigne a une etape du workflow "%s" par %s.', $workflow->name ?? 'Sans nom', $actorName),
                actionUrl: route('workflows.index') . '#en-cours',
                workflowId: (string) ($workflow->id ?? null)
            );
        }
    }

    /**
     * Notifie l'assigne de la premiere etape a l'execution.
     */
    public static function workflowExecutionStarted(object $workflow, object $firstStep, string $actorName): void
    {
        $assigneeId = (string) ($firstStep->assignee_id ?? '');
        if ($assigneeId === '') {
            return;
        }

        self::notify(
            recipientId: $assigneeId,
            type: 'workflow',
            title: 'Workflow demarre',
            message: sprintf('Le workflow "%s" a ete lance par %s.', $workflow->name ?? 'Sans nom', $actorName),
            actionUrl: route('workflows.index') . '#en-cours',
            workflowId: (string) ($workflow->id ?? null)
        );

        $workflowName = (string) ($workflow->name ?? 'Sans nom');
        $actionUrl = route('workflows.index') . '#en-cours';
        $stepName = trim((string) ($firstStep->name ?? '')) !== '' ? (string) $firstStep->name : 'Première étape';
        $assigneeName = self::userDisplayName($assigneeId);
        $isSignature = !empty($firstStep->requires_signature);

        $emailBody = "Bonjour,\n\nLe workflow \"{$workflowName}\" a été lancé par {$actorName}.\n\nVous êtes assigné à la première étape pour traiter la demande.\n";

        $mailable = null;
        if ($isSignature) {
            $emailBody = self::buildSignatureInvitationEmailBody($actorName, $workflowName, $actionUrl);
            $subject = 'Demande de signature : ' . $workflowName;
            $mailable = self::buildSignatureInvitationMailable($workflow, $firstStep, $assigneeId, $actorName, $actionUrl);
        } else {
            $subject = sprintf('Workflow démarré : %s', $workflowName);
            $mailable = self::stageMail(
                $subject,
                'Une validation vous est demandée',
                'warning',
                $assigneeName,
                [
                    "Le workflow « {$workflowName} » vient d'être lancé par {$actorName}.",
                    'Vous êtes assigné à la première étape. Merci de l\'examiner et de donner suite dans les meilleurs délais.',
                ],
                ['Workflow' => $workflowName, 'Étape' => $stepName, 'Lancé par' => $actorName, 'Date' => now()->format('d/m/Y à H:i')],
                'Ouvrir mes workflows',
                $actionUrl
            );
        }

        self::sendWorkflowEmailToUser(
            $assigneeId,
            $subject,
            $emailBody,
            'WorkflowExecutionStarted email failed',
            $actionUrl,
            $mailable
        );

        // Parties prenantes (destinataires de l'étape « Notifications »).
        self::notifyStakeholders(
            $workflow,
            $isSignature ? 'onSignatureStep' : 'onValidationStep',
            fn () => self::stageMail(
                ($isSignature ? 'Étape de signature en cours : ' : 'Étape de validation en cours : ') . $workflowName,
                $isSignature ? 'Étape de signature en cours' : 'Étape de validation en cours',
                'info',
                'Madame, Monsieur',
                ["Le workflow « {$workflowName} » vient d'être lancé par {$actorName}."],
                ['Workflow' => $workflowName, 'Étape' => $stepName, 'Assigné à' => $assigneeName, 'Date' => now()->format('d/m/Y à H:i')],
                'Suivre le workflow',
                $actionUrl
            ),
            'step' . (int) ($firstStep->order ?? 1)
        );
    }

    /**
     * Notifie l'assigne de la prochaine etape lors d'une avancee.
     */
    public static function workflowStepAdvanced(object $workflow, int $nextStepOrder, string $actorName): void
    {
        $nextStep = null;
        if (method_exists($workflow, 'steps')) {
            $nextStep = $workflow->steps()->where('order', $nextStepOrder)->first();
        }

        $assigneeId = (string) ($nextStep->assignee_id ?? '');
        if ($assigneeId === '') {
            return;
        }

        self::notify(
            recipientId: $assigneeId,
            type: 'workflow',
            title: 'Etape suivante du workflow',
            message: sprintf('Le workflow "%s" a avance a votre etape par %s.', $workflow->name ?? 'Sans nom', $actorName),
            actionUrl: route('workflows.index') . '#en-cours',
            workflowId: (string) ($workflow->id ?? null)
        );

        $stepName = trim((string) ($nextStep->name ?? '')) !== '' ? (string) $nextStep->name : 'Votre étape';
        $workflowName = (string) ($workflow->name ?? 'Sans nom');
        $actionUrl = route('workflows.index') . '#en-cours';
        $assigneeName = self::userDisplayName($assigneeId);
        $isSignature = !empty($nextStep->requires_signature);
        $emailBody = "Bonjour,\n\nLe workflow \"{$workflowName}\" est maintenant à votre étape \"{$stepName}\".\nIl a été avancé par {$actorName}.\n";

        $mailable = null;
        if ($isSignature) {
            $emailBody = self::buildSignatureInvitationEmailBody($actorName, $workflowName, $actionUrl);
            $subject = 'Demande de signature : ' . $workflowName;
            $mailable = self::buildSignatureInvitationMailable($workflow, $nextStep, $assigneeId, $actorName, $actionUrl);
        } else {
            $subject = sprintf('Étape du workflow : %s', $workflowName);
            $mailable = self::stageMail(
                $subject,
                'Le workflow est arrivé à votre étape',
                'warning',
                $assigneeName,
                [
                    "Le workflow « {$workflowName} » vient d'arriver à votre étape, après l'action de {$actorName}.",
                    'Merci de l\'examiner et de donner suite dans les meilleurs délais.',
                ],
                ['Workflow' => $workflowName, 'Étape' => $stepName, 'Transmis par' => $actorName, 'Date' => now()->format('d/m/Y à H:i')],
                'Ouvrir mes workflows',
                $actionUrl
            );
        }

        self::sendWorkflowEmailToUser(
            $assigneeId,
            $subject,
            $emailBody,
            'WorkflowStepAdvanced email failed',
            $actionUrl,
            $mailable
        );

        // Parties prenantes : étape en cours (validation ou signature).
        self::notifyStakeholders(
            $workflow,
            $isSignature ? 'onSignatureStep' : 'onValidationStep',
            fn () => self::stageMail(
                ($isSignature ? 'Étape de signature en cours : ' : 'Étape de validation en cours : ') . $workflowName,
                $isSignature ? 'Étape de signature en cours' : 'Étape de validation en cours',
                'info',
                'Madame, Monsieur',
                ["Le workflow « {$workflowName} » est passé à l'étape suivante, après l'action de {$actorName}."],
                ['Workflow' => $workflowName, 'Étape' => $stepName, 'Assigné à' => $assigneeName, 'Date' => now()->format('d/m/Y à H:i')],
                'Suivre le workflow',
                $actionUrl
            ),
            'step' . $nextStepOrder
        );

        // Parties prenantes : toutes les validations sont terminées (la suite est une signature).
        try {
            $allSteps = $workflow->steps()->orderBy('order')->get();
            $previous = $allSteps->firstWhere('order', $nextStepOrder - 1);
            $validationsLeft = $allSteps->filter(fn ($s) => (int) $s->order >= $nextStepOrder && empty($s->requires_signature))->count();
            if ($previous && empty($previous->requires_signature) && $validationsLeft === 0) {
                self::notifyStakeholders(
                    $workflow,
                    'onApproved',
                    fn () => self::stageMail(
                        'Workflow approuvé : ' . $workflowName,
                        'Le workflow a été approuvé',
                        'success',
                        'Madame, Monsieur',
                        ["Toutes les étapes de validation du workflow « {$workflowName} » ont été approuvées.", 'Il passe maintenant à l\'étape de signature.'],
                        ['Workflow' => $workflowName, 'Dernière validation par' => $actorName, 'Date' => now()->format('d/m/Y à H:i')],
                        'Suivre le workflow',
                        $actionUrl
                    ),
                    'validations'
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Workflow approbation: notification impossible', ['workflow_id' => $workflow->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    // ── Congés : circuit de validation (valideurs + agent) ───────────────────

    private static ?array $mailDefaults = null;

    /** Mémorise la configuration courrier d'origine pour ne pas « hériter » du SMTP d'une autre administration. */
    private static function snapshotMailDefaults(): void
    {
        self::$mailDefaults ??= config('mail');
    }

    private static function restoreMailDefaults(): void
    {
        if (self::$mailDefaults !== null) {
            config(['mail' => self::$mailDefaults]);
            Mail::purge('smtp');
        }
    }

    private static function leaveDetails(\App\Models\PersonnelLeaveRequest $leave): array
    {
        $leave->loadMissing(['employee', 'leaveType']);
        $fmt = fn ($d) => $d ? $d->format('d/m/Y') : '-';
        $days = $leave->approved_days ?? $leave->requested_days;

        return [
            'Agent' => (string) ($leave->employee?->full_name ?: '-'),
            'Matricule' => (string) ($leave->employee?->employee_number ?: '-'),
            'Type de congé' => (string) ($leave->leaveType?->name ?: '-'),
            'Période' => 'du ' . $fmt($leave->start_date) . ' au ' . $fmt($leave->end_date),
            'Durée' => $days !== null ? rtrim(rtrim(number_format((float) $days, 2, ',', ''), '0'), ',') . ' jour(s)' : '-',
        ];
    }

    private static function leaveValidationUrl(): string
    {
        return route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'leave', 'leave_subtab' => 'validation']);
    }

    private static function leaveAgentSpaceUrl(): string
    {
        return route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'agent-space', 'agent_space_tab' => 'leave']);
    }

    /** Valideur : notification dans l'application + e-mail (SMTP de son administration). */
    private static function notifyLeaveApprover(\App\Models\PersonnelLeaveRequest $leave, string $approverId, string $headline, string $intro): void
    {
        if (trim($approverId) === '') {
            return;
        }
        $wfKey = is_array($leave->metadata['approval_workflow'] ?? null) ? $leave->metadata['approval_workflow'] : [];
        $stamp = md5(($wfKey['step_assigned_at'] ?? '') . '|' . ($wfKey['last_reminder_at'] ?? '') . '|' . ($wfKey['last_absence_alert_at'] ?? '') . '|' . (int) ($wfKey['current_step_index'] ?? 0));
        if (!\Illuminate\Support\Facades\Cache::add("leave-mail:{$leave->id}:approver:{$approverId}:{$stamp}", 1, 120)) {
            return;
        }

        $details = self::leaveDetails($leave);
        $url = self::leaveValidationUrl();
        $name = self::userDisplayName($approverId);

        self::notify(
            recipientId: $approverId,
            type: 'workflow',
            title: 'Demande de congé à valider',
            message: sprintf('%s — %s (%s).', $details['Agent'], $details['Type de congé'], $details['Période']),
            actionUrl: $url
        );

        self::restoreMailDefaults();
        self::sendWorkflowEmailToUser(
            $approverId,
            'Demande de congé à valider : ' . $details['Agent'],
            "Bonjour {$name},\n\n{$intro}\n\n" . collect($details)->map(fn ($v, $k) => "{$k} : {$v}")->implode("\n") . "\n\nValider : {$url}\n",
            'LeaveApprover email failed',
            $url,
            self::stageMail(
                'Demande de congé à valider : ' . $details['Agent'],
                $headline,
                'info',
                $name,
                [$intro, 'Merci de la traiter depuis l\'application (Gestion du personnel > Congés > Validation).'],
                $details,
                'Ouvrir la validation',
                $url
            )
        );
    }

    /** Agent : e-mail à l'adresse de sa fiche, avec le SMTP de SON administration + notification s'il a un compte. */
    private static function notifyLeaveEmployee(\App\Models\PersonnelLeaveRequest $leave, string $stage, string $subject, string $headline, string $tone, array $paragraphs, array $extraDetails = []): void
    {
        $leave->loadMissing(['employee', 'leaveType']);
        $employee = $leave->employee;
        if (!$employee) {
            return;
        }
        if (!\Illuminate\Support\Facades\Cache::add("leave-mail:{$leave->id}:employee:{$stage}:" . ($leave->updated_at?->timestamp ?? 0), 1, 120)) {
            return;
        }

        $url = self::leaveAgentSpaceUrl();
        $details = array_merge(self::leaveDetails($leave), $extraDetails);

        $linkedUserId = (string) ($employee->linked_user_id ?? '');
        if ($linkedUserId !== '') {
            self::notify(
                recipientId: $linkedUserId,
                type: 'workflow',
                title: $headline,
                message: sprintf('%s — %s. %s', $details['Type de congé'], $details['Période'], $paragraphs[0] ?? ''),
                actionUrl: $url
            );
        }

        $email = trim((string) ($employee->email ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            self::restoreMailDefaults();
            $smtp = $employee->administration_id
                ? AdministrationSmtpSetting::forAdministration(
                    (string) $employee->administration_id,
                    $employee->administration_type === 'recipient' ? 'recipient' : 'emitter'
                )
                : null;
            if ($smtp && $smtp->mail_host && $smtp->mail_from_address) {
                self::applyWorkflowScopedSmtpConfiguration($smtp);
            }
            Mail::to($email)->send(self::stageMail(
                $subject,
                $headline,
                $tone,
                (string) ($employee->full_name ?: 'Madame, Monsieur'),
                $paragraphs,
                $details,
                'Voir mes congés',
                $url
            ));
        } catch (\Throwable $e) {
            Log::error('LeaveEmployee email failed', [
                'leave_request_id' => $leave->id,
                'stage' => $stage,
                'recipient_email' => $email,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** Demande déposée : le premier valideur est prévenu, l'agent reçoit un accusé. */
    public static function leaveRequestSubmitted(\App\Models\PersonnelLeaveRequest $leave): void
    {
        self::snapshotMailDefaults();
        try {
            $wf = is_array($leave->metadata['approval_workflow'] ?? null) ? $leave->metadata['approval_workflow'] : [];
            $approverId = (string) ($wf['current_approver_user_id'] ?? '');
            $agent = (string) ($leave->loadMissing('employee')->employee?->full_name ?: 'Un agent');

            if ($approverId !== '') {
                self::notifyLeaveApprover(
                    $leave,
                    $approverId,
                    'Une demande de congé attend votre validation',
                    "{$agent} a déposé une demande de congé qui attend votre validation."
                );
            }

            $paragraphs = ['Votre demande de congé a bien été enregistrée.'];
            if ($approverId !== '') {
                $paragraphs[] = 'Elle a été transmise à ' . self::userDisplayName($approverId) . ' pour validation.';
            }
            self::notifyLeaveEmployee($leave, 'submitted', 'Demande de congé enregistrée', 'Votre demande de congé est enregistrée', 'info', $paragraphs);
        } catch (\Throwable $e) {
            Log::warning('Congé: notifications de dépôt impossibles', ['leave_request_id' => $leave->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** Étape intermédiaire validée : le valideur suivant est prévenu, l'agent suit l'avancement. */
    public static function leaveStepAdvanced(\App\Models\PersonnelLeaveRequest $leave, string $actorName, ?string $comment = null): void
    {
        self::snapshotMailDefaults();
        try {
            $wf = is_array($leave->metadata['approval_workflow'] ?? null) ? $leave->metadata['approval_workflow'] : [];
            $nextId = (string) ($wf['current_approver_user_id'] ?? '');
            $agent = (string) ($leave->loadMissing('employee')->employee?->full_name ?: 'Un agent');

            if ($nextId !== '') {
                self::notifyLeaveApprover(
                    $leave,
                    $nextId,
                    'Une demande de congé attend votre validation',
                    "La demande de congé de {$agent} a été validée par {$actorName} et vous est transmise pour validation."
                );
            }

            $paragraphs = ["Votre demande de congé a été validée par {$actorName}."];
            if ($nextId !== '') {
                $paragraphs[] = 'Elle a été transmise à ' . self::userDisplayName($nextId) . ' pour l\'étape suivante.';
            }
            self::notifyLeaveEmployee(
                $leave,
                'step-' . (int) ($wf['current_step_index'] ?? 0),
                'Votre demande de congé avance',
                'Votre demande de congé a été validée à une étape',
                'success',
                $paragraphs,
                $comment ? ['Commentaire' => $comment] : []
            );
        } catch (\Throwable $e) {
            Log::warning('Congé: notifications d\'étape impossibles', ['leave_request_id' => $leave->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** Valideur absent : l'étape est transférée à son intérimaire (même niveau). */
    public static function leaveRelayedToInterim(\App\Models\PersonnelLeaveRequest $leave, string $absentId, string $interimId): void
    {
        self::snapshotMailDefaults();
        try {
            $agent = (string) ($leave->loadMissing('employee')->employee?->full_name ?: 'Un agent');
            $absentName = self::userDisplayName($absentId);

            self::notifyLeaveApprover(
                $leave,
                $interimId,
                'Une demande de congé vous est transmise en intérim',
                "{$absentName} étant indisponible (absence ou délégation), la demande de congé de {$agent} vous est transmise pour validation (intérim)."
            );
            self::notify(
                recipientId: $absentId,
                type: 'workflow',
                title: 'Demande de congé transmise à votre intérimaire',
                message: sprintf('La demande de %s a été transmise à %s pendant votre absence.', $agent, self::userDisplayName($interimId)),
                actionUrl: self::leaveValidationUrl()
            );
            self::notifyLeaveEmployee(
                $leave,
                'relay-' . (int) ($leave->metadata['approval_workflow']['current_step_index'] ?? 0),
                'Votre demande de congé a été transmise à un intérimaire',
                'Votre demande de congé suit son cours',
                'info',
                ['Le valideur étant absent, votre demande a été transmise à ' . self::userDisplayName($interimId) . ' (intérim).']
            );
        } catch (\Throwable $e) {
            Log::warning('Congé: notifications de relais impossibles', ['leave_request_id' => $leave->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** Valideur absent sans intérimaire disponible : alerte de l'agent et rappel au valideur. */
    public static function leaveApproverAbsentNoInterim(\App\Models\PersonnelLeaveRequest $leave, string $absentId): void
    {
        self::snapshotMailDefaults();
        try {
            $agent = (string) ($leave->loadMissing('employee')->employee?->full_name ?: 'Un agent');
            self::notifyLeaveApprover(
                $leave,
                $absentId,
                'Rappel : demande de congé en attente',
                "La demande de congé de {$agent} attend toujours votre validation. Aucun intérimaire de même niveau n'est disponible."
            );
            self::notifyLeaveEmployee(
                $leave,
                'absent-' . now()->format('Ymd'),
                'Votre demande de congé est en attente',
                'Votre demande de congé est en attente',
                'warning',
                ['Le valideur est actuellement absent et aucun intérimaire n\'est disponible. Votre demande reste en attente de validation.']
            );
        } catch (\Throwable $e) {
            Log::warning('Congé: alerte valideur absent impossible', ['leave_request_id' => $leave->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** Rappel au valideur présent qui n'a pas traité la demande. */
    public static function leaveApproverReminder(\App\Models\PersonnelLeaveRequest $leave): void
    {
        self::snapshotMailDefaults();
        try {
            $wf = is_array($leave->metadata['approval_workflow'] ?? null) ? $leave->metadata['approval_workflow'] : [];
            $approverId = (string) ($wf['current_approver_user_id'] ?? '');
            $agent = (string) ($leave->loadMissing('employee')->employee?->full_name ?: 'Un agent');
            if ($approverId !== '') {
                self::notifyLeaveApprover(
                    $leave,
                    $approverId,
                    'Rappel : demande de congé en attente de validation',
                    "Rappel : la demande de congé de {$agent} attend votre validation depuis plus de " . \App\Services\Personnel\LeaveApproverRelayService::REMINDER_AFTER_HOURS . ' heures.'
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Congé: rappel au valideur impossible', ['leave_request_id' => $leave->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** Supérieur modifié sur la fiche agent : le nouveau valideur courant est prévenu. */
    public static function leaveApproverChanged(\App\Models\PersonnelLeaveRequest $leave, string $previousApproverId): void
    {
        self::snapshotMailDefaults();
        try {
            $wf = is_array($leave->metadata['approval_workflow'] ?? null) ? $leave->metadata['approval_workflow'] : [];
            $approverId = (string) ($wf['current_approver_user_id'] ?? '');
            $agent = (string) ($leave->loadMissing('employee')->employee?->full_name ?: 'Un agent');
            if ($approverId !== '') {
                self::notifyLeaveApprover(
                    $leave,
                    $approverId,
                    'Une demande de congé attend votre validation',
                    "Suite à un changement de supérieur hiérarchique, la demande de congé de {$agent} vous est désormais transmise pour validation."
                );
            }
            if ($previousApproverId !== '' && $previousApproverId !== $approverId) {
                self::notify(
                    recipientId: $previousApproverId,
                    type: 'workflow',
                    title: 'Demande de congé retirée de votre circuit',
                    message: sprintf('La demande de %s n\'est plus dans votre circuit de validation (changement de supérieur).', $agent),
                    actionUrl: self::leaveValidationUrl()
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Congé: notification de changement de circuit impossible', ['leave_request_id' => $leave->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** Décision finale (approuvée / refusée / annulée) : l'agent est informé. */
    public static function leaveDecided(\App\Models\PersonnelLeaveRequest $leave, string $actorName): void
    {
        self::snapshotMailDefaults();
        try {
            $comment = trim((string) ($leave->hr_comments ?? ''));
            $extra = $comment !== '' ? ['Commentaire' => $comment] : [];

            if ($leave->status === 'approved') {
                $hasDocs = !empty($leave->metadata['generated_documents']);
                self::notifyLeaveEmployee(
                    $leave,
                    'approved',
                    'Votre demande de congé est approuvée',
                    'Votre demande de congé est approuvée',
                    'success',
                    array_values(array_filter([
                        "Votre demande de congé a été définitivement approuvée (dernière validation : {$actorName}).",
                        $hasDocs ? 'Votre titre de congé et votre décision de congé sont disponibles dans votre espace agent.' : null,
                    ])),
                    $extra
                );
            } elseif ($leave->status === 'rejected') {
                self::notifyLeaveEmployee($leave, 'rejected', 'Votre demande de congé est refusée', 'Votre demande de congé est refusée', 'danger',
                    ["Votre demande de congé a été refusée par {$actorName}."], $extra);
            } elseif ($leave->status === 'cancelled') {
                self::notifyLeaveEmployee($leave, 'cancelled', 'Votre demande de congé est annulée', 'Votre demande de congé est annulée', 'warning',
                    ["Votre demande de congé a été annulée par {$actorName}."], $extra);
            }
        } catch (\Throwable $e) {
            Log::warning('Congé: notification de décision impossible', ['leave_request_id' => $leave->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    // ── Planning de congé : circuit de validation + invitation à déposer la demande ─────────

    private static function planDetails(\App\Models\PersonnelLeavePlan $plan): array
    {
        $plan->loadMissing('employee');
        $days = rtrim(rtrim(number_format((float) $plan->planned_days, 2, ',', ''), '0'), ',');

        return [
            'Agent' => (string) ($plan->employee?->full_name ?: '-'),
            'Matricule' => (string) ($plan->employee?->employee_number ?: '-'),
            'Année' => (string) $plan->plan_year,
            'Congé prévisionnel' => 'du ' . $plan->planned_start_date->format('d/m/Y') . ' au ' . $plan->planned_end_date->format('d/m/Y'),
            'Durée' => $days . ' jour(s)',
            'Date de retour' => $plan->returnDate()->format('d/m/Y'),
        ];
    }

    /** Valideur du planning : notification + e-mail. */
    private static function notifyPlanApprover(\App\Models\PersonnelLeavePlan $plan, string $approverId, string $headline, string $intro): void
    {
        if (trim($approverId) === '') {
            return;
        }
        $wf = is_array($plan->metadata['approval_workflow'] ?? null) ? $plan->metadata['approval_workflow'] : [];
        $stamp = md5(($wf['step_assigned_at'] ?? '') . '|' . (int) ($wf['current_step_index'] ?? 0) . '|' . $approverId);
        if (!\Illuminate\Support\Facades\Cache::add("plan-mail:{$plan->id}:approver:{$stamp}", 1, 120)) {
            return;
        }

        $details = self::planDetails($plan);
        $url = route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'leave', 'leave_subtab' => 'validation']);
        $name = self::userDisplayName($approverId);

        self::notify(
            recipientId: $approverId,
            type: 'workflow',
            title: 'Planning de congé à valider',
            message: sprintf('%s — %s.', $details['Agent'], $details['Congé prévisionnel']),
            actionUrl: $url
        );

        self::restoreMailDefaults();
        self::sendWorkflowEmailToUser(
            $approverId,
            'Planning de congé à valider : ' . $details['Agent'],
            "Bonjour {$name},\n\n{$intro}\n\n" . collect($details)->map(fn ($v, $k) => "{$k} : {$v}")->implode("\n") . "\n\nValider : {$url}\n",
            'LeavePlanApprover email failed',
            $url,
            self::stageMail(
                'Planning de congé à valider : ' . $details['Agent'],
                $headline,
                'info',
                $name,
                [$intro, 'Merci de le traiter depuis l\'application (Gestion du personnel > Congés > Validation).'],
                $details,
                'Ouvrir la validation',
                $url
            )
        );
    }

    /** Agent : notification (s'il a un compte) + e-mail avec le SMTP de son administration. */
    private static function notifyPlanEmployee(\App\Models\PersonnelLeavePlan $plan, string $stage, string $subject, string $headline, string $tone, array $paragraphs, string $buttonLabel = 'Voir mon planning', ?string $url = null): void
    {
        $plan->loadMissing('employee');
        $employee = $plan->employee;
        if (!$employee) {
            return;
        }
        if (!\Illuminate\Support\Facades\Cache::add("plan-mail:{$plan->id}:employee:{$stage}:" . ($plan->updated_at?->timestamp ?? 0), 1, 120)) {
            return;
        }

        $url ??= route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'agent-space', 'agent_space_tab' => 'leave_plan']);
        $details = self::planDetails($plan);

        $linkedUserId = (string) ($employee->linked_user_id ?? '');
        if ($linkedUserId !== '') {
            self::notify(recipientId: $linkedUserId, type: 'workflow', title: $headline, message: sprintf('%s. %s', $details['Congé prévisionnel'], $paragraphs[0] ?? ''), actionUrl: $url);
        }

        $email = trim((string) ($employee->email ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            self::restoreMailDefaults();
            $smtp = $employee->administration_id
                ? AdministrationSmtpSetting::forAdministration(
                    (string) $employee->administration_id,
                    $employee->administration_type === 'recipient' ? 'recipient' : 'emitter'
                )
                : null;
            if ($smtp && $smtp->mail_host && $smtp->mail_from_address) {
                self::applyWorkflowScopedSmtpConfiguration($smtp);
            }
            Mail::to($email)->send(self::stageMail($subject, $headline, $tone, (string) ($employee->full_name ?: 'Madame, Monsieur'), $paragraphs, $details, $buttonLabel, $url));
        } catch (\Throwable $e) {
            Log::error('LeavePlanEmployee email failed', ['plan_id' => $plan->id, 'stage' => $stage, 'recipient_email' => $email, 'error' => $e->getMessage()]);
        }
    }

    public static function planSubmitted(\App\Models\PersonnelLeavePlan $plan): void
    {
        self::snapshotMailDefaults();
        try {
            $approverId = $plan->currentApproverId();
            $agent = (string) ($plan->loadMissing('employee')->employee?->full_name ?: 'Un agent');
            if ($approverId !== '') {
                self::notifyPlanApprover($plan, $approverId, 'Un planning de congé attend votre validation', "{$agent} a proposé une date prévisionnelle de congé qui attend votre validation.");
            }
            $paragraphs = ['Votre date prévisionnelle de congé a bien été enregistrée.'];
            if ($approverId !== '') {
                $paragraphs[] = 'Elle a été transmise à ' . self::userDisplayName($approverId) . ' pour validation.';
            }
            self::notifyPlanEmployee($plan, 'submitted', 'Planning de congé enregistré', 'Votre planning de congé est enregistré', 'info', $paragraphs);
        } catch (\Throwable $e) {
            Log::warning('Planning congé: notifications de dépôt impossibles', ['plan_id' => $plan->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    public static function planStepAdvanced(\App\Models\PersonnelLeavePlan $plan, string $actorName, ?string $comment = null): void
    {
        self::snapshotMailDefaults();
        try {
            $approverId = $plan->currentApproverId();
            if ($approverId !== '') {
                self::notifyPlanApprover($plan, $approverId, 'Un planning de congé attend votre validation', "Le planning a été validé par {$actorName} et attend maintenant votre validation.");
            }
            $paragraphs = ["Votre planning de congé a été validé par {$actorName} et transmis au niveau suivant" . ($approverId !== '' ? ' (' . self::userDisplayName($approverId) . ').' : '.')];
            if (trim((string) $comment) !== '') {
                $paragraphs[] = 'Commentaire : ' . trim((string) $comment);
            }
            self::notifyPlanEmployee($plan, 'advanced' . (int) data_get($plan->metadata, 'approval_workflow.current_step_index', 0), 'Planning de congé : étape validée', 'Votre planning de congé avance', 'info', $paragraphs);
        } catch (\Throwable $e) {
            Log::warning('Planning congé: notification d\'étape impossible', ['plan_id' => $plan->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    public static function planDecided(\App\Models\PersonnelLeavePlan $plan, string $actorName): void
    {
        self::snapshotMailDefaults();
        try {
            $comment = trim((string) ($plan->manager_comments ?? ''));
            $extra = $comment !== '' ? ['Commentaire : ' . $comment] : [];
            if ($plan->status === 'approved') {
                self::notifyPlanEmployee($plan, 'approved', 'Votre planning de congé est validé', 'Votre planning de congé est validé', 'success', array_merge([
                    "Votre date prévisionnelle de congé a été validée par toute la chaîne hiérarchique (dernière validation : {$actorName}).",
                    'Un mois avant la date prévue, vous recevrez un e-mail vous invitant à déposer votre demande de congé.',
                ], $extra));
            } elseif ($plan->status === 'rejected') {
                self::notifyPlanEmployee($plan, 'rejected', 'Votre planning de congé est refusé', 'Votre planning de congé est refusé', 'danger',
                    array_merge(["Votre date prévisionnelle de congé a été refusée par {$actorName}. Vous pouvez en proposer une nouvelle."], $extra));
            } elseif ($plan->status === 'cancelled') {
                self::notifyPlanEmployee($plan, 'cancelled', 'Votre planning de congé est annulé', 'Votre planning de congé est annulé', 'warning',
                    ["Votre date prévisionnelle de congé a été annulée par {$actorName}."]);
            }
        } catch (\Throwable $e) {
            Log::warning('Planning congé: notification de décision impossible', ['plan_id' => $plan->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** Invitation à déposer la demande de congé (J-1 mois), puis relance (+2 jours). */
    public static function planRequestInvite(\App\Models\PersonnelLeavePlan $plan, bool $isReminder): void
    {
        self::snapshotMailDefaults();
        try {
            $start = $plan->planned_start_date->format('d/m/Y');
            $url = route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'agent-space', 'agent_space_tab' => 'leave']);
            if ($isReminder) {
                self::notifyPlanEmployee($plan, 'reminder', 'Relance : déposez votre demande de congé', 'Relance : votre demande de congé n\'est pas encore déposée', 'warning', [
                    "Votre congé prévisionnel débute le {$start} et vous n'avez pas encore déposé votre demande de congé.",
                    'Merci de la déposer sans tarder depuis votre espace agent (Congés).',
                ], 'Faire ma demande de congé', $url);
            } else {
                self::notifyPlanEmployee($plan, 'invite', 'Pensez à déposer votre demande de congé', 'Il est temps de déposer votre demande de congé', 'info', [
                    "Votre congé prévisionnel, validé dans le planning, débute le {$start} (dans un mois).",
                    'Merci de faire dès maintenant votre demande de congé depuis votre espace agent (Congés).',
                ], 'Faire ma demande de congé', $url);
            }
        } catch (\Throwable $e) {
            Log::warning('Planning congé: invitation impossible', ['plan_id' => $plan->id ?? null, 'error' => $e->getMessage()]);
        }
    }

    public static function workflowCompleted(object $workflow, string $actorName): void
    {
        $creatorId = (string) ($workflow->created_by ?? '');
        if ($creatorId === '') {
            return;
        }

        self::notify(
            recipientId: $creatorId,
            type: 'workflow',
            title: 'Workflow terminé',
            message: sprintf('Le workflow "%s" a ete termine par %s.', $workflow->name ?? 'Sans nom', $actorName),
            actionUrl: route('workflows.index') . '#termine',
            workflowId: (string) ($workflow->id ?? null)
        );

        $workflowName = (string) ($workflow->name ?? 'Sans nom');
        $actionUrl = route('workflows.index') . '#termine';
        $creatorName = self::userDisplayName($creatorId);

        // Bouton « Télécharger une copie » (PDF signé, ou ZIP s'il y a plusieurs documents), lien valable 7 jours.
        $download = null;
        try {
            $download = self::signedDownloadButton($workflow);
        } catch (\Throwable $e) {
            Log::warning('Workflow terminé: lien de téléchargement indisponible', ['workflow_id' => $workflow->id ?? null, 'error' => $e->getMessage()]);
        }
        $btnLabel = $download['label'] ?? 'Voir le workflow';
        $btnUrl   = $download['url'] ?? $actionUrl;

        self::sendWorkflowEmailToUser(
            $creatorId,
            sprintf('Workflow terminé : %s', $workflowName),
            "Bonjour,\n\nLe workflow \"{$workflowName}\" est terminé.\nIl a été clôturé par {$actorName}.\n"
                . ($download ? "\n{$btnLabel} (lien valable 7 jours) :\n{$btnUrl}\n" : ''),
            'WorkflowCompleted email failed',
            $actionUrl,
            self::stageMail(
                sprintf('Workflow terminé : %s', $workflowName),
                'Votre workflow est terminé',
                'success',
                $creatorName,
                ["Le workflow « {$workflowName} » est arrivé au terme de son circuit.", 'Le ou les documents signés sont disponibles dans l\'application.'
                    . ($download ? ' Utilisez le bouton ci-dessous pour en télécharger une copie (lien valable 7 jours).' : '')],
                ['Workflow' => $workflowName, 'Clôturé par' => $actorName, 'Date' => now()->format('d/m/Y à H:i')],
                $btnLabel,
                $btnUrl
            )
        );

        // Signataires et valideurs du circuit (hors initiateur, déjà notifié) : « Workflow terminé » + copie signée.
        try {
            $participantIds = $workflow->steps()
                ->whereNotNull('assignee_id')
                ->pluck('assignee_id')
                ->map(fn ($id) => (string) $id)
                ->unique()
                ->reject(fn ($id) => $id === '' || $id === $creatorId)
                ->values();

            foreach ($participantIds as $participantId) {
                // Évite un double envoi si la clôture est signalée par deux chemins quasi simultanés.
                if (!\Illuminate\Support\Facades\Cache::add("wf-completed-mail:{$workflow->id}:{$participantId}", 1, 300)) {
                    continue;
                }
                self::sendWorkflowEmailToUser(
                    $participantId,
                    sprintf('Workflow terminé : %s', $workflowName),
                    "Bonjour,\n\nLe workflow \"{$workflowName}\" auquel vous avez participé est terminé.\n"
                        . ($download ? "\n{$btnLabel} (lien valable 7 jours) :\n{$btnUrl}\n" : ''),
                    'WorkflowCompleted participant email failed',
                    $actionUrl,
                    self::stageMail(
                        sprintf('Workflow terminé : %s', $workflowName),
                        'Le workflow est terminé',
                        'success',
                        self::userDisplayName($participantId),
                        ["Le workflow « {$workflowName} » auquel vous avez participé est arrivé au terme de son circuit."
                            . ($download ? ' Utilisez le bouton ci-dessous pour télécharger une copie du document signé (lien valable 7 jours).' : '')],
                        ['Workflow' => $workflowName, 'Initiateur' => $creatorName, 'Clôturé par' => $actorName, 'Date' => now()->format('d/m/Y à H:i')],
                        $btnLabel,
                        $btnUrl
                    )
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Workflow terminé: e-mail aux participants impossible', ['workflow_id' => $workflow->id ?? null, 'error' => $e->getMessage()]);
        }

        // Parties prenantes : circuit sans signature = « approuvé » ; puis « document signé disponible ».
        try {
            $hasSignatureStep = $workflow->steps()->where('requires_signature', true)->exists();
            if (!$hasSignatureStep) {
                self::notifyStakeholders(
                    $workflow,
                    'onApproved',
                    fn () => self::stageMail(
                        'Workflow approuvé : ' . $workflowName,
                        'Le workflow a été approuvé',
                        'success',
                        'Madame, Monsieur',
                        ["Toutes les étapes du workflow « {$workflowName} » ont été approuvées."],
                        ['Workflow' => $workflowName, 'Clôturé par' => $actorName, 'Date' => now()->format('d/m/Y à H:i')],
                        'Voir le workflow',
                        $actionUrl
                    ),
                    'completed'
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Workflow approbation: notification impossible', ['workflow_id' => $workflow->id ?? null, 'error' => $e->getMessage()]);
        }

        self::notifyStakeholders(
            $workflow,
            'onCompleted',
            function (array $cfg) use ($workflow, $workflowName, $actorName, $actionUrl) {
                // Les parties prenantes ne reçoivent le lien que si l'option « lien de téléchargement » est cochée.
                $download = null;
                try {
                    $download = !empty($cfg['sendDownloadLink']) ? self::signedDownloadButton($workflow) : null;
                } catch (\Throwable $e) {
                    Log::warning('Workflow terminé: lien parties prenantes indisponible', ['workflow_id' => $workflow->id ?? null, 'error' => $e->getMessage()]);
                }
                return self::stageMail(
                    'Document signé disponible : ' . $workflowName,
                    ($download['count'] ?? 1) > 1 ? 'Les documents signés sont disponibles' : 'Le document signé est disponible',
                    'success',
                    'Madame, Monsieur',
                    ["Le circuit du workflow « {$workflowName} » est terminé : le ou les documents signés sont disponibles."],
                    ['Workflow' => $workflowName, 'Clôturé par' => $actorName, 'Date' => now()->format('d/m/Y à H:i')],
                    $download['label'] ?? 'Voir le workflow',
                    $download['url'] ?? $actionUrl
                );
            },
            'completed'
        );
    }

    /**
     * Workflow rejeté : e-mail au créateur et aux parties prenantes (si l'événement est activé).
     */
    public static function workflowRejected(object $workflow, string $actorName, ?object $execution = null, string $reason = '', ?string $stepName = null): void
    {
        $workflowName = (string) ($workflow->name ?? 'Sans nom');
        $actionUrl = route('workflows.index') . '#rejete';
        $reason = trim($reason);
        $details = ['Workflow' => $workflowName, 'Rejeté par' => $actorName];
        if ($stepName) {
            $details['Étape'] = $stepName;
        }
        if ($reason !== '') {
            $details['Motif'] = $reason;
        }
        $details['Date'] = now()->format('d/m/Y à H:i');

        $creatorId = (string) ($workflow->created_by ?? '');
        if ($creatorId !== '') {
            self::sendWorkflowEmailToUser(
                $creatorId,
                'Workflow rejeté : ' . $workflowName,
                "Bonjour,\n\nLe workflow \"{$workflowName}\" a été rejeté par {$actorName}.\n",
                'WorkflowRejected email failed',
                $actionUrl,
                self::stageMail(
                    'Workflow rejeté : ' . $workflowName,
                    'Votre workflow a été rejeté',
                    'danger',
                    self::userDisplayName($creatorId),
                    ["Le workflow « {$workflowName} » a été rejeté par {$actorName}.", 'Vous pouvez consulter le motif et relancer un nouveau workflow si nécessaire.'],
                    $details,
                    'Voir le workflow',
                    $actionUrl
                )
            );
        }

        self::notifyStakeholders(
            $workflow,
            'onRejected',
            fn () => self::stageMail(
                'Workflow rejeté : ' . $workflowName,
                'Le workflow a été rejeté',
                'danger',
                'Madame, Monsieur',
                ["Le workflow « {$workflowName} » a été rejeté par {$actorName}."],
                $details,
                'Voir le workflow',
                $actionUrl
            ),
            'rejected' . ($execution->id ?? '')
        );
    }

    /**
     * Limite les types aux valeurs enum de la table notifications.
     */
    private static function sanitizeType(string $type): string
    {
        $allowed = ['info', 'validation', 'signature', 'workflow', 'system'];
        $normalized = strtolower(trim($type));

        return in_array($normalized, $allowed, true) ? $normalized : 'info';
    }
}
