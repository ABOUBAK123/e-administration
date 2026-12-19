<?php

namespace App\Services\Personnel;

use App\Models\PersonnelApproverDelegation;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeaveRequest;
use App\Models\User;
use App\Models\UserDirectionAssignment;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Absences, intérim et rappels sur la chaîne de validation des congés annuels.
 *
 * - Un valideur est « absent » s'il a lui-même un congé approuvé couvrant la date du jour.
 * - Son intérim est assuré par un utilisateur de même niveau : même profil applicatif et
 *   même direction (UserDirectionAssignment), lui-même présent.
 * - Les relais et rappels sont tracés dans metadata.approval_workflow (events, relays).
 */
class LeaveApproverRelayService
{
    /** Délai (heures) avant rappel d'un valideur présent qui n'a pas traité la demande. */
    public const REMINDER_AFTER_HOURS = 48;

    /** Intervalle (heures) entre deux rappels / alertes. */
    public const REMINDER_REPEAT_HOURS = 24;

    /** Comptes utilisateurs (ids) correspondant à une fiche agent. */
    public function accountIdsForEmployee(PersonnelEmployee $employee): array
    {
        $ids = [];
        if ($employee->linked_user_id) {
            $ids[] = (string) $employee->linked_user_id;
        }
        $email = trim((string) $employee->email);
        if ($email !== '') {
            $ids = array_merge($ids, User::query()->where('email', $email)->pluck('id')->map(fn ($v) => (string) $v)->all());
        }

        return array_values(array_unique($ids));
    }

    /** Fiches agent d'un compte utilisateur. */
    private function employeesForUser(User $user)
    {
        return PersonnelEmployee::query()
            ->where(function ($q) use ($user) {
                $q->where('linked_user_id', $user->id);
                if (!empty($user->email)) {
                    $q->orWhere('email', $user->email);
                }
            })
            ->get();
    }

    public function isAbsent(string $userId, ?Carbon $on = null): bool
    {
        $user = User::find($userId);
        if (!$user) {
            return false;
        }
        $day = ($on ?? now())->copy()->startOfDay();
        $employeeIds = $this->employeesForUser($user)->pluck('id')->all();
        if (empty($employeeIds)) {
            return false;
        }

        $leaves = PersonnelLeaveRequest::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->whereDate('start_date', '<=', $day->toDateString())
            ->whereDate('end_date', '>=', $day->toDateString())
            ->get();

        foreach ($leaves as $leave) {
            $segments = $leave->metadata['annual_segments'] ?? null;
            if (is_array($segments) && !empty($segments)) {
                foreach ($segments as $seg) {
                    if (!empty($seg['start_date']) && !empty($seg['end_date'])
                        && $day->betweenIncluded(Carbon::parse($seg['start_date'])->startOfDay(), Carbon::parse($seg['end_date'])->startOfDay())) {
                        return true;
                    }
                }
                continue;
            }

            return true;
        }

        return false;
    }

    /** Intérimaire choisi par le valideur pour aujourd'hui, s'il est lui-même présent. */
    public function activeDelegate(string $userId): ?User
    {
        $delegations = PersonnelApproverDelegation::query()
            ->where('user_id', $userId)
            ->activeOn()
            ->orderByDesc('created_at')
            ->get();

        foreach ($delegations as $delegation) {
            $delegate = User::with('profile')->find($delegation->delegate_user_id);
            if ($delegate && (string) $delegate->id !== $userId && !$this->isAbsent((string) $delegate->id)) {
                return $delegate;
            }
        }

        return null;
    }

    /** Relaie immédiatement les demandes en attente d'un valideur (après création d'une délégation). */
    public function relayPendingFor(string $userId): int
    {
        $count = 0;
        PersonnelLeaveRequest::query()->where('status', 'pending')->get()->each(function ($leave) use ($userId, &$count) {
            if ((string) ($leave->metadata['approval_workflow']['current_approver_user_id'] ?? '') === $userId && $this->relayIfAbsent($leave)) {
                $count++;
            }
        });

        return $count;
    }

    /**
     * Intérimaire de même niveau : même profil + même direction, présent, hors chaîne déjà utilisée.
     *
     * @param array<int,string> $excludeUserIds
     */
    public function findInterim(string $absentUserId, array $excludeUserIds = []): ?User
    {
        $absent = User::find($absentUserId);
        if (!$absent || !$absent->profile_id) {
            return null;
        }

        $scopes = UserDirectionAssignment::query()->where('user_id', $absent->id)->get(['direction_scope_type', 'direction_scope_id']);
        $exclude = array_map('strval', array_merge([$absent->id], $excludeUserIds));

        $candidates = User::query()
            ->where('profile_id', $absent->profile_id)
            ->whereNotIn('id', $exclude)
            ->where(function ($q) {
                $q->whereNull('status')->orWhereNotIn('status', ['inactive', 'suspended', 'blocked', 'disabled']);
            })
            ->orderBy('name')
            ->get();

        foreach ($candidates as $candidate) {
            if ($scopes->isNotEmpty()) {
                $shared = UserDirectionAssignment::query()
                    ->where('user_id', $candidate->id)
                    ->where(function ($q) use ($scopes) {
                        foreach ($scopes as $s) {
                            $q->orWhere(fn ($w) => $w->where('direction_scope_type', $s->direction_scope_type)->where('direction_scope_id', $s->direction_scope_id));
                        }
                    })
                    ->exists();
                if (!$shared) {
                    continue;
                }
            }
            if ($this->isAbsent((string) $candidate->id)) {
                continue;
            }

            return $candidate;
        }

        return null;
    }

