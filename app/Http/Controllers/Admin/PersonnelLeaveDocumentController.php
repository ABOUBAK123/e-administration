<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdministrationProfile;
use App\Models\DocumentTemplate;
use App\Models\PersonnelDocumentBinding;
use App\Models\PersonnelEmployeeDocument;
use App\Models\PersonnelLeaveRequest;
use App\Models\UserDirectionAssignment;
use App\Services\Personnel\PersonnelLeaveDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Parametrage des modeles de documents RH par administration, telechargement
 * et regeneration des documents de conge (titre de conge, decision de conge).
 */
class PersonnelLeaveDocumentController extends Controller
{
    /** Super admin, SUPER ADMIN / AGENT RH : visibilite globale. */
    private function hasGlobalAccess($user): bool
    {
        if (!$user) {
            return false;
        }
        if ($user->role === 'admin' && !$user->profile_id) {
            return true;
        }
        $profile = $user->profile_id ? AdministrationProfile::find($user->profile_id) : null;
        $name = strtoupper(preg_replace('/[\s_\-]+/', ' ', Str::ascii((string) ($profile->name ?? ''))));

        return str_contains($name, 'SUPER ADMIN') || str_contains($name, 'AGENT RH');
    }

    /** Administration (type, id) a laquelle l'utilisateur est rattache, ou null si acces global. */
    private function userScope($user): ?array
    {
        if ($this->hasGlobalAccess($user)) {
            return null;
        }
        $a = UserDirectionAssignment::where('user_id', $user->id)->first();
        if ($a && $a->direction_scope_id) {
            return ['type' => $a->direction_scope_type === 'recipient' ? 'recipient' : 'emitter', 'id' => (string) $a->direction_scope_id];
        }
        $profile = $user->profile_id ? AdministrationProfile::find($user->profile_id) : null;
        if ($profile && $profile->administration_id) {
            return ['type' => ($profile->effective_administration_type ?? 'emitter') === 'recipient' ? 'recipient' : 'emitter', 'id' => (string) $profile->administration_id];
        }

        return ['type' => 'none', 'id' => ''];
    }

    private function canAccessLeave(PersonnelLeaveRequest $leave): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }
        $leave->loadMissing('employee');
        $emp = $leave->employee;
        $ownIds = array_filter([(string) ($emp->user_id ?? ''), (string) ($emp->linked_user_id ?? ''), (string) ($leave->requested_by_user_id ?? '')]);
        if (in_array((string) $user->id, $ownIds, true)) {
            return true;
        }
        $scope = $this->userScope($user);
        if ($scope === null) {
            return true;
        }

        return $scope['type'] === (string) $leave->administration_type && $scope['id'] === (string) $leave->administration_id;
    }

    public function saveBindings(Request $request)
    {
        $validated = $request->validate([
            'administration_type' => ['required', 'in:emitter,recipient'],
            'administration_id' => ['required', 'string', 'max:64'],
            'templates' => ['nullable', 'array'],
            'templates.*' => ['nullable', 'string', 'max:64'],
        ]);

        $scope = $this->userScope(auth()->user());
        if ($scope !== null) {
            abort_if($scope['type'] === 'none', 403);
            $validated['administration_type'] = $scope['type'];
            $validated['administration_id'] = $scope['id'];
        }

        foreach (array_keys(PersonnelLeaveDocumentService::TYPES) as $type) {
            $templateId = trim((string) ($validated['templates'][$type] ?? ''));
            if ($templateId !== '' && !DocumentTemplate::whereKey($templateId)->exists()) {
                continue;
            }
            PersonnelDocumentBinding::updateOrCreate(
                [
                    'administration_type' => $validated['administration_type'],
                    'administration_id' => $validated['administration_id'],
                    'document_type' => $type,
                ],
                ['template_id' => $templateId !== '' ? $templateId : null, 'is_active' => $templateId !== '']
            );
        }

        return redirect()->route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'leave', 'leave_subtab' => 'parameters'])
            ->with('success', 'Modèles de documents RH enregistrés.');
    }

    public function download(PersonnelLeaveRequest $leaveRequest, string $type)
    {
        abort_unless(isset(PersonnelLeaveDocumentService::TYPES[$type]), 404);
        abort_unless($this->canAccessLeave($leaveRequest), 403);
        // Disponible uniquement une fois le circuit de validation termine (DRH / DIR CAB).
        abort_unless(app(PersonnelLeaveDocumentService::class)->isFinalized($leaveRequest), 403, 'Le document sera disponible à la fin du circuit de validation.');

        $info = data_get($leaveRequest->metadata, 'generated_documents.' . $type);
        $doc = !empty($info['employee_document_id']) ? PersonnelEmployeeDocument::find($info['employee_document_id']) : null;
        abort_unless($doc && Storage::disk($doc->disk)->exists($doc->path), 404);

        return Storage::disk($doc->disk)->download($doc->path, $doc->original_name);
    }

    public function regenerate(PersonnelLeaveRequest $leaveRequest, string $type, PersonnelLeaveDocumentService $service)
    {
        abort_unless(isset(PersonnelLeaveDocumentService::TYPES[$type]), 404);
        abort_unless($leaveRequest->status === 'approved', 422);
        $user = auth()->user();
        abort_unless($this->hasGlobalAccess($user) || ($this->userScope($user)['id'] ?? null) === (string) $leaveRequest->administration_id, 403);

        $result = $service->generate($leaveRequest, $type, true);

        return back()->with(
            ($result['status'] ?? '') === 'ok' ? 'success' : 'error',
            ($result['status'] ?? '') === 'ok'
                ? PersonnelLeaveDocumentService::TYPES[$type]['label'] . ' généré.'
                : ($result['message'] ?? 'Échec de la génération.')
        );
    }
}
