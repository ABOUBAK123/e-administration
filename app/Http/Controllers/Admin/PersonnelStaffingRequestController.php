<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdministrationProfile;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelJobReference;
use App\Models\PersonnelStaffingRequest;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use App\Services\NotificationService;
use App\Services\Personnel\LeavePlanService;
use App\Services\Personnel\PersonnelSubAccess;
use App\Services\PersonnelExtractService;
use Illuminate\Http\Request;

/**
 * Demandes de personnel : les directeurs expriment leurs besoins en profils (emploi + nombre de places),
 * les RH (AGENT RH / DRH / super admin) les examinent.
 */
class PersonnelStaffingRequestController extends Controller
{
    /** Directeurs (et assimilés) + RH peuvent déposer une demande. */
    public static function canRequest(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        $service = app(LeavePlanService::class);
        $name = mb_strtoupper(trim(str_replace(['_', '-'], ' ', (string) ($user->profile?->name ?? ''))), 'UTF-8');
        $legacy = $service->canViewPlanning($user)
            || $service->isTopProfile($user->profile?->name)
            || str_contains($name, 'DIRECT')
            || str_contains($name, 'DIR CAB')
            || str_contains($name, 'CHEF CAB');

        // Le traitement RH implique le droit de déposer (comme avant pour les RH).
        return PersonnelSubAccess::allows($user, PersonnelSubAccess::STAFFING_REQUEST, $legacy)
            || PersonnelSubAccess::allows($user, PersonnelSubAccess::STAFFING_REVIEW, false);
    }

    /** Les RH voient et traitent toutes les demandes de leur périmètre. */
    public static function canReview(?User $user): bool
    {
        return $user && PersonnelSubAccess::allows($user, PersonnelSubAccess::STAFFING_REVIEW, app(LeavePlanService::class)->canViewPlanning($user));
    }

    /** Administration de rattachement du demandeur : affectation, profil, puis fiche agent liée. */
    private function requesterScope(User $user): array
    {
        $a = UserDirectionAssignment::where('user_id', $user->id)->first();
        if ($a && $a->direction_scope_id) {
            return [$a->direction_scope_type === 'recipient' ? 'recipient' : 'emitter', (string) $a->direction_scope_id];
        }
        $profile = $user->profile_id ? AdministrationProfile::find($user->profile_id) : null;
        if ($profile && $profile->administration_id) {
            return [($profile->effective_administration_type ?? 'emitter') === 'recipient' ? 'recipient' : 'emitter', (string) $profile->administration_id];
        }
        $employee = PersonnelEmployee::where('linked_user_id', $user->id)->first();
        if ($employee && $employee->administration_id) {
            return [$employee->administration_type === 'recipient' ? 'recipient' : 'emitter', (string) $employee->administration_id];
        }

        return ['emitter', ''];
    }

    private function directionLabel(User $user): string
    {
        $employee = PersonnelEmployee::with('subEntity')->where('linked_user_id', $user->id)->first();
        $label = $employee ? PersonnelExtractService::directionOf($employee) : '';

        return $label !== '' ? $label : trim((string) ($user->profile?->name ?? ''));
    }

    /** Emplois du référentiel de l'administration du demandeur (aide à la saisie). */
    public static function jobSuggestions(?User $user): array
    {
        if (!$user || !\Illuminate\Support\Facades\Schema::hasTable('personnel_job_references')) {
            return [];
        }
        [$type, $id] = app(self::class)->requesterScope($user);

        return PersonnelJobReference::query()
            ->where('reference_type', 'employment')
            ->when($id !== '', fn ($q) => $q->where('administration_type', $type)->where('administration_id', $id))
            ->orderBy('label')->limit(500)->pluck('label')->unique()->values()->all();
    }

