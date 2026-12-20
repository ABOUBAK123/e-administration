<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeavePlan;
use App\Services\Personnel\LeavePlanService;
use App\Services\UserPermissionsService;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Planning de congé : l'agent propose sa date prévisionnelle, sa hiérarchie la valide.
 */
class PersonnelLeavePlanController extends Controller
{
    private function adminController(): array
    {
        return [app(AdminController::class), AdminController::class];
    }

    /** Appel d'une méthode privée de AdminController (périmètre d'administration, recherche espace agent). */
    private function callAdmin(string $method, array $args = [])
    {
        [$instance, $class] = $this->adminController();
        $m = new \ReflectionMethod($class, $method);
        $m->setAccessible(true);

        return $m->invokeArgs($instance, $args);
    }

    private function backToAgentSpace(Request $request, string $message)
    {
        $params = ['tab' => 'personnel', 'personnel_tab' => 'agent-space', 'agent_space_tab' => 'leave_plan'];
        if ($request->input('selected_employee')) {
            $params['selected_employee'] = $request->input('selected_employee');
        }

        return redirect()->route('admin.index', $params)->with('success', $message);
    }

    public function store(Request $request, LeavePlanService $service)
    {
        $data = $request->validate([
            'employee_id' => ['required', 'string'],
            'planned_start_date' => ['required', 'date'],
            'planned_days' => ['required', 'integer', 'min:1', 'max:' . LeavePlanService::MAX_DAYS],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $employee = PersonnelEmployee::findOrFail($data['employee_id']);
        $user = $request->user();
        $own = (string) $employee->linked_user_id === (string) $user->id;
        if (!$own && !$this->callAdmin('canSearchAgentSpaceForUser', [$user])) {
            abort(403, 'Vous ne pouvez proposer un planning que pour votre propre dossier.');
        }
        $this->callAdmin('abortIfPersonnelEmployeeOutsideScope', [$employee]);

        $start = Carbon::parse($data['planned_start_date']);
        $service->submit($employee, $start, LeavePlanService::endDateFor($start, (int) $data['planned_days']), $data['note'] ?? null, (string) $user->id);

        return $this->backToAgentSpace($request, 'Planning de congé enregistré et transmis pour validation.');
    }

    public function decide(Request $request, PersonnelLeavePlan $plan, LeavePlanService $service)
    {
        abort_unless(app(UserPermissionsService::class)->can($request->user(), 'personnel.leave.validation'), 403);
        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->callAdmin('abortIfPersonnelScopeMismatch', [$plan->administration_type, $plan->administration_id, 'Ce planning est hors de votre périmètre d\'administration.']);

        $service->decide($plan, $request->user(), $data['status'], $data['comment'] ?? null);

        return redirect()->route('admin.index', ['tab' => 'personnel', 'personnel_tab' => 'leave', 'leave_subtab' => 'validation'])
            ->with('success', $data['status'] === 'approved' ? 'Planning validé.' : 'Planning refusé.');
    }

    public function cancel(Request $request, PersonnelLeavePlan $plan, LeavePlanService $service)
    {
        $user = $request->user();
        $plan->loadMissing('employee');
        $own = (string) $plan->employee?->linked_user_id === (string) $user->id;
        if (!$own && !$this->callAdmin('canSearchAgentSpaceForUser', [$user])) {
            abort(403);
        }
        $service->cancel($plan, $user);

        return $this->backToAgentSpace($request, 'Planning de congé annulé.');
    }
}
