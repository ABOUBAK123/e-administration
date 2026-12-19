<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Types de documents des agents, paramétrables par administration.
 * Tant qu'aucun type n'est configuré, la liste par défaut s'applique (CV déposable par l'agent).
 */
class PersonnelDocumentType extends Model
{
    use HasUuids;

    protected $fillable = ['administration_type', 'administration_id', 'code', 'label', 'allow_agent_upload', 'is_active'];

    protected $casts = ['allow_agent_upload' => 'boolean', 'is_active' => 'boolean'];

    /** Catégories réservées aux documents produits par l'application. */
    public const RESERVED_CODES = ['virtual_card_signed', 'certificate', 'decision'];

    /** code => [libellé, déposable par l'agent] */
    public const DEFAULTS = [
        'job_description' => ['Fiche de poste', false],
        'cv'              => ['CV', true],
        'certificate'     => ['Attestation', false],
        'visa'            => ['Visa', false],
        'badge'           => ['Badge', false],
        'other'           => ['Autre', false],
    ];

    public static function tableReady(): bool
    {
        return Schema::hasTable('personnel_document_types');
    }

    public static function hasConfiguration(?string $type, ?string $id): bool
    {
        return $type && $id && static::tableReady()
            && static::query()->where('administration_type', $type)->where('administration_id', $id)->exists();
    }

    /**
     * Types actifs d'une administration.
     *
     * @return Collection<int, array{code:string,label:string,agent_upload:bool}>
     */
    public static function forAdministration(?string $type, ?string $id): Collection
    {
        if (static::hasConfiguration($type, $id)) {
            return static::query()->where('administration_type', $type)->where('administration_id', $id)
                ->where('is_active', true)->orderBy('label')->get()
                ->map(fn ($t) => ['code' => $t->code, 'label' => $t->label, 'agent_upload' => (bool) $t->allow_agent_upload]);
        }

        return collect(self::DEFAULTS)->map(fn ($d, $code) => ['code' => $code, 'label' => $d[0], 'agent_upload' => $d[1]])->values();
    }

    public static function agentUploadable(?string $type, ?string $id): Collection
    {
        return static::forAdministration($type, $id)->where('agent_upload', true)->values();
    }

    public static function labelFor(?string $type, ?string $id, ?string $code): ?string
    {
        $code = (string) $code;
        if (static::tableReady() && $type && $id) {
            $row = static::query()->where('administration_type', $type)->where('administration_id', $id)->where('code', $code)->first();
            if ($row) {
                return $row->label;
            }
        }

        return self::DEFAULTS[$code][0] ?? null;
    }

    /** Matérialise la liste par défaut en base avant la première personnalisation. */
    public static function ensureSeeded(string $type, string $id): void
    {
        if (static::hasConfiguration($type, $id)) {
            return;
        }
        foreach (self::DEFAULTS as $code => [$label, $agent]) {
            static::query()->create([
                'administration_type' => $type, 'administration_id' => $id,
                'code' => $code, 'label' => $label, 'allow_agent_upload' => $agent, 'is_active' => true,
            ]);
        }
    }

    /** Code unique et non réservé dérivé d'un libellé. */
    public static function makeCode(string $type, string $id, string $label): string
    {
        $base = Str::slug($label, '_') ?: 'type';
        $code = in_array($base, self::RESERVED_CODES, true) ? $base . '_doc' : $base;
        $i = 2;
        $candidate = $code;
        while (static::query()->where('administration_type', $type)->where('administration_id', $id)->where('code', $candidate)->exists()) {
            $candidate = $code . '_' . $i++;
        }

        return substr($candidate, 0, 100);
    }
}
