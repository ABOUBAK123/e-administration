<?php

namespace App\Services;

use App\Models\ActRequestSubmission;
use App\Models\Document;
use App\Models\DocumentShare;
use App\Models\Notification;
use App\Models\RoutingRule;
use App\Models\SubEntity;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Évaluation des règles de routage (Administration > Routage).
 *
 * Quand un document est partagé à une administration destinataire pour une demande d'acte,
 * on retient la règle active du modèle (template) de l'acte demandé, de plus forte priorité,
 * dont la condition est satisfaite. Sa cible reçoit alors le document dans sa Réception :
 *  - administration destinataire / émettrice : toute l'administration, ou l'entité sous tutelle choisie ;
 *  - utilisateur : cet utilisateur.
 */
class RoutingRuleService
{
    /** Règle retenue pour ce modèle et ce contexte, ou null. Priorité décroissante, puis la plus ancienne. */
    public function matchingRule(?string $templateId, array $context): ?RoutingRule
    {
        if (!$templateId) {
            return null;
        }

        $rules = RoutingRule::query()
            ->where('template_id', $templateId)
            ->where('is_active', true)
            ->orderByDesc('priority')
            ->orderBy('created_at')
            ->get();

        foreach ($rules as $rule) {
            if ($this->conditionMatches($rule, $context)) {
                return $rule;
            }
        }

        return null;
    }

    /** Sans champ de condition : la règle s'applique toujours. */
    public function conditionMatches(RoutingRule $rule, array $context): bool
    {
        $field = trim((string) $rule->condition_field);
        if ($field === '') {
            return true;
        }

        $actual = $this->normalize($context[$this->key($field)] ?? '');
        $expected = $this->normalize($rule->condition_value);

        return match ((string) $rule->condition_operator) {
            '!=' => $actual !== $expected,
            'contains' => $expected === '' || str_contains($actual, $expected),
            default => $actual === $expected,
        };
    }

    /** Valeurs disponibles pour les conditions (clés en minuscules, sans accents : « signé » = « signe »). */
    public function buildContext(Document $document, ?ActRequestSubmission $submission): array
    {
        $signed = (string) $document->status === 'signed';
        $context = [
            'title' => $document->title,
            'document_status' => $document->status,
            // Le champ « signé » (ou « signe ») vaut « signé » dès que le document est signé.
            'signe' => $signed ? 'signé' : '',
            'copies' => (string) ($submission->copies ?? ''),
        ];

        if ($submission) {
            foreach (['status', 'motif', 'requested_document_name', 'direction_code', 'applicant_full_name',
                'applicant_email', 'applicant_phone', 'tracking_number'] as $key) {
                $context[$key] = $submission->{$key};
            }
            foreach ((array) ($submission->applicant_payload ?? []) as $key => $value) {
                if (is_scalar($value)) {
                    $context[$this->key((string) $key)] ??= $value;
                }
            }
        }

        // Le statut du document prime sur celui de la demande dès qu'il est signé.
        if ($signed) {
            $context['status'] = $context['statut'] = 'signé';
        }

        $out = [];
        foreach ($context as $key => $value) {
            $out[$this->key((string) $key)] = $value;
        }

        return $out;
    }

