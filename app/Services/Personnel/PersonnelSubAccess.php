<?php

namespace App\Services\Personnel;

use App\Models\User;
use App\Services\UserPermissionsService;

/**
 * Droits fins des sous-onglets de Gestion du personnel, paramétrables dans le formulaire de rôle.
 *
 * Compatibilité : tant qu'un profil ne coche AUCUNE de ces cases, l'ancien comportement (règles basées
 * sur le nom du profil / la DRH) continue de s'appliquer. Dès qu'au moins une case est cochée, seules
 * les cases cochées font autorité. Super admin / profil élevé : accès à tout.
 */
class PersonnelSubAccess
{
    public const PLANNING = 'personnel.leave.planning';
    public const EMPLOYEES_LIST = 'personnel.employees.list';
    public const EMPLOYEES_DOCUMENTS = 'personnel.employees.documents';
    public const EMPLOYEES_REFERENCES = 'personnel.employees.references';
    public const STAFFING_REQUEST = 'personnel.career.staffing';
    public const STAFFING_REVIEW = 'personnel.career.staffing-review';

    public const KEYS = [
        self::PLANNING => 'Congés - Planning de congé',
        self::EMPLOYEES_LIST => 'Employés - Liste des agents',
        self::EMPLOYEES_DOCUMENTS => 'Employés - Documents',
        self::EMPLOYEES_REFERENCES => 'Employés - Paramètres (grades, catégories, emplois)',
        self::STAFFING_REQUEST => 'Carrière - Demande de personnel (dépôt)',
        self::STAFFING_REVIEW => 'Carrière - Demande de personnel (traitement RH)',
    ];

    /** True si la clé est accordée explicitement, ou si le profil n'a pas encore été paramétré (repli sur $legacy). */
    public static function allows(?User $user, string $key, bool $legacy): bool
    {
        if (!$user) {
            return false;
        }
        $resolved = app(UserPermissionsService::class)->resolve($user);
        if ($resolved['isElevated']) {
            return true;
        }

        return self::allowsFrom($resolved['permissions'], $key, $legacy);
    }

    /** Variante pour les vues : $perms = clés de permissions (liste ou tableau clé => true). */
    public static function allowsFrom(array $perms, string $key, bool $legacy): bool
    {
        $keys = array_is_list($perms) ? $perms : array_keys($perms);
        if (in_array($key, $keys, true)) {
            return true;
        }

        return !self::configured($keys) && $legacy;
    }

    public static function configured(array $keys): bool
    {
        return !empty(array_intersect($keys, array_keys(self::KEYS)));
    }

    /** Une case enfant de $parent est cochée (ex. employees.list => onglet « Employés » accessible). */
    public static function hasNewChildOf(array $perms, string $parent): bool
    {
        $keys = array_is_list($perms) ? $perms : array_keys($perms);
        foreach (array_keys(self::KEYS) as $k) {
            if (str_starts_with($k, $parent . '.') && in_array($k, $keys, true)) {
                return true;
            }
        }

        return false;
    }
}
