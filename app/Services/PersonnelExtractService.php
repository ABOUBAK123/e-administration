<?php

namespace App\Services;

use App\Models\PersonnelEmployee;
use App\Models\PersonnelJobReference;
use App\Models\SubEntity;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Extraction de listes d'agents depuis le tableau de bord RH, filtrées par sexe,
 * tranche d'âge, entité sous tutelle, grade, catégorie et emploi.
 */
class PersonnelExtractService
{
    /** Tranches d'âge : clé => [libellé, min, max (null = illimité)]. */
    public const AGE_BANDS = [
        'lt25'  => ['Moins de 25 ans', 0, 24],
        '25_34' => ['25 à 34 ans', 25, 34],
        '35_44' => ['35 à 44 ans', 35, 44],
        '45_54' => ['45 à 54 ans', 45, 54],
        '55_59' => ['55 à 59 ans', 55, 59],
        '60p'   => ['60 ans et plus', 60, null],
    ];

    public const HEADINGS = ['Matricule', 'Nom', 'Prénoms', 'Sexe', 'Âge', 'Date de naissance', 'Entité', 'Catégorie', 'Grade', 'Emploi', 'Statut'];

    /** @param array{type?: string, id?: string, sub_entity_ids?: array}|null $adminScope */
    public function __construct(private readonly ?array $adminScope = null)
    {
    }

    public static function normalizeGender(?string $raw): string
    {
        $g = strtolower(trim((string) $raw));
        if ($g === '') {
            return 'N';
        }
        if (in_array($g, ['m', 'h', 'homme', 'masculin', 'male', 'man', 'monsieur'], true) || str_starts_with($g, 'masc') || str_starts_with($g, 'hom')) {
            return 'M';
        }
        if (in_array($g, ['f', 'femme', 'feminin', 'féminin', 'female', 'woman', 'madame'], true) || str_starts_with($g, 'fem') || str_starts_with($g, 'fém')) {
            return 'F';
        }

        return 'N';
    }

    public static function genderLabel(string $code): string
    {
        return ['M' => 'Masculin', 'F' => 'Féminin', 'N' => 'Non renseigné'][$code] ?? 'Non renseigné';
    }

    private function employees()
    {
        $q = PersonnelEmployee::query()->with('subEntity');
        if ($this->adminScope) {
            $q->where('administration_type', ($this->adminScope['type'] ?? null) === 'recipient' ? 'recipient' : 'emitter')
                ->where('administration_id', $this->adminScope['id'] ?? null);
            if (($this->adminScope['sub_entity_ids'] ?? null) !== null) {
                $q->whereIn('sub_entity_id', ($this->adminScope['sub_entity_ids'] ?: ['']));
            }
        }

        return $q;
    }

    /** Valeurs proposées dans les listes déroulantes. */
    public function options(): array
    {
        if (!Schema::hasTable('personnel_employees')) {
            return ['entities' => collect(), 'grades' => [], 'categories' => [], 'jobs' => []];
        }

        $entities = SubEntity::query()->orderBy('name');
        if ($this->adminScope) {
            $entities->where('scope_type', $this->adminScope['type'])->where('scope_id', $this->adminScope['id']);
            if (($this->adminScope['sub_entity_ids'] ?? null) !== null) {
                $entities->whereIn('id', $this->adminScope['sub_entity_ids'] ?: ['']);
            }
        }

        $data = $this->employees()->get(['id', 'job_title', 'metadata', 'administration_type', 'administration_id']);
        $grades = $data->map(fn ($e) => trim((string) ($e->metadata['grade'] ?? '')))->filter();
        $jobs = $data->map(fn ($e) => trim((string) $e->job_title))->filter();
        $cats = $data->map(fn ($e) => trim((string) ($e->metadata['categorie'] ?? '')))->filter();

        if (Schema::hasTable('personnel_job_references')) {
            $refs = PersonnelJobReference::query()->where('is_active', true);
            if ($this->adminScope) {
                $refs->where('administration_type', ($this->adminScope['type'] ?? null) === 'recipient' ? 'recipient' : 'emitter')
                    ->where('administration_id', $this->adminScope['id'] ?? null);
            }
            $refs = $refs->get();
            $grades = $grades->merge($refs->where('reference_type', 'grade')->pluck('label'));
            $jobs = $jobs->merge($refs->where('reference_type', 'employment')->pluck('label'));
        }

        return [
            'entities' => $entities->get(['id', 'name']),
            'grades' => $grades->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
            'categories' => $cats->merge(['A', 'B', 'C', 'D'])->unique()->sort()->values()->all(),
            'jobs' => $jobs->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all(),
        ];
    }

