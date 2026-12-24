<?php

namespace App\Services;

use App\Models\AppSetting;
use Carbon\Carbon;

/**
 * Règles d'archivage des courriers ("courrier") et des fichiers reçus ("reception").
 * Deux paramètres cumulables, propres à une administration (clé "xxx:{type}:{id}") ou globaux :
 *   - un délai en jours ({kind}_archival_days),
 *   - une date d'archivage ({kind}_archival_date) : tout ce qui est antérieur à cette date est archivé.
 * Le seuil effectif est le plus récent des deux : un élément est archivé dès qu'une des deux règles s'applique.
 */
class ArchivalSettings
{
    private static function raw(string $baseKey, ?string $scopeSuffix): ?string
    {
        if ($scopeSuffix) {
            $scoped = AppSetting::where('key', $baseKey . ':' . $scopeSuffix)->first();
            if ($scoped) {
                return (string) $scoped->value;
            }
        }
        $global = AppSetting::where('key', $baseKey)->value('value');

        return $global === null ? null : (string) $global;
    }

    public static function days(string $kind, ?string $scopeSuffix): int
    {
        return max(0, (int) self::raw($kind . '_archival_days', $scopeSuffix));
    }

    public static function date(string $kind, ?string $scopeSuffix): ?Carbon
    {
        $value = trim((string) self::raw($kind . '_archival_date', $scopeSuffix));
        if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        try {
            return Carbon::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Date limite : ce qui a été créé avant est archivé. null = archivage désactivé. */
    public static function threshold(string $kind, ?string $scopeSuffix): ?Carbon
    {
        $days = self::days($kind, $scopeSuffix);
        $byDelay = $days > 0 ? now()->subDays($days) : null;
        $byDate = self::date($kind, $scopeSuffix);

        if ($byDelay && $byDate) {
            return $byDelay->greaterThan($byDate) ? $byDelay : $byDate;
        }

        return $byDelay ?? $byDate;
    }
}
