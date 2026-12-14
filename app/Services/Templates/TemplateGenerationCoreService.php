<?php

namespace App\Services\Templates;

use App\Models\AppSetting;
use App\Models\DocumentTemplate;
use App\Models\IssuingAdministration;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TemplateGenerationCoreService
{
    /** Variables injectées automatiquement à la génération (même liste que AUTO_KEYS de la page Templates partagés). */
    public const AUTO_KEYS = [
        'document_number', 'qr_verify_url', 'date_du_jour', 'date_today', 'date', 'aujourd_hui',
        'date_generation', 'nom_responsable', 'responsable', 'signataire', 'nom_signataire',
    ];

    public function extractContentVariables(string $content): array
    {
        if ($content === '') {
            return [];
        }

        preg_match_all('/\{\{\s*([^{}]+?)\s*\}\}/u', $content, $curlyMatches);
        // Legacy support for existing templates.
        preg_match_all('/\[([^\[\]]+?)\]/u', $content, $legacyMatches);

        $vars = [];
        foreach (array_merge($curlyMatches[1], $legacyMatches[1]) as $rawName) {
            $original = trim((string) $rawName);
            if ($original === '') {
                continue;
            }
            $slug = $this->slugify($original);
            if (!isset($vars[$slug])) {
                $vars[$slug] = $original;
            }
        }

        return $vars;
    }

    public function buildReplacementMap(DocumentTemplate $template, array $contentVars, array $officeVars): array
    {
        $replacements = $contentVars;

        foreach ($template->variables as $variable) {
            $key = (string) $variable->key;
            if ($key === '') {
                continue;
            }
            $replacements[$key] = $variable->label ?: $key;
        }

        foreach ($officeVars as $officeVar) {
            $key = (string) ($officeVar['key'] ?? '');
            $label = (string) ($officeVar['label'] ?? '');
            if ($key === '' || isset($replacements[$key])) {
                continue;
            }
            $replacements[$key] = $label !== '' ? $label : $key;
        }

        return $replacements;
    }

    public function assertRequiredValues(DocumentTemplate $template, array $values): void
    {
        $errors = [];

        foreach ($template->variables as $variable) {
            if (!(bool) $variable->required) {
                continue;
            }

            $key = (string) $variable->key;
            if ($variable->field_type === 'increment') {
                continue; // numéro attribué automatiquement (assignIncrementValues)
            }
            // Variables remplies automatiquement à la génération (date du jour, numéro, signataire…) :
            // le formulaire ne les affiche pas, elles ne peuvent donc pas être exigées.
            if (in_array($key, self::AUTO_KEYS, true)) {
                continue;
            }
            $value = $values[$key] ?? null;
            $isMissing = $value === null || trim((string) $value) === '';

            if ($isMissing) {
                $errors['values.' . $key] = [
                    'Le champ requis "' . ($variable->label ?: $key) . '" est manquant.',
                ];
            }
        }

        if (!empty($errors)) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Réglages d'une variable « Incrémentation » (sans colonne dédiée) :
     * default_value = premier numéro, placeholder = nombre de chiffres,
     * options[0] = format (ex. « A-{N}-{ANNEE} »), options contient « annuel » = compteur remis à zéro chaque année.
     */
    public static function incrementSettings(\App\Models\TemplateVariable $variable): array
    {
        $options = $variable->options ?? [];
        $format = trim((string) ($options[0] ?? ''));

        return [
            'start'  => max(0, (int) ($variable->default_value ?: 1)),
            'digits' => min(12, max(0, (int) $variable->placeholder)),
            'format' => ($format !== '' && $format !== 'annuel') ? $format : '{N}',
            'yearly' => in_array('annuel', $options, true),
        ];
    }

    private static function incrementCounterKey(\App\Models\TemplateVariable $variable, array $settings): string
    {
        return 'tpl_increment_' . $variable->id . ($settings['yearly'] ? '_' . now()->year : '');
    }

    /** Applique le format : {N} numéro (complété de zéros), {ANNEE}/{AAAA} année, {AA} année sur 2 chiffres, {MOIS} mois. */
    public static function formatIncrement(array $settings, int $number): string
    {
        $n = $settings['digits'] > 0 ? str_pad((string) $number, $settings['digits'], '0', STR_PAD_LEFT) : (string) $number;
        $out = str_ireplace(['{NUMERO}', '{ANNEE}', '{AAAA}', '{AA}', '{MOIS}'], [$n, now()->format('Y'), now()->format('Y'), now()->format('y'), now()->format('m')], $settings['format']);
        $out = str_ireplace('{N}', $n, $out);

        return str_contains(strtoupper($settings['format']), '{N') ? $out : $out . $n;
    }

    /**
     * Variables de type « Incrémentation » : attribue le numéro suivant de chaque compteur
     * (un compteur par variable, conservé dans app_settings) et l'ajoute aux valeurs, mis en forme.
     */
    public function assignIncrementValues(DocumentTemplate $template, array $values): array
    {
        foreach ($template->variables as $variable) {
            if ($variable->field_type !== 'increment') {
                continue;
            }

            $settings = self::incrementSettings($variable);
            $key = self::incrementCounterKey($variable, $settings);

            $number = DB::transaction(function () use ($variable, $settings, $key) {
                $setting = AppSetting::lockForUpdate()->where('key', $key)->first();
                $next = $setting ? max((int) $setting->value + 1, $settings['start']) : $settings['start'];
                if ($setting) {
                    $setting->update(['value' => (string) $next]);
                } else {
                    AppSetting::create(['key' => $key, 'value' => (string) $next, 'description' => 'Compteur de la variable « ' . $variable->label . ' »']);
                }

                return $next;
            });

            $values[(string) $variable->key] = self::formatIncrement($settings, $number);
        }

        return $values;
    }

    /**
     * Recopie le numéro attribué vers les variables du fichier dont le nom ne diffère que par les séparateurs
     * (« numero_dordre » enregistré, « numero_d_ordre » détecté dans le Word) : sans cela la balise serait vidée.
     */
    public function propagateIncrementValues(DocumentTemplate $template, array $values, array $fileKeys): array
    {
        $canon = fn (string $k) => preg_replace('/[^a-z0-9]/', '', strtolower((string) (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $k) ?: $k)));
        foreach ($template->variables as $variable) {
            if ($variable->field_type !== 'increment' || !isset($values[$variable->key])) {
                continue;
            }
            foreach ($fileKeys as $fileKey) {
                if ($fileKey !== $variable->key && $canon((string) $fileKey) === $canon((string) $variable->key)) {
                    $values[$fileKey] = $values[$variable->key];
                }
            }
        }

        return $values;
    }

    /** Prochain numéro d'une variable « Incrémentation » (affichage uniquement, ne réserve rien). */
    public static function nextIncrementPreview(\App\Models\TemplateVariable $variable): string
    {
        $settings = self::incrementSettings($variable);
        $last = AppSetting::where('key', self::incrementCounterKey($variable, $settings))->value('value');
        $next = $last !== null ? max((int) $last + 1, $settings['start']) : $settings['start'];

        return self::formatIncrement($settings, $next);
    }

    /**
     * Numéro « CODE_ADMIN - CODE_ENTITE - 00001 - ANNÉE » pour un document sans modèle (conversion PDF depuis Mes documents).
     * Même numérotation et mêmes compteurs que les documents générés depuis un modèle partagé ;
     * repli « ADM - GEN - 00001 - ANNÉE » quand l'utilisateur n'a pas d'administration émettrice.
     */
    public function reserveNumberForUser(?string $userId): array
    {
        $numbering = $this->reserveDocumentNumber(null, $userId);
        if ($numbering['document_number']) {
            return $numbering;
        }

        $year = now()->year;
        $subEntityCode = 'GEN';
        $counterKey = 'doc_counter_shared_' . strtolower($subEntityCode) . '_' . $year;

        $seq = DB::transaction(function () use ($counterKey): int {
            $setting = AppSetting::lockForUpdate()->where('key', $counterKey)->first();
            if ($setting) {
                $next = (int) $setting->value + 1;
                $setting->update(['value' => (string) $next]);

                return $next;
            }
            AppSetting::create(['key' => $counterKey, 'value' => '1', 'description' => 'Compteur documents partages fallback']);

            return 1;
        });

        return [
            'document_number' => sprintf('%s - %s - %05d - %d', 'ADM', $subEntityCode, $seq, $year),
            'sub_entity_code' => $subEntityCode,
            'issuing_administration_id' => null,
        ];
    }

    public function reserveDocumentNumber(?DocumentTemplate $template, ?string $userId): array
    {
        $docNumber = null;
        $subEntityCode = null;
        $issuingAdminId = null;

        $targetAdministrationId = (string) ($template?->administration_id ?? '');
        if ($userId) {
            $userAdministrationId = (string) (DB::table('users as u')
                ->leftJoin('administration_profiles as ap', 'ap.id', '=', 'u.profile_id')
                ->where('u.id', $userId)
                ->value('ap.administration_id') ?? '');

            if ($userAdministrationId !== '') {
                $targetAdministrationId = $userAdministrationId;
            }
        }

        if ($targetAdministrationId === '') {
            return [
                'document_number' => null,
                'sub_entity_code' => null,
                'issuing_administration_id' => null,
            ];
        }

        $userSubCode = '';
        if ($userId) {
            $userAssignment = DB::table('user_direction_assignments')
                ->where('user_id', $userId)
                ->where('direction_scope_id', $targetAdministrationId)
                ->first();

            $userSubCode = $userAssignment ? strtoupper((string) ($userAssignment->sub_entity_code ?? '')) : '';
        }

        DB::transaction(function () use (
            $targetAdministrationId,
            $userSubCode,
            &$docNumber,
            &$subEntityCode,
            &$issuingAdminId
        ): void {
            $admin = IssuingAdministration::lockForUpdate()->find($targetAdministrationId);
            if (!$admin) {
                return;
            }

            $currentYear = now()->year;
            $adminCode = strtoupper((string) ($admin->code ?: 'ADM'));
            $subEntityCode = $userSubCode !== '' ? $userSubCode : strtoupper((string) ($admin->sub_entity_code ?: ''));
            $issuingAdminId = $admin->id;

            $counterScope = strtolower(str_replace(' ', '_', (string) $subEntityCode));
            $counterKey = 'doc_counter_' . $admin->id . '_' . $counterScope . '_' . $currentYear;

            $setting = AppSetting::lockForUpdate()->where('key', $counterKey)->first();
            if ($setting) {
                $seq = (int) $setting->value + 1;
                $setting->update(['value' => (string) $seq]);
            } else {
                $seq = 1;
                AppSetting::create([
                    'key' => $counterKey,
                    'value' => '1',
                    'description' => 'Compteur documents ' . $adminCode . ($subEntityCode ? ' / ' . $subEntityCode : '') . ' ' . $currentYear,
                ]);
            }

            if ($subEntityCode !== '') {
                $docNumber = sprintf('%s - %s - %05d - %d', $adminCode, $subEntityCode, $seq, $currentYear);
            } else {
                $docNumber = sprintf('%s - %05d - %d', $adminCode, $seq, $currentYear);
            }
        });

        return [
            'document_number' => $docNumber,
            'sub_entity_code' => $subEntityCode,
            'issuing_administration_id' => $issuingAdminId,
        ];
    }

    public function buildAutoValues(array $values, ?string $docNumber, string $verifyUrl, string $responsibleName): array
    {
        $today = now()->locale('fr')->isoFormat('D MMMM YYYY');

        $autoDefaults = [
            'date_du_jour' => $today,
            'date_today' => $today,
            'date' => $today,
            'aujourd_hui' => $today,
            'date_generation' => $today,
            'nom_responsable' => $responsibleName,
            'responsable' => $responsibleName,
            'signataire' => $responsibleName,
            'nom_signataire' => $responsibleName,
            'document_number' => $docNumber ?? '',
            'qr_verify_url' => $verifyUrl,
        ];

        $merged = array_merge($autoDefaults, array_filter($values, static fn ($v) => $v !== null && $v !== ''));
        $merged['document_number'] = $docNumber ?? '';
        $merged['qr_verify_url'] = $verifyUrl;

        return $merged;
    }

    public function buildAutoReplacements(array $replacements): array
    {
        return array_merge([
            'date_du_jour' => 'date_du_jour',
            'date_today' => 'date_today',
            'date' => 'date',
            'aujourd_hui' => 'aujourd_hui',
            'date_generation' => 'date_generation',
            'nom_responsable' => 'nom_responsable',
            'responsable' => 'responsable',
            'signataire' => 'signataire',
            'nom_signataire' => 'nom_signataire',
            'document_number' => 'document_number',
            'qr_verify_url' => 'qr_verify_url',
        ], $replacements);
    }

    public function slugify(string $text): string
    {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        $text = ($ascii !== false && $ascii !== '') ? $ascii : $text;

        $text = strtolower($text);
        $text = str_replace("'", '_', $text);
        $text = preg_replace('/[^a-z0-9]+/', '_', $text);
        $text = trim((string) $text, '_');

        return $text !== '' ? $text : 'var';
    }
}