    /**
     * @param array<string,mixed> $f gender (M|F|N), age_band, entity, grade, category, job, status (active|all)
     * @return Collection<int, array<string,mixed>>
     */
    public function rows(array $f): Collection
    {
        if (!Schema::hasTable('personnel_employees')) {
            return collect();
        }

        $q = $this->employees();
        if (($f['status'] ?? 'active') !== 'all') {
            $q->where('employment_status', 'active');
        }
        if (!empty($f['entity'])) {
            $q->where('sub_entity_id', $f['entity']);
        }
        if (!empty($f['job'])) {
            $q->where('job_title', $f['job']);
        }

        $band = self::AGE_BANDS[$f['age_band'] ?? ''] ?? null;
        $today = Carbon::today();

        return $q->orderBy('last_name')->orderBy('first_name')->get()
            ->map(function (PersonnelEmployee $e) use ($today) {
                $meta = is_array($e->metadata) ? $e->metadata : [];
                $age = $e->birth_date ? (int) $e->birth_date->diffInYears($today) : null;

                return [
                    'id' => $e->id,
                    'matricule' => (string) $e->employee_number,
                    'nom' => (string) $e->last_name,
                    'prenoms' => (string) $e->first_name,
                    'gender' => self::normalizeGender($e->gender),
                    'age' => $age,
                    'birth' => $e->birth_date?->format('d/m/Y') ?? '',
                    'entity' => (string) ($e->subEntity?->name ?? ''),
                    'category' => trim((string) ($meta['categorie'] ?? '')),
                    'grade' => trim((string) ($meta['grade'] ?? '')),
                    'job' => trim((string) $e->job_title),
                    'status' => $e->employment_status === 'active' ? 'Actif' : (string) ($e->employment_status ?: '-'),
                ];
            })
            ->filter(function (array $r) use ($f, $band) {
                if (!empty($f['gender']) && $r['gender'] !== $f['gender']) {
                    return false;
                }
                if ($band) {
                    if ($r['age'] === null || $r['age'] < $band[1] || ($band[2] !== null && $r['age'] > $band[2])) {
                        return false;
                    }
                }
                if (!empty($f['grade']) && $r['grade'] !== $f['grade']) {
                    return false;
                }
                if (!empty($f['category']) && strcasecmp($r['category'], (string) $f['category']) !== 0) {
                    return false;
                }

                return true;
            })
            ->values();
    }

    /** Lignes prêtes pour l'export (tableaux de chaînes alignés sur HEADINGS). */
    public function exportRows(Collection $rows): array
    {
        return $rows->map(fn (array $r) => [
            $r['matricule'], $r['nom'], $r['prenoms'], self::genderLabel($r['gender']),
            $r['age'] !== null ? (string) $r['age'] : '', $r['birth'], $r['entity'],
            $r['category'], $r['grade'], $r['job'], $r['status'],
        ])->all();
    }

    /** Filtres nettoyés depuis une requête (préfixe lf_). */
    public static function filtersFromRequest(array $input): array
    {
        $clean = fn ($k) => trim((string) ($input[$k] ?? ''));
        $gender = strtoupper($clean('lf_gender'));

        return [
            'gender' => in_array($gender, ['M', 'F', 'N'], true) ? $gender : '',
            'age_band' => array_key_exists($clean('lf_age'), self::AGE_BANDS) ? $clean('lf_age') : '',
            'entity' => $clean('lf_entity'),
            'grade' => $clean('lf_grade'),
            'category' => $clean('lf_category'),
            'job' => $clean('lf_job'),
            'status' => $clean('lf_status') === 'all' ? 'all' : 'active',
        ];
    }
}
