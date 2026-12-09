<?php

namespace App\Services;

use App\Models\SubEntity;
use App\Models\User;
use App\Models\UserDirectionAssignment;

/**
 * Périmètre « administrateur d'entité sous tutelle ».
 *
 * Un utilisateur au rôle administrateur rattaché à une entité sous tutelle (champ « Entité sous tutelle »
 * du formulaire utilisateur) ne gère que cette entité et ses entités filles, à tous les niveaux.
 * Un administrateur sans entité garde toute son administration.
 */
class AdminEntityScopeService
{
    /**
     * @return array{codes: string[], ids: string[]}|null null = pas de restriction par entité
     */
    public function forUser(?User $user): ?array
    {
        if (!$user || $user->role !== 'admin') {
            return null;
        }

        $assignment = UserDirectionAssignment::where('user_id', $user->id)->first();
        $rootCode = $assignment ? strtoupper(trim((string) $assignment->sub_entity_code)) : '';
        if (!$assignment || $rootCode === '' || !$assignment->direction_scope_id) {
            return null;
        }

        return $this->branch($assignment->direction_scope_type, $assignment->direction_scope_id, $rootCode);
    }

    /**
     * L'entité de code $rootCode et toutes ses descendantes, au sein d'une administration.
     *
     * @return array{codes: string[], ids: string[]}
     */
    public function branch(?string $scopeType, ?string $scopeId, string $rootCode): array
    {
        $rootCode = strtoupper(trim($rootCode));

        $all = SubEntity::query()
            ->where('scope_type', $scopeType)
            ->where('scope_id', $scopeId)
            ->get(['id', 'code', 'parent_code']);

        $childrenByParent = [];
        foreach ($all as $entity) {
            $parent = strtoupper(trim((string) $entity->parent_code));
            if ($parent !== '') {
                $childrenByParent[$parent][] = $entity;
            }
        }

        $codes = [$rootCode];
        $ids = [];
        $queue = [$rootCode];
        $seen = [$rootCode => true];

        while ($queue) {
            $current = array_shift($queue);
            foreach ($childrenByParent[$current] ?? [] as $child) {
                $childCode = strtoupper(trim((string) $child->code));
                if (isset($seen[$childCode])) {
                    continue;
                }
                $seen[$childCode] = true;
                $codes[] = $childCode;
                $queue[] = $childCode;
            }
        }

        foreach ($all as $entity) {
            if (isset($seen[strtoupper(trim((string) $entity->code))])) {
                $ids[] = (string) $entity->id;
            }
        }

        return ['codes' => $codes, 'ids' => $ids];
    }
}