    /**
     * Si le valideur courant est absent, transfère l'étape à son intérimaire.
     * Retourne true si le valideur courant a changé.
     */
    public function relayIfAbsent(PersonnelLeaveRequest $leave): bool
    {
        $metadata = is_array($leave->metadata) ? $leave->metadata : [];
        $wf = is_array($metadata['approval_workflow'] ?? null) ? $metadata['approval_workflow'] : null;
        if (!$wf || $leave->status !== 'pending' || empty($wf['steps'])) {
            return false;
        }

        $steps = array_values($wf['steps']);
        $idx = (int) ($wf['current_step_index'] ?? 0);
        $approverId = (string) ($wf['current_approver_user_id'] ?? ($steps[$idx]['user_id'] ?? ''));
        if ($approverId === '') {
            return false;
        }

        // 1. Intérimaire choisi par le valideur (délégation depuis son espace agent), quelle que soit sa direction.
        $delegate = $this->activeDelegate($approverId);
        $reason = 'delegation';
        // Un agent ne peut pas valider sa propre demande en tant qu'intérimaire.
        $leave->loadMissing('employee');
        if ($delegate && $leave->employee && in_array((string) $delegate->id, $this->accountIdsForEmployee($leave->employee), true)) {
            $delegate = null;
        }
        if (!$delegate && !$this->isAbsent($approverId)) {
            return false;
        }

        // 2. À défaut (ou si l'intérimaire choisi est lui-même absent) : utilisateur de même niveau.
        $interim = $delegate;
        if (!$interim) {
            $reason = 'absence';
            $inChain = array_map(fn ($s) => (string) ($s['user_id'] ?? ''), $steps);
            $self = $leave->employee ? $this->accountIdsForEmployee($leave->employee) : [];
            $interim = $this->findInterim($approverId, array_merge($inChain, $self));
        }

        if (!$interim) {
            // Pas d'intérimaire : alerte (au plus une fois par jour), l'étape reste au valideur absent.
            $lastAlert = isset($wf['last_absence_alert_at']) ? Carbon::parse($wf['last_absence_alert_at']) : null;
            if (!$lastAlert || $lastAlert->lt(now()->subHours(self::REMINDER_REPEAT_HOURS))) {
                $wf['last_absence_alert_at'] = now()->toDateTimeString();
                $metadata['approval_workflow'] = $wf;
                $leave->metadata = $metadata;
                $leave->save();
                NotificationService::leaveApproverAbsentNoInterim($leave->fresh(), $approverId);
            }

            return false;
        }

        $steps[$idx]['original_user_id'] = $steps[$idx]['original_user_id'] ?? $approverId;
        $steps[$idx]['user_id'] = (string) $interim->id;
        $steps[$idx]['profile'] = (string) ($interim->profile?->name ?? ($steps[$idx]['profile'] ?? ''));
        $steps[$idx]['kind'] = ($steps[$idx]['kind'] ?? 'hierarchy');
        $steps[$idx]['relayed'] = true;

        $wf['steps'] = $steps;
        $wf['current_approver_user_id'] = (string) $interim->id;
        $events = is_array($wf['events'] ?? null) ? $wf['events'] : [];
        $events[] = [
            'event' => 'relayed',
            'at' => now()->toDateTimeString(),
            'step_index' => $idx,
            'from_user_id' => $approverId,
            'to_user_id' => (string) $interim->id,
            'reason' => $reason,
        ];
        $wf['events'] = $events;
        $metadata['approval_workflow'] = $wf;
        $leave->metadata = $metadata;
        $leave->save();

        NotificationService::leaveRelayedToInterim($leave->fresh(), $approverId, (string) $interim->id);

        return true;
    }

