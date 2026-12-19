<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdministrationProfile;
use App\Models\PersonnelDocumentType;
use App\Models\UserDirectionAssignment;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Paramétrage, par administration, des types de documents des agents. */
class PersonnelDocumentTypeController extends Controller
{
    /** Réservé aux administrateurs et profils SUPER ADMIN / AGENT RH (pas aux simples agents). */
    public static function canManage($user): bool
    {
        if (!$user) {
            return false;
        }
        if ($user->role === 'admin') {
            return true;
        }
        $profile = $user->profile_id ? AdministrationProfile::find($user->profile_id) : null;
        $name = strtoupper(preg_replace('/[\s_\-]+/', ' ', \Illuminate\Support\Str::ascii((string) ($profile->name ?? ''))));

        return str_contains($name, 'SUPER ADMIN') || str_contains($name, 'AGENT RH');
    }

    private function userScope($user): ?array
    {
        abort_unless(self::canManage($user), 403, 'Accès réservé aux RH.');

        if ($user->role === 'admin' && !$user->profile_id) {
            return null;
        }
        $profile = $user->profile_id ? AdministrationProfile::find($user->profile_id) : null;
        $name = strtoupper((string) ($profile->name ?? ''));
        if (str_contains($name, 'SUPER ADMIN')) {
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

    /** Administration visée : imposée par le périmètre de l'utilisateur, sinon celle du formulaire. */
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
        return redirect()->route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'employees', 'dt_admin' => $type . ':' . $id]);
    }

    private function ownedType(Request $request, PersonnelDocumentType $docType): void
    {
        $scope = $this->userScope($request->user());
        abort_unless($scope === null || ($scope['type'] === $docType->administration_type && $scope['id'] === (string) $docType->administration_id), 403);
    }

    public function store(Request $request)
    {
        [$type, $id] = $this->target($request);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:191'],
            'allow_agent_upload' => ['nullable', 'boolean'],
        ]);

        $needle = mb_strtolower(trim($data['label']));
        PersonnelDocumentType::ensureSeeded($type, $id);
        $dup = PersonnelDocumentType::query()->where('administration_type', $type)->where('administration_id', $id)->get()
            ->contains(fn ($t) => mb_strtolower(trim($t->label)) === $needle);
        if ($dup) {
            throw ValidationException::withMessages(['label' => 'Ce type de document existe déjà.']);
        }

        PersonnelDocumentType::create([
            'administration_type' => $type, 'administration_id' => $id,
            'code' => PersonnelDocumentType::makeCode($type, $id, $data['label']),
            'label' => trim($data['label']),
            'allow_agent_upload' => $request->boolean('allow_agent_upload'),
            'is_active' => true,
        ]);

        return $this->back($type, $id)->with('success', 'Type de document ajouté.');
    }

    public function update(Request $request, PersonnelDocumentType $docType)
    {
        $this->ownedType($request, $docType);
        $data = $request->validate([
            'label' => ['required', 'string', 'max:191'],
            'allow_agent_upload' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $needle = mb_strtolower(trim($data['label']));
        $dup = PersonnelDocumentType::query()->where('administration_type', $docType->administration_type)
            ->where('administration_id', $docType->administration_id)->where('id', '!=', $docType->id)->get()
            ->contains(fn ($t) => mb_strtolower(trim($t->label)) === $needle);
        if ($dup) {
            throw ValidationException::withMessages(['label' => 'Ce type de document existe déjà.']);
        }

        $docType->update([
            'label' => trim($data['label']),
            'allow_agent_upload' => $request->boolean('allow_agent_upload'),
            'is_active' => $request->boolean('is_active', true),
        ]);

        return $this->back($docType->administration_type, $docType->administration_id)->with('success', 'Type de document mis à jour.');
    }

    public function destroy(Request $request, PersonnelDocumentType $docType)
    {
        $this->ownedType($request, $docType);
        [$t, $i] = [$docType->administration_type, $docType->administration_id];
        $docType->delete();

        return $this->back($t, $i)->with('success', 'Type de document supprimé. Les documents déjà déposés sont conservés.');
    }

    /** Matérialise la liste par défaut pour pouvoir la personnaliser. */
    public function seed(Request $request)
    {
        [$type, $id] = $this->target($request);
        PersonnelDocumentType::ensureSeeded($type, $id);

        return $this->back($type, $id)->with('success', 'Types par défaut enregistrés : vous pouvez les modifier.');
    }
}
