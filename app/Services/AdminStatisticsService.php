<?php

namespace App\Services;

use App\Models\Courrier;
use App\Models\Document;
use App\Models\IssuingAdministration;
use App\Models\RecipientAdministration;
use App\Models\Signature;
use App\Models\SignatureRequest;
use App\Models\SubEntity;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use Carbon\Carbon;

/**
 * Statistiques de l'onglet Administration : documents signés, courriers arrivés et départ,
 * par administration émettrice et par entité sous tutelle.
 */
class AdminStatisticsService
{
    private const ZERO = ['signed' => 0, 'arrive' => 0, 'depart' => 0];

    /**
     * Choix du formulaire de recherche : administrations autorisées et leurs entités sous tutelle.
     *
     * @return array<int, array{id: string, name: string, entities: array<int, array{code: string, name: string}>}>
     */
    public function options(?array $scope = null): array
    {
        $names = $this->administrationNames($scope['id'] ?? null);

        $subEntities = SubEntity::query()
            ->whereIn('scope_id', array_keys($names))
            ->orderBy('name')
            ->get(['scope_id', 'name', 'code'])
            ->groupBy('scope_id');

        $options = [];
        foreach ($names as $id => $name) {
            $options[] = [
                'id'       => (string) $id,
                'name'     => (string) $name,
                'entities' => $subEntities->get($id, collect())
                    ->filter(fn ($e) => trim((string) $e->code) !== ''
                        && (!isset($scope['sub_entity_codes']) || in_array(mb_strtoupper(trim((string) $e->code)), $scope['sub_entity_codes'], true)))
                    ->map(fn ($e) => ['code' => (string) $e->code, 'name' => (string) $e->name])
                    ->values()
                    ->all(),
            ];
        }

        return $options;
    }