    /** Demandes visibles : toutes celles du périmètre pour les RH, sinon les siennes. */
    public static function listFor(?User $user, ?string $status = null): \Illuminate\Support\Collection
    {
        if (!$user || !PersonnelStaffingRequest::tableReady()) {
            return collect();
        }
        $q = PersonnelStaffingRequest::query()->with(['requester', 'decider'])->latest();
        if (self::canReview($user)) {
            $m = new \ReflectionMethod(AdminController::class, 'resolveAdminScope');
            $m->setAccessible(true);
            $scope = $m->invoke(app(AdminController::class));
            if ($scope) {
                $q->where('administration_type', ($scope['type'] ?? null) === 'recipient' ? 'recipient' : 'emitter')
                    ->where('administration_id', $scope['id'] ?? null);
            }
        } else {
            $q->where('requested_by_user_id', (string) $user->id);
        }
        if ($status && isset(PersonnelStaffingRequest::STATUSES[$status])) {
            $q->where('status', $status);
        }

        return collect($q->limit(500)->get()->all());
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless(self::canRequest($user), 403, 'Seuls les directeurs peuvent déposer une demande de personnel.');
        abort_unless(PersonnelStaffingRequest::tableReady(), 503, 'Module non migré.');

        $data = $request->validate([
            'job_title' => ['required', 'string', 'max:191'],
            'requested_count' => ['required', 'integer', 'min:1', 'max:999'],
            'priority' => ['required', 'in:urgent,high,normal,low'],
            'desired_date' => ['nullable', 'date', 'after_or_equal:today'],
            'justification' => ['nullable', 'string', 'max:2000'],
        ]);

        [$type, $id] = $this->requesterScope($user);
        PersonnelStaffingRequest::create([
            'administration_type' => $type,
            'administration_id' => $id !== '' ? $id : null,
            'direction_label' => $this->directionLabel($user),
            'job_title' => trim($data['job_title']),
            'requested_count' => (int) $data['requested_count'],
            'priority' => $data['priority'],
            'desired_date' => $data['desired_date'] ?? null,
            'justification' => $data['justification'] ?? null,
            'status' => 'pending',
            'requested_by_user_id' => (string) $user->id,
        ]);

        return $this->back('Demande de personnel enregistrée et transmise aux RH.');
    }

    public function decide(Request $request, PersonnelStaffingRequest $staffingRequest)
    {
        $user = $request->user();
        abort_unless(self::canReview($user), 403);
        $data = $request->validate([
            'status' => ['required', 'in:accepted,fulfilled,rejected'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->abortIfOutOfScope($user, $staffingRequest);

        $staffingRequest->update([
            'status' => $data['status'],
            'decided_by_user_id' => (string) $user->id,
            'decided_at' => now(),
            'hr_comments' => $data['comment'] ?? null,
        ]);

        $label = PersonnelStaffingRequest::STATUSES[$data['status']];
        NotificationService::notify(
            recipientId: (string) $staffingRequest->requested_by_user_id,
            type: 'workflow',
            title: 'Demande de personnel : ' . mb_strtolower($label),
            message: sprintf('%d poste(s) « %s » — %s.', $staffingRequest->requested_count, $staffingRequest->job_title, mb_strtolower($label)),
            actionUrl: route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'career', 'career_subtab' => 'staffing'])
        );

        return $this->back('Demande mise à jour : ' . mb_strtolower($label) . '.');
    }

    public function cancel(Request $request, PersonnelStaffingRequest $staffingRequest)
    {
        $user = $request->user();
        abort_unless((string) $staffingRequest->requested_by_user_id === (string) $user->id || self::canReview($user), 403);
        abort_unless($staffingRequest->status === 'pending', 422, 'Seule une demande en attente peut être annulée.');

        $staffingRequest->update(['status' => 'cancelled', 'decided_by_user_id' => (string) $user->id, 'decided_at' => now()]);

        return $this->back('Demande annulée.');
    }

    private function abortIfOutOfScope(User $user, PersonnelStaffingRequest $r): void
    {
        $admin = app(AdminController::class);
        $m = new \ReflectionMethod(AdminController::class, 'abortIfPersonnelScopeMismatch');
        $m->setAccessible(true);
        $m->invokeArgs($admin, [$r->administration_type, $r->administration_id, 'Cette demande est hors de votre périmètre d\'administration.']);
    }

    private function back(string $message)
    {
        return redirect()->route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'career', 'career_subtab' => 'staffing'])
            ->with('success', $message);
    }
}
