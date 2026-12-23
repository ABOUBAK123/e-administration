<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Imports\ReferenceListImport;
use App\Models\AdministrationProfile;
use App\Models\PersonnelJobReference;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use App\Services\Personnel\LeavePlanService;
use App\Services\Personnel\PersonnelSubAccess;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Référentiels du personnel, par administration : grades, catégories, emplois, fonctions.
 */
class PersonnelReferenceController extends Controller
{
    public const TYPES = [
        'grade' => 'Grades',
        'category' => 'Catégories',
        'employment' => 'Emplois',
        'function' => 'Fonctions',
    ];

    /** Administrateurs, SUPER ADMIN, AGENT RH et DRH. */
    public static function canManage(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        $legacy = PersonnelDocumentTypeController::canManage($user) || app(LeavePlanService::class)->canViewPlanning($user);

        return PersonnelSubAccess::allows($user, PersonnelSubAccess::EMPLOYEES_REFERENCES, $legacy);
    }

    /** null = toutes les administrations (super admin) ; sinon le périmètre imposé à l'utilisateur. */
    private function userScope(User $user): ?array
    {
        abort_unless(self::canManage($user), 403, 'Accès réservé aux RH.');
        if ($user->role === 'admin' && !$user->profile_id) {
            return null;
        }
        $profile = $user->profile_id ? AdministrationProfile::find($user->profile_id) : null;
        if (str_contains(strtoupper((string) ($profile->name ?? '')), 'SUPER ADMIN')) {
            return null;
        }
        $a = UserDirectionAssignment::where('user_id', $user->id)->first();
        if ($a && $a->direction_scope_id) {
            return ['type' => $a->direction_scope_type === 'recipient' ? 'recipient' : 'emitter', 'id' => (string) $a->direction_scope_id];
        }
        if ($profile && $profile->administration_id) {
            return ['type' => ($profile->effective_administration_type ?? 'emitter') === 'recipient' ? 'recipient' : 'emitter', 'id' => (string) $profile->administration_id];
        }

        return ['type' => 'none', 'id' => ''];
    }

    private function target(Request $request): array
    {
        $scope = $this->userScope($request->user());
        if ($scope !== null) {
            abort_if($scope['type'] === 'none', 403);

            return [$scope['type'], $scope['id']];
        }
        $data = $request->validate([
            'administration_type' => ['required', 'in:emitter,recipient'],
            'administration_id' => ['required', 'string', 'max:64'],
        ]);

        return [$data['administration_type'], $data['administration_id']];
    }

    private function back(string $type, string $id)
    {
        return redirect()->route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'employees', 'employees_subtab' => 'references', 'ref_admin' => $type . ':' . $id]);
    }

    public function store(Request $request)
    {
        [$type, $id] = $this->target($request);
        $data = $request->validate([
            'reference_type' => ['required', 'in:' . implode(',', array_keys(self::TYPES))],
            'label' => ['required', 'string', 'max:100'],
        ]);
        $label = trim(preg_replace('/\s+/', ' ', $data['label']));

        $dup = PersonnelJobReference::query()
            ->where('administration_type', $type)->where('administration_id', $id)->where('reference_type', $data['reference_type'])
            ->get()->contains(fn ($r) => mb_strtolower(trim($r->label)) === mb_strtolower($label));
        if ($dup) {
            throw ValidationException::withMessages(['label' => 'Cette valeur existe déjà.']);
        }

        PersonnelJobReference::create([
            'administration_type' => $type, 'administration_id' => $id,
            'reference_type' => $data['reference_type'], 'label' => $label, 'is_active' => true,
        ]);

        return $this->back($type, $id)->with('success', rtrim(self::TYPES[$data['reference_type']], 's') . ' ajouté(e).');
    }

    /** Modèle CSV à remplir (une colonne). */
    public function template(Request $request)
    {
        $this->userScope($request->user());
        $type = array_key_exists((string) $request->query('type'), self::TYPES) ? $request->query('type') : 'employment';
        $header = ['grade' => 'Grade', 'category' => 'Catégorie', 'employment' => 'Emploi', 'function' => 'Fonction'][$type];
        $examples = ['grade' => ['A3', 'A4', 'B1'], 'category' => ['A', 'B', 'C'], 'employment' => ['Administrateur des services financiers', 'Attaché d\'administration', 'Secrétaire de direction'], 'function' => ['Chef de service', 'Sous-directeur']][$type];

        return response()->streamDownload(function () use ($header, $examples) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [$header], ';');
            foreach ($examples as $e) {
                fputcsv($out, [$e], ';');
            }
            fclose($out);
        }, 'modele-import-' . $type . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Import d'une liste (Excel / CSV, première colonne) : crée les valeurs manquantes. */
    public function import(Request $request)
    {
        [$type, $id] = $this->target($request);
        $data = $request->validate([
            'reference_type' => ['required', 'in:' . implode(',', array_keys(self::TYPES))],
            'list_file' => ['required', 'file', 'mimes:xlsx,xls,csv,txt', 'max:2048'],
        ]);

        $import = new ReferenceListImport();
        \Maatwebsite\Excel\Facades\Excel::import($import, $request->file('list_file'));

        $headers = ['emploi', 'emplois', 'grade', 'grades', 'categorie', 'categories', 'fonction', 'fonctions', 'libelle', 'intitule', 'designation'];
        $existing = PersonnelJobReference::query()
            ->where('administration_type', $type)->where('administration_id', $id)->where('reference_type', $data['reference_type'])
            ->pluck('label')->map(fn ($l) => mb_strtolower(trim($l)))->flip()->all();

        $created = 0;
        $duplicates = 0;
        $invalid = 0;
        $seen = [];
        foreach (array_slice($import->rows, 0, 5000) as $i => $row) {
            $raw = is_array($row) ? ($row[0] ?? '') : $row;
            $label = trim(preg_replace('/\s+/', ' ', (string) $raw));
            if ($label === '') {
                continue;
            }
            if ($i === 0 && in_array(mb_strtolower(\Illuminate\Support\Str::ascii($label)), $headers, true)) {
                continue;
            }
            if (mb_strlen($label) > 100) {
                $invalid++;
                continue;
            }
            $key = mb_strtolower($label);
            if (isset($existing[$key]) || isset($seen[$key])) {
                $duplicates++;
                continue;
            }
            $seen[$key] = true;
            PersonnelJobReference::create([
                'administration_type' => $type, 'administration_id' => $id,
                'reference_type' => $data['reference_type'], 'label' => $label, 'is_active' => true,
            ]);
            $created++;
        }

        $msg = "{$created} valeur(s) importée(s) dans « " . self::TYPES[$data['reference_type']] . ' »';
        if ($duplicates) {
            $msg .= ", {$duplicates} déjà existante(s) ignorée(s)";
        }
        if ($invalid) {
            $msg .= ", {$invalid} ligne(s) trop longue(s) (100 caractères max) ignorée(s)";
        }

        return $this->back($type, $id)->with($created > 0 || $duplicates > 0 ? 'success' : 'error', $msg . '.');
    }

    public function destroy(Request $request, PersonnelJobReference $reference)
    {
        $scope = $this->userScope($request->user());
        abort_unless($scope === null || ($scope['type'] === $reference->administration_type && $scope['id'] === (string) $reference->administration_id), 403);
        [$t, $i] = [$reference->administration_type, $reference->administration_id];
        $reference->delete();

        return $this->back($t, $i)->with('success', 'Valeur supprimée. Les agents déjà renseignés conservent leur valeur.');
    }
}