    /** Rappel au valideur présent qui tarde à traiter la demande. Retourne true si rappel envoyé. */
    public function remindIfStale(PersonnelLeaveRequest $leave): bool
    {
        $metadata = is_array($leave->metadata) ? $leave->metadata : [];
        $wf = is_array($metadata['approval_workflow'] ?? null) ? $metadata['approval_workflow'] : null;
        if (!$wf || $leave->status !== 'pending') {
            return false;
        }
        $approverId = (string) ($wf['current_approver_user_id'] ?? '');
        if ($approverId === '') {
            return false;
        }

        $assignedAt = !empty($wf['step_assigned_at'])
            ? Carbon::parse($wf['step_assigned_at'])
            : (collect($wf['history'] ?? [])->pluck('acted_at')->filter()->map(fn ($d) => Carbon::parse($d))->max() ?? $leave->created_at);
        if (!$assignedAt || $assignedAt->gt(now()->subHours(self::REMINDER_AFTER_HOURS))) {
            return false;
        }
        $last = !empty($wf['last_reminder_at']) ? Carbon::parse($wf['last_reminder_at']) : null;
        if ($last && $last->gt(now()->subHours(self::REMINDER_REPEAT_HOURS * 2))) {
            return false;
        }

        $wf['last_reminder_at'] = now()->toDateTimeString();
        $metadata['approval_workflow'] = $wf;
        $leave->metadata = $metadata;
        $leave->save();

        NotificationService::leaveApproverReminder($leave->fresh());

        return true;
    }

    /** Traite toutes les demandes en attente : relais d'abord, rappel ensuite. */
    public function run(): array
    {
        $stats = ['checked' => 0, 'relayed' => 0, 'reminded' => 0];

        PersonnelLeaveRequest::query()->where('status', 'pending')->orderBy('created_at')->chunk(100, function ($chunk) use (&$stats) {
            foreach ($chunk as $leave) {
                if (empty($leave->metadata['approval_workflow']['steps'] ?? null)) {
                    continue;
                }
                $stats['checked']++;
                try {
                    if ($this->relayIfAbsent($leave)) {
                        $stats['relayed']++;
                    } elseif ($this->remindIfStale($leave->fresh())) {
                        $stats['reminded']++;
                    }
                } catch (\Throwable $e) {
                    Log::warning('Congé: relais/rappel impossible', ['leave_request_id' => $leave->id, 'error' => $e->getMessage()]);
                }
            }
        });

        return $stats;
    }

    /**
     * Recalcule la chaîne d'une demande en attente avec de nouveaux étapes (supérieur modifié).
     * Les valideurs ayant déjà approuvé ne sont pas resollicités. Retourne true si modifiée.
     *
     * @param array<int,array<string,mixed>> $newSteps
     */
    public function replaceChain(PersonnelLeaveRequest $leave, array $newSteps, string $reason = 'superior_changed'): bool
    {
        $metadata = is_array($leave->metadata) ? $leave->metadata : [];
        $wf = is_array($metadata['approval_workflow'] ?? null) ? $metadata['approval_workflow'] : null;
        if (!$wf || $leave->status !== 'pending' || empty($newSteps)) {
            return false;
        }

        $oldIds = array_map(fn ($s) => (string) ($s['user_id'] ?? ''), (array) ($wf['steps'] ?? []));
        $newIds = array_map(fn ($s) => (string) ($s['user_id'] ?? ''), $newSteps);
        $oldApprover = (string) ($wf['current_approver_user_id'] ?? '');

        $approvedBy = collect($wf['history'] ?? [])
            ->filter(fn ($h) => ($h['status'] ?? null) === 'approved' && !empty($h['acted_by_user_id']))
            ->pluck('acted_by_user_id')->map(fn ($v) => (string) $v)->all();

        $newIndex = null;
        foreach ($newSteps as $i => $step) {
            if (!in_array((string) $step['user_id'], $approvedBy, true)) {
                $newIndex = $i;
                break;
            }
        }
        if ($newIndex === null) {
            return false; // tout le nouveau circuit a déjà approuvé : rien à relancer
        }
        if ($oldIds === $newIds && $oldApprover === (string) $newSteps[$newIndex]['user_id']) {
            return false;
        }

        $wf['steps'] = array_values($newSteps);
        $wf['current_step_index'] = $newIndex;
        $wf['current_approver_user_id'] = (string) $newSteps[$newIndex]['user_id'];
        $wf['step_assigned_at'] = now()->toDateTimeString();
        $wf['last_reminder_at'] = null;
        $events = is_array($wf['events'] ?? null) ? $wf['events'] : [];
        $events[] = [
            'event' => 'chain_replaced',
            'at' => now()->toDateTimeString(),
            'reason' => $reason,
            'previous_steps' => $oldIds,
            'new_steps' => $newIds,
            'previous_approver_user_id' => $oldApprover,
            'new_approver_user_id' => $wf['current_approver_user_id'],
        ];
        $wf['events'] = $events;
        $metadata['approval_workflow'] = $wf;
        $leave->metadata = $metadata;
        $leave->save();

        if ($oldApprover !== $wf['current_approver_user_id']) {
            NotificationService::leaveApproverChanged($leave->fresh(), $oldApprover);
        }

        return true;
    }
}