    /**
     * Déclenché quand un document passe à « signé » : applique la règle de son template (priorité décroissante).
     * Ne lève jamais d'exception.
     */
    public function routeOnSignature(Document $document): void
    {
        try {
            $submission = ActRequestSubmission::query()
                ->with('requestedAct')
                ->where('auto_generated_document_id', $document->id)
                ->latest('created_at')
                ->first();

            $templateId = $document->source_template_id
                ?? $submission?->requestedAct?->auto_template_id;
            if (!$templateId) {
                return;
            }

            $rule = $this->matchingRule((string) $templateId, $this->buildContext($document, $submission));
            if (!$rule) {
                return;
            }

            $sharedBy = (string) (\Illuminate\Support\Facades\Auth::id() ?: ($document->owner_id ?? ''));
            $created = $this->apply($rule, $document, $submission, null, $sharedBy ?: null);

            Log::info('RoutingRuleService: document signé acheminé', [
                'document_id' => (string) $document->id,
                'rule_id' => (string) $rule->id,
                'destinataires' => $created,
            ]);
        } catch (\Throwable $e) {
            Log::warning('RoutingRuleService: routage à la signature ignoré', [
                'document_id' => (string) $document->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Rejoue le routage d'un document déjà signé (commande routing:replay).
     * $forcedTemplateId force le modèle quand le document n'en porte pas (anciens documents).
     * En $dryRun, aucune écriture : renvoie seulement la règle retenue.
     *
     * @return array{rule: ?RoutingRule, created: int, template_id: ?string}
     */
    public function replay(Document $document, ?string $forcedTemplateId = null, bool $dryRun = false): array
    {
        $submission = ActRequestSubmission::query()
            ->with('requestedAct')
            ->where('auto_generated_document_id', $document->id)
            ->latest('created_at')
            ->first();

        $templateId = $forcedTemplateId
            ?: ($document->source_template_id ?? $submission?->requestedAct?->auto_template_id);
        if (!$templateId) {
            return ['rule' => null, 'created' => 0, 'template_id' => null];
        }

        $rule = $this->matchingRule((string) $templateId, $this->buildContext($document, $submission));
        if (!$rule || $dryRun) {
            return ['rule' => $rule, 'created' => 0, 'template_id' => (string) $templateId];
        }

        $sharedBy = (string) ($document->owner_id ?? '');
        $created = $this->apply($rule, $document, $submission, null, $sharedBy ?: null);

        return ['rule' => $rule, 'created' => $created, 'template_id' => (string) $templateId];
    }

    /** Clé de comparaison : minuscules, sans accents. */
    private function key(string $name): string
    {
        return strtolower(\Illuminate\Support\Str::ascii(trim($name)));
    }

    /**
     * Applique la cible de la règle. Ne lève jamais d'exception (le partage principal ne doit pas échouer).
     *
     * @return array{rule: RoutingRule, created: int, label: string}|null
     */
    public function route(Document $document, ?ActRequestSubmission $submission, ?string $chosenRecipientId, ?string $sharedBy): ?array
    {
        try {
            $templateId = $submission?->requestedAct?->auto_template_id;
            $rule = $this->matchingRule($templateId, $this->buildContext($document, $submission));
            if (!$rule) {
                return null;
            }

            $created = $this->apply($rule, $document, $submission, $chosenRecipientId, $sharedBy);

            return ['rule' => $rule, 'created' => $created, 'label' => $this->targetLabel($rule)];
        } catch (\Throwable $e) {
            Log::warning('RoutingRuleService: routage ignoré', [
                'document_id' => (string) $document->id,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function apply(RoutingRule $rule, Document $document, ?ActRequestSubmission $submission, ?string $chosenRecipientId, ?string $sharedBy): int
    {
        $code = strtoupper(trim((string) $rule->sub_entity_code));
        $type = (string) ($rule->target_type ?: 'recipient');

        if ($type === 'user') {
            $user = User::query()->where('id', $rule->target_user_id)->where('status', 'active')->first();

            return $user ? (int) $this->shareWith($document, $submission, $sharedBy, $user, 'user:' . $user->id, null, $rule->permission) : 0;
        }

        $scopeType = $type === 'emitter' ? 'emitter' : 'recipient';
        $adminId = (string) ($type === 'emitter' ? $rule->emitter_id : $rule->recipient_id);
        if ($adminId === '') {
            return 0;
        }
        $recipientAdminId = $scopeType === 'recipient' ? $adminId : null;

        // Administration destinataire déjà celle du partage, sans entité précise : rien à ajouter.
        if ($scopeType === 'recipient' && $code === '' && $adminId === (string) $chosenRecipientId) {
            return 0;
        }

        $users = $this->usersOf($scopeType, $adminId, $code !== '' ? $code : null);
        $count = 0;
        foreach ($users as $user) {
            $recipientName = $code !== '' ? 'sub_entity:' . $code : 'user:' . $user->id;
            $count += (int) $this->shareWith($document, $submission, $sharedBy, $user, $recipientName, $recipientAdminId, $rule->permission);
        }

        return $count;
    }

    /** Utilisateurs actifs d'une administration (ou d'une de ses entités sous tutelle). */
    private function usersOf(string $scopeType, string $adminId, ?string $subEntityCode): Collection
    {
        $query = UserDirectionAssignment::query()
            ->where('direction_scope_type', $scopeType)
            ->where('direction_scope_id', $adminId);

        if ($subEntityCode !== null) {
            $query->whereRaw('UPPER(sub_entity_code) = ?', [$subEntityCode]);
        }

        $ids = $query->pluck('user_id')->unique();

        // Rattachement par le profil (même règle que la transmission manuelle en Réception).
        if ($subEntityCode !== null) {
            $byProfileIds = UserDirectionAssignment::query()
                ->whereRaw('UPPER(sub_entity_code) = ?', [$subEntityCode])
                ->pluck('user_id')->unique();

            $ids = $ids->merge(
                User::query()->whereIn('id', $byProfileIds)
                    ->whereHas('profile', fn ($q) => $q->where('administration_id', $adminId)->where('administration_type', $scopeType))
                    ->pluck('id')
            )->unique();
        } else {
            $ids = $ids->merge(
                User::query()
                    ->whereHas('profile', fn ($q) => $q->where('administration_id', $adminId)->where('administration_type', $scopeType))
                    ->pluck('id')
            )->unique();
        }

        return User::query()->whereIn('id', $ids)->where('status', 'active')->get(['id', 'email', 'name']);
    }

    private function shareWith(Document $document, ?ActRequestSubmission $submission, ?string $sharedBy, User $user, string $recipientName, ?string $recipientAdminId, ?string $permission = 'lecture'): bool
    {
        $permission = in_array($permission, ['lecture', 'partage', 'modification'], true) ? $permission : 'lecture';

        $existing = DocumentShare::query()
            ->where('document_id', $document->id)
            ->where('recipient_name', $recipientName)
            ->where('recipient_email', $user->email)
            ->first();
        if ($existing) {
            // Pas de doublon ; le droit est seulement relevé si la règle accorde plus.
            $rank = ['lecture' => 0, 'partage' => 1, 'modification' => 2];
            if (($rank[$permission] ?? 0) > ($rank[(string) $existing->permission] ?? 0)) {
                $existing->permission = $permission;
                $existing->save();
            }

            return false;
        }

        $payload = [
            'document_id' => $document->id,
            'shared_by' => $sharedBy,
            'mode' => 'internal',
            'permission' => $permission,
            'has_delay' => false,
            'recipient_name' => $recipientName,
            'recipient_email' => $user->email,
            'recipient_administration_id' => $recipientAdminId,
            'tracking_number' => $submission?->tracking_number,
            'nni_hash' => $submission?->nni_hash,
            'nni_masked' => $submission?->nni_masked,
        ];
        $share = new DocumentShare();
        $share->forceFill(array_intersect_key($payload, array_flip(\Illuminate\Support\Facades\Schema::getColumnListing('document_shares'))));
        $share->save();

        try {
            Notification::create([
                'recipient_id' => $user->id,
                'title' => 'Document reçu',
                'message' => 'Le document "' . $document->title . '" vous a été acheminé par une règle de routage.',
                'type' => 'info',
                'action_url' => route('reception.index'),
                'is_read' => false,
            ]);
        } catch (\Throwable $e) {
            Log::warning('RoutingRuleService: notification ignorée', ['error' => $e->getMessage()]);
        }

        return true;
    }

    /** Libellé lisible de la cible (administration, entité éventuelle, ou utilisateur). */
    public function targetLabel(RoutingRule $rule): string
    {
        $type = (string) ($rule->target_type ?: 'recipient');
        if ($type === 'user') {
            return (string) ($rule->targetUser?->name ?? 'utilisateur');
        }

        $adminName = $type === 'emitter' ? $rule->emitter?->name : $rule->recipient?->name;
        $code = strtoupper(trim((string) $rule->sub_entity_code));
        if ($code !== '') {
            $entity = SubEntity::query()
                ->where('scope_type', $type === 'emitter' ? 'emitter' : 'recipient')
                ->where('scope_id', (string) ($type === 'emitter' ? $rule->emitter_id : $rule->recipient_id))
                ->whereRaw('UPPER(code) = ?', [$code])
                ->value('name');

            return trim(($entity ?: $code) . ($adminName ? ' (' . $adminName . ')' : ''));
        }

        return (string) ($adminName ?? 'administration');
    }

    private function normalize($value): string
    {
        $text = strtolower(\Illuminate\Support\Str::ascii(trim((string) $value)));

        return $text === 'signed' ? 'signe' : $text;
    }
}
