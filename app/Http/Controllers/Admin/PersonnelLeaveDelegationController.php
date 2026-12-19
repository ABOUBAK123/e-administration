<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PersonnelApproverDelegation;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use App\Services\Personnel\LeaveApproverRelayService;
use App\Services\UserPermissionsService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Le valideur de congés choisit lui-même son intérimaire (depuis son espace agent),
 * même s'il appartient à une autre direction.
 */
class PersonnelLeaveDelegationController extends Controller
{
    public const PERMISSION = 'personnel.leave.validation';

    /** Utilisateurs pouvant être choisis comme intérimaires : même administration, droit de valider les congés. */
    public static function candidatesFor(User $user)
    {
        $scopeIds = UserDirectionAssignment::query()->where('user_id', $user->id)->pluck('direction_scope_id')->filter()->unique()->all();
        $perms = app(UserPermissionsService::class);

        $query = User::query()->where('id', '!=', $user->id)->orderBy('name');
        if (!empty($scopeIds)) {
            $query->whereIn('id', UserDirectionAssignment::query()->whereIn('direction_scope_id', $scopeIds)->select('user_id'));
        }

        return $query->get()->filter(fn (User $u) => $perms->can($u, self::PERMISSION))->values();
    }

    public static function canDelegate(?User $user): bool
    {
        return $user && app(UserPermissionsService::class)->can($user, self::PERMISSION);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless(self::canDelegate($user), 403, 'Seuls les valideurs de congés peuvent désigner un intérimaire.');

        $data = $request->validate([
            'delegate_user_id' => ['required', 'string', 'exists:users,id'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        if ($data['delegate_user_id'] === (string) $user->id) {
            throw ValidationException::withMessages(['delegate_user_id' => 'Vous ne pouvez pas être votre propre intérimaire.']);
        }
        if (!self::candidatesFor($user)->contains('id', $data['delegate_user_id'])) {
            throw ValidationException::withMessages(['delegate_user_id' => 'Cet utilisateur ne peut pas assurer votre intérim (administration différente ou pas de droit de validation des congés).']);
        }

        PersonnelApproverDelegation::create([
            'user_id' => $user->id,
            'delegate_user_id' => $data['delegate_user_id'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'note' => $data['note'] ?? null,
            'is_active' => true,
        ]);

        $moved = app(LeaveApproverRelayService::class)->relayPendingFor((string) $user->id);

        return $this->back($request)->with('success', 'Intérimaire enregistré.' . ($moved > 0 ? " {$moved} demande(s) en attente lui ont été transmises." : ''));
    }

    public function destroy(Request $request, PersonnelApproverDelegation $delegation)
    {
        abort_unless((string) $delegation->user_id === (string) $request->user()->id, 403);
        $delegation->update(['is_active' => false]);

        return $this->back($request)->with('success', 'Intérim annulé. Les demandes déjà transmises restent chez l\'intérimaire.');
    }

    private function back(Request $request)
    {
        return redirect()->route('admin.index', [
            'tab' => 'personnel',
            'personnel_tab' => 'agent-space',
            'agent_space_tab' => 'leave',
        ]);
    }
}