    /**
     * @param array|null  $scope      périmètre de l'administrateur connecté (null = toutes les administrations)
     * @param string|null $adminId    administration recherchée (ignorée si hors périmètre)
     * @param string|null $entityCode entité sous tutelle recherchée (nécessite une administration)
     * @return array{administrations: array<int, array>, totals: array<string, int>}
     */
    public function build(?array $scope = null, ?Carbon $from = null, ?Carbon $to = null, ?string $adminId = null, ?string $entityCode = null): array
    {
        $scopeId = $scope['id'] ?? null;
        if (!$scopeId && $adminId) {
            $scopeId = IssuingAdministration::query()->whereKey($adminId)->exists() ? $adminId : null;
        }
        $entityCode = $scopeId && $adminId ? mb_strtoupper(trim((string) $entityCode)) : '';
        $allowedCodes = isset($scope['sub_entity_codes']) ? array_map('mb_strtoupper', $scope['sub_entity_codes']) : null;
        $counts = []; // [administration_id][CODE] => compteurs ('' = non renseigné)

        $add = function ($adminId, $code, string $key, int $total) use (&$counts): void {
            $adminId = (string) $adminId;
            $code = mb_strtoupper(trim((string) $code));
            $counts[$adminId][$code] ??= self::ZERO;
            $counts[$adminId][$code][$key] += $total;
        };

        $this->countSignedDocuments($scopeId, $from, $to, $add);

        // Courriers arrivés et départ (date de référence : date d'enregistrement).
        Courrier::query()
            ->whereIn('type', ['arrive', 'depart'])
            ->when($scopeId, fn ($q) => $q->where('administration_id', $scopeId))
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from->copy()->startOfDay()))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to->copy()->endOfDay()))
            ->selectRaw('administration_id, sub_entity_code, type, COUNT(*) as total')
            ->groupBy('administration_id', 'sub_entity_code', 'type')
            ->toBase()
            ->get()
            ->each(fn ($r) => $add($r->administration_id, $r->sub_entity_code, $r->type, (int) $r->total));

        // Administrations émettrices (toutes, même sans activité).
        $names = $this->administrationNames($scopeId);

        $subEntities = SubEntity::query()
            ->whereIn('scope_id', array_keys($names))
            ->orderBy('name')
            ->get(['scope_id', 'name', 'code'])
            ->groupBy('scope_id');

        $administrations = [];
        foreach ($names as $adminId => $name) {
            $adminCounts = $counts[(string) $adminId] ?? [];
            unset($counts[(string) $adminId]);

            $total = self::ZERO;
            foreach ($adminCounts as $c) {
                $total = $this->sum($total, $c);
            }

            $entities = [];
            foreach ($subEntities->get($adminId, collect()) as $entity) {
                $code = mb_strtoupper(trim((string) $entity->code));
                $entities[] = ['name' => $entity->name, 'code' => $entity->code] + ($adminCounts[$code] ?? self::ZERO);
                unset($adminCounts[$code]);
            }

            // Reliquat (entité absente ou code inconnu) pour que le détail corresponde au total.
            $rest = self::ZERO;
            foreach ($adminCounts as $c) {
                $rest = $this->sum($rest, $c);
            }
            if (array_sum($rest) > 0) {
                $entities[] = ['name' => 'Sans entité rattachée', 'code' => null] + $rest;
            }

            // Administrateur d'entité : seulement son entité et ses entités filles (le reliquat « sans entité » est écarté).
            if ($allowedCodes !== null) {
                $entities = array_values(array_filter($entities, fn ($e) => in_array(mb_strtoupper(trim((string) $e['code'])), $allowedCodes, true)));
                $total = self::ZERO;
                foreach ($entities as $e) {
                    $total = $this->sum($total, $e);
                }
            }

            // Recherche sur une entité : seuls ses chiffres sont affichés et totalisés.
            if ($entityCode !== '') {
                $entities = array_values(array_filter($entities, fn ($e) => mb_strtoupper(trim((string) $e['code'])) === $entityCode));
                $total = self::ZERO;
                foreach ($entities as $e) {
                    $total = $this->sum($total, $e);
                }
            }

            $administrations[] = ['name' => $name, 'entities' => $entities] + $total;
        }

        // Éléments sans administration émettrice connue (vue globale uniquement).
        if (!$scopeId) {
            $orphans = self::ZERO;
            foreach ($counts as $adminCounts) {
                foreach ($adminCounts as $c) {
                    $orphans = $this->sum($orphans, $c);
                }
            }
            if (array_sum($orphans) > 0) {
                $administrations[] = ['name' => 'Sans administration émettrice', 'entities' => []] + $orphans;
            }
        }

        $totals = self::ZERO;
        foreach ($administrations as $a) {
            $totals = $this->sum($totals, $a);
        }

        return ['administrations' => $administrations, 'totals' => $totals];
    }

    /**
     * Documents signés (date de référence : date de signature), comptés pour l'entité du SIGNATAIRE.
     *
     * Chaque signature connue (demande de signature « signée », y compris les étapes intermédiaires
     * d'un circuit, ou signature enregistrée) compte une fois le document pour l'administration et
     * l'entité de la personne qui a signé. Un document signé par deux personnes de deux entités compte
     * pour chacune ; deux signataires d'une même entité ne le comptent qu'une fois.
     *
     * Un document signé sans aucune trace de signataire (ex. importé déjà signé) reste compté pour
     * l'administration/entité du document, ou à défaut celles de son créateur (règle précédente).
     */
    private function countSignedDocuments(?string $scopeId, ?Carbon $from, ?Carbon $to, callable $add): void
    {
        $inRange = function ($q, string $dateExpr) use ($from, $to) {
            $q->when($from, fn ($q) => $q->whereRaw($dateExpr . ' >= ?', [$from->copy()->startOfDay()]))
              ->when($to, fn ($q) => $q->whereRaw($dateExpr . ' <= ?', [$to->copy()->endOfDay()]));
        };
        $liveDocument = fn ($q, string $col) => $q->whereIn($col, Document::query()->select('id'));

        // 1. Signatures connues : [document, signataire].
        $events = collect();
        SignatureRequest::query()
            ->where('status', 'signed')->whereNotNull('requested_to')
            ->tap(fn ($q) => $liveDocument($q, 'document_id'))
            ->tap(fn ($q) => $inRange($q, 'COALESCE(responded_at, created_at)'))
            ->toBase()->get(['document_id', 'requested_to as user_id'])
            ->each(function ($r) use ($events) { $events->push($r); });
        Signature::query()
            ->whereNotNull('signer_id')
            ->tap(fn ($q) => $liveDocument($q, 'document_id'))
            ->tap(fn ($q) => $inRange($q, 'signed_at'))
            ->toBase()->get(['document_id', 'signer_id as user_id'])
            ->each(function ($r) use ($events) { $events->push($r); });

        $resolve = $this->entityResolver($events->pluck('user_id'));
        $seen = [];
        foreach ($events as $e) {
            [$adminId, $code] = $resolve((string) $e->user_id, '');
            if ($scopeId && $adminId !== (string) $scopeId) {
                continue;
            }
            $k = $e->document_id . '|' . $adminId . '|' . mb_strtoupper($code);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $add($adminId, $code, 'signed', 1);
        }

        // 2. Documents signés sans aucun signataire connu : règle précédente (document, puis créateur).
        $rows = Document::query()
            ->where(fn ($q) => $q->whereNotNull('signed_at')
                ->orWhere('status', 'signed')
                ->orWhere(fn ($file) => $file->whereNotNull('signed_file_path')->where('signed_file_path', '!=', '')))
            ->whereNotIn('id', SignatureRequest::query()->select('document_id')->where('status', 'signed')->whereNotNull('requested_to')->whereNotNull('document_id'))
            ->whereNotIn('id', Signature::query()->select('document_id')->whereNotNull('signer_id'))
            ->when($scopeId, fn ($q) => $q->where(fn ($a) => $a->where('issuing_administration_id', $scopeId)
                ->orWhereNull('issuing_administration_id')
                ->orWhere('issuing_administration_id', '')))
            ->tap(fn ($q) => $inRange($q, 'COALESCE(signed_at, updated_at)'))
            ->selectRaw('issuing_administration_id, sub_entity_code, COALESCE(created_by, owner_id) as author_id, COUNT(*) as total')
            ->groupByRaw('issuing_administration_id, sub_entity_code, COALESCE(created_by, owner_id)')
            ->toBase()
            ->get();

        $resolveAuthor = $this->entityResolver($rows->pluck('author_id'));
        foreach ($rows as $r) {
            $adminId = trim((string) $r->issuing_administration_id);
            $code = trim((string) $r->sub_entity_code);
            if ($adminId === '' || $code === '') {
                [$authorAdmin, $authorCode] = $resolveAuthor((string) $r->author_id, $adminId);
                $adminId = $adminId !== '' ? $adminId : $authorAdmin;
                $code = $code !== '' ? $code : $authorCode;
            }
            if ($scopeId && $adminId !== (string) $scopeId) {
                continue;
            }
            $add($adminId, $code, 'signed', (int) $r->total);
        }
    }

    /**
     * Administration et entité d'une personne : rattachement (direction / entité sous tutelle),
     * à défaut l'administration de son profil. $preferredAdmin impose l'administration de l'entité.
     *
     * @return callable(string $userId, string $preferredAdmin): array{0: string, 1: string}
     */
    private function entityResolver($userIds): callable
    {
        $ids = collect($userIds)->filter()->map(fn ($id) => (string) $id)->unique()->values();
        $profileAdmin = [];
        $assignments = collect();
        foreach ($ids->chunk(500) as $chunk) {
            User::query()->with('profile')->whereIn('id', $chunk->all())->get()
                ->each(function (User $user) use (&$profileAdmin) {
                    $profileAdmin[(string) $user->id] = (string) ($user->profile?->administration_id ?? '');
                });
            $assignments = $assignments->union(
                UserDirectionAssignment::query()->whereIn('user_id', $chunk->all())->orderBy('created_at')->get()->groupBy('user_id')
            );
        }

        return function (string $userId, string $preferredAdmin) use ($profileAdmin, $assignments): array {
            $list = $assignments->get($userId, collect());
            $adminId = $preferredAdmin;
            if ($adminId === '') {
                $adminId = (string) ($list->first(fn ($a) => trim((string) $a->direction_scope_id) !== '')?->direction_scope_id ?? '');
                if ($adminId === '') {
                    $adminId = $profileAdmin[$userId] ?? '';
                }
            }
            // L'entité doit appartenir à cette administration.
            $code = (string) ($list->first(fn ($a) => trim((string) $a->sub_entity_code) !== ''
                && in_array(trim((string) $a->direction_scope_id), ['', $adminId], true))?->sub_entity_code ?? '');

            return [$adminId, trim($code)];
        };
    }

    /** @return array<string, string> [id => nom] */
    private function administrationNames(?string $onlyId): array
    {
        $names = IssuingAdministration::query()
            ->when($onlyId, fn ($q) => $q->whereKey($onlyId))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();

        // Périmètre « destinataire » : l'administration n'est pas dans la table des émettrices.
        if ($onlyId && !isset($names[$onlyId])) {
            $names[$onlyId] = RecipientAdministration::query()->whereKey($onlyId)->value('name') ?? 'Mon administration';
        }

        return $names;
    }

    private function sum(array $a, array $b): array
    {
        foreach (array_keys(self::ZERO) as $key) {
            $a[$key] += $b[$key];
        }
        return $a;
    }
}
