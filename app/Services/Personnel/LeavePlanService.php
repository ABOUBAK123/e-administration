<?php

namespace App\Services\Personnel;

use App\Http\Controllers\Admin\AdminController;
use App\Models\PersonnelEmployee;
use App\Models\PersonnelLeavePlan;
use App\Models\PersonnelLeaveRequest;
use App\Models\User;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Planning de congé : date prévisionnelle de congé annuel validée par la même chaîne
 * hiérarchique que le congé annuel, puis invitation (J-1 mois) et relance (+2 jours)
 * pour que l'agent dépose sa demande de congé.
 */
class LeavePlanService
{
    /** Délai avant la date prévue à partir duquel l'agent est invité à faire sa demande. */
    public const NOTICE_MONTHS_BEFORE = 1;

    /** Délai (jours) entre l'invitation et la relance. */
    public const REMINDER_AFTER_DAYS = 2;

    public const MAX_DAYS = 30;

    /** Appel d'une méthode privée de AdminController (règles de hiérarchie déjà éprouvées). */
    private function admin(string $name, array $args = [])
    {
        $controller = app(AdminController::class);
        $m = new \ReflectionMethod($controller, $name);
        $m->setAccessible(true);

        return $m->invokeArgs($controller, $args);
    }

    private function normalizeProfile(?string $name): string
    {
        return (string) $this->admin('normalizeProfileName', [$name]);
    }

    /** Cabinet : DIR CAB, CHEF CAB, directeur / chef de cabinet. */
    public function isCabinetProfile(?string $profileName): bool
    {
        $n = $this->normalizeProfile($profileName);

        return $n !== '' && (str_contains($n, 'CABINET') || preg_match('/\b(DIR|DIRECTEUR|CHEF|DC)\s*\.?\s*CAB\b/', $n) === 1);
    }

    /** Fin de chaîne hiérarchique : directeur (général), DIR CAB ou CHEF CAB. Chef de service / sous-directeur : on continue. */
    public function isTopProfile(?string $profileName): bool
    {
        $n = $this->normalizeProfile($profileName);
        if ($n === '') {
            return false;
        }
        if ($this->isCabinetProfile($profileName)) {
            return true;
        }
        if (str_contains($n, 'SOUS DIRECTEUR') || str_contains($n, 'SOUS DIR')) {
            return false;
        }

        return str_contains($n, 'DIRECTEUR') || (bool) $this->admin('isDirectorOrGeneralProfile', [$profileName]);
    }

    /**
     * Chaîne du planning : supérieur direct, puis ses supérieurs (chef de service, sous-directeur, …)
     * jusqu'à un directeur, DIR CAB ou CHEF CAB. Après un directeur, la DRH valide en dernier
     * (comme le congé annuel) ; DIR CAB / CHEF CAB clôturent seuls.
     */
    public function buildChain(PersonnelEmployee $employee): array
    {
        $steps = [];
        $visited = [];
        $currentId = $employee->user_id;
        $top = null;

        for ($i = 0; $i < 10 && $currentId; $i++) {
            if (isset($visited[$currentId])) {
                break;
            }
            $visited[$currentId] = true;
            $approver = User::with('profile')->find($currentId);
            if (!$approver) {
                break;
            }
            $profileName = $approver->profile?->name;
            $steps[] = ['user_id' => $approver->id, 'profile' => (string) $profileName, 'kind' => 'hierarchy'];
            if ($this->isTopProfile($profileName)) {
                $top = $profileName;
                break;
            }
            $currentId = $this->admin('resolveSuperiorUserId', [$approver, $employee]);
        }

        // Directeur (hors cabinet) : validation finale par le DRH, sauf si l'agent relève déjà de la DRH.
        if (!empty($steps) && $top !== null && !$this->isCabinetProfile($top)
            && !$this->admin('isDrhAdministration', [$employee->administration_type, $employee->administration_id])) {
            $drhScope = $this->admin('resolveDrhScope', [$employee->administration_type]);
            $drh = $drhScope ? $this->admin('resolveDirectorUserForScope', [$drhScope['type'], $drhScope['id']]) : null;
            if ($drh && !isset($visited[$drh->id])) {
                $steps[] = ['user_id' => $drh->id, 'profile' => (string) ($drh->profile?->name ?? ''), 'kind' => 'drh_final'];
            }
        }

        return $steps;
    }

    /** Date de fin = début + nombre de jours − 1. */
    public static function endDateFor(Carbon $start, int $days): Carbon
    {
        return $start->copy()->startOfDay()->addDays(max(1, $days) - 1);
    }

    /** Date de retour : lendemain de la fin, reporté au prochain jour ouvré (hors samedi/dimanche). */
    public static function returnDateFor(Carbon $end): Carbon
    {
        $d = $end->copy()->startOfDay()->addDay();
        while ($d->isWeekend()) {
            $d->addDay();
        }

        return $d;
    }

    /** Vue d'ensemble des plannings par direction : super admin, AGENT RH, DRH (profil ou direction DRH). */
    public function canViewPlanning(?User $user): bool
    {
        if (!$user) {
            return false;
        }
        if ($this->admin('hasGlobalLeaveVisibility', [$user])) {
            return true;
        }
        $profile = $this->normalizeProfile($user->profile?->name ?? '');
        if ($profile !== '' && (str_contains($profile, 'DRH') || str_contains($profile, 'RESSOURCES HUMAINES'))) {
            return true;
        }

        return \App\Models\UserDirectionAssignment::query()->where('user_id', $user->id)->get(['direction_scope_type', 'direction_scope_id'])
            ->contains(fn ($a) => (bool) $this->admin('isDrhAdministration', [$a->direction_scope_type, $a->direction_scope_id]));
    }

    /** Jours encore planifiables sur l'année (30 − plannings en validation ou validés). */
    public function remainingDays(string $employeeId, int $year): float
    {
        $used = (float) PersonnelLeavePlan::query()
            ->where('employee_id', $employeeId)
            ->where('plan_year', $year)
            ->whereIn('status', ['pending', 'approved'])
            ->sum('planned_days');

        return max(0.0, self::MAX_DAYS - $used);
    }

    public function submit(PersonnelEmployee $employee, Carbon $start, Carbon $end, ?string $note, ?string $byUserId): PersonnelLeavePlan
    {
        $start = $start->copy()->startOfDay();
        $end = $end->copy()->startOfDay();
        if ($start->lt(now()->startOfDay())) {
            throw ValidationException::withMessages(['planned_start_date' => 'La date prévisionnelle de congé doit être dans le futur.']);
        }
        if ($end->lt($start)) {
            throw ValidationException::withMessages(['planned_end_date' => 'La date de fin doit être postérieure à la date de début.']);
        }
        $days = $start->diffInDays($end) + 1;
        if ($days > self::MAX_DAYS) {
            throw ValidationException::withMessages(['planned_end_date' => 'Le congé annuel ne peut pas dépasser ' . self::MAX_DAYS . ' jours.']);
        }

        $plan = DB::transaction(function () use ($employee, $start, $end, $days, $note, $byUserId) {
            PersonnelEmployee::query()->whereKey($employee->id)->lockForUpdate()->first();

            // Plusieurs plannings possibles dans l'année, tant que le total reste ≤ 30 jours et sans chevauchement.
            $remaining = $this->remainingDays((string) $employee->id, $start->year);
            if ($days > $remaining) {
                throw ValidationException::withMessages(['planned_end_date' => $remaining <= 0
                    ? 'Vos 30 jours de congé sont déjà planifiés pour ' . $start->year . '.'
                    : "Il ne vous reste que {$remaining} jour(s) à planifier pour {$start->year}."]);
            }
            $overlap = PersonnelLeavePlan::query()
                ->where('employee_id', $employee->id)
                ->whereIn('status', ['pending', 'approved'])
                ->whereDate('planned_start_date', '<=', $end->toDateString())
                ->whereDate('planned_end_date', '>=', $start->toDateString())
                ->exists();
            if ($overlap) {
                throw ValidationException::withMessages(['planned_start_date' => 'Cette période chevauche un planning existant.']);
            }
            $steps = $this->buildChain($employee);
            if (empty($steps)) {
                throw ValidationException::withMessages(['employee_id' => 'Aucun valideur hiérarchique trouvé pour ce planning. Vérifiez le supérieur hiérarchique.']);
            }

            return PersonnelLeavePlan::create([
                'employee_id' => $employee->id,
                'administration_type' => $employee->administration_type,
                'administration_id' => $employee->administration_id,
                'plan_year' => $start->year,
                'planned_start_date' => $start->toDateString(),
                'planned_end_date' => $end->toDateString(),
                'planned_days' => $days,
                'note' => $note ? mb_substr(trim($note), 0, 500) : null,
                'status' => 'pending',
                'requested_by_user_id' => $byUserId,
                'metadata' => ['planned_return_date' => self::returnDateFor($end)->toDateString(), 'approval_workflow' => [
                    'type' => 'leave_plan_hierarchical',
                    'steps' => $steps,
                    'current_step_index' => 0,
                    'current_approver_user_id' => $steps[0]['user_id'] ?? null,
                    'step_assigned_at' => now()->toDateTimeString(),
                    'history' => [],
                ]],
            ]);
        });

        $this->relayIfAbsent($plan);
        NotificationService::planSubmitted($plan->fresh());

        return $plan->fresh();
    }

    /** Valideur absent : l'étape passe à son intérimaire choisi (délégation) ou de même niveau. */
    public function relayIfAbsent(PersonnelLeavePlan $plan): bool
    {
        try {
            $relay = app(LeaveApproverRelayService::class);
            $meta = is_array($plan->metadata) ? $plan->metadata : [];
            $wf = $meta['approval_workflow'] ?? null;
            if (!$wf || $plan->status !== 'pending') {
                return false;
            }
            $steps = array_values($wf['steps']);
            $idx = (int) ($wf['current_step_index'] ?? 0);
            $approverId = (string) ($wf['current_approver_user_id'] ?? '');
            if ($approverId === '') {
                return false;
            }
            $plan->loadMissing('employee');
            $self = $plan->employee ? $relay->accountIdsForEmployee($plan->employee) : [];

            $interim = $relay->activeDelegate($approverId);
            if ($interim && in_array((string) $interim->id, $self, true)) {
                $interim = null;
            }
            if (!$interim && $relay->isAbsent($approverId)) {
                $inChain = array_map(fn ($s) => (string) ($s['user_id'] ?? ''), $steps);
                $interim = $relay->findInterim($approverId, array_merge($inChain, $self));
            }
            if (!$interim) {
                return false;
            }

            $steps[$idx]['original_user_id'] = $steps[$idx]['original_user_id'] ?? $approverId;
            $steps[$idx]['user_id'] = (string) $interim->id;
            $steps[$idx]['profile'] = (string) ($interim->profile?->name ?? ($steps[$idx]['profile'] ?? ''));
            $steps[$idx]['relayed'] = true;
            $wf['steps'] = $steps;
            $wf['current_approver_user_id'] = (string) $interim->id;
            $meta['approval_workflow'] = $wf;
            $plan->metadata = $meta;
            $plan->save();

            return true;
        } catch (\Throwable $e) {
            Log::warning('Planning congé: relais intérim impossible', ['plan_id' => $plan->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Super administrateur sans profil : peut traiter n'importe quelle étape. */
    private function canBypass(?User $actor): bool
    {
        return $actor && $actor->role === 'admin' && !$actor->profile_id;
    }

    /** Un valideur traite l'étape courante : approbation (étape suivante ou fin) ou rejet. */
    public function decide(PersonnelLeavePlan $plan, ?User $actor, string $status, ?string $comment): PersonnelLeavePlan
    {
        if ($plan->status !== 'pending') {
            throw ValidationException::withMessages(['status' => 'Ce planning n\'est plus en attente de validation.']);
        }
        if (!in_array($status, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['status' => 'Décision invalide.']);
        }

        $meta = is_array($plan->metadata) ? $plan->metadata : [];
        $wf = is_array($meta['approval_workflow'] ?? null) ? $meta['approval_workflow'] : [];
        $steps = collect($wf['steps'] ?? [])->filter(fn ($s) => !empty($s['user_id']))->values()->all();
        $idx = (int) ($wf['current_step_index'] ?? 0);
        $currentId = (string) ($wf['current_approver_user_id'] ?? ($steps[$idx]['user_id'] ?? ''));

        if (!$this->canBypass($actor) && $currentId !== '' && (string) $actor?->id !== $currentId) {
            throw ValidationException::withMessages(['status' => 'Seul le valideur courant peut traiter ce planning.']);
        }

        $wf['history'] = array_merge((array) ($wf['history'] ?? []), [[
            'acted_by_user_id' => $actor?->id,
            'acted_at' => now()->toDateTimeString(),
            'status' => $status,
            'comment' => $comment,
            'step_index' => $idx,
            'step_profile' => $steps[$idx]['profile'] ?? null,
        ]]);
        $actorName = (string) ($actor?->name ?? 'Un valideur');

        if ($status === 'approved' && $idx < count($steps) - 1) {
            $next = $idx + 1;
            $wf['current_step_index'] = $next;
            $wf['current_approver_user_id'] = $steps[$next]['user_id'];
            $wf['step_assigned_at'] = now()->toDateTimeString();
            $meta['approval_workflow'] = $wf;
            $plan->metadata = $meta;
            $plan->manager_comments = $comment ?: $plan->manager_comments;
            $plan->save();

            $this->relayIfAbsent($plan);
            NotificationService::planStepAdvanced($plan->fresh(), $actorName, $comment);

            return $plan->fresh();
        }

        $meta['approval_workflow'] = $wf;
        $plan->metadata = $meta;
        $plan->status = $status;
        $plan->decided_by_user_id = $actor?->id;
        $plan->manager_comments = $comment ?: $plan->manager_comments;
        $plan->approved_at = $status === 'approved' ? now() : null;
        $plan->rejected_at = $status === 'rejected' ? now() : null;
        $plan->save();

        NotificationService::planDecided($plan->fresh(), $actorName);
        if ($status === 'approved') {
            // Validé à moins d'un mois de la date : l'agent est invité immédiatement.
            $this->sendInviteIfDue($plan->fresh());
        }

        return $plan->fresh();
    }

    /** Annulation par l'agent (ou un RH) tant que le congé n'a pas commencé. */
    public function cancel(PersonnelLeavePlan $plan, ?User $actor): PersonnelLeavePlan
    {
        if (!in_array($plan->status, ['pending', 'approved'], true)) {
            throw ValidationException::withMessages(['status' => 'Ce planning ne peut plus être annulé.']);
        }
        $plan->status = 'cancelled';
        $plan->save();
        NotificationService::planDecided($plan->fresh(), (string) ($actor?->name ?? 'Un utilisateur'));

        return $plan->fresh();
    }

    /** L'agent a-t-il déjà déposé une demande de congé annuel correspondant à ce planning ? */
    public function hasMatchingRequest(PersonnelLeavePlan $plan): bool
    {
        return PersonnelLeaveRequest::query()
            ->where('employee_id', $plan->employee_id)
            ->whereIn('status', ['pending', 'approved'])
            ->whereHas('leaveType', fn ($q) => $q->whereIn(DB::raw('UPPER(code)'), ['ANNUAL', 'ANNUEL']))
            ->whereDate('start_date', '<=', $plan->planned_end_date->copy()->addDays(15)->toDateString())
            ->whereDate('end_date', '>=', $plan->planned_start_date->copy()->subDays(15)->toDateString())
            ->exists();
    }

    public function isInviteDue(PersonnelLeavePlan $plan, ?Carbon $now = null): bool
    {
        $now = ($now ?? now())->copy()->startOfDay();
        $start = $plan->planned_start_date->copy()->startOfDay();

        return $plan->status === 'approved'
            && $start->gte($now)
            && $now->gte($start->copy()->subMonthsNoOverflow(self::NOTICE_MONTHS_BEFORE));
    }

    /** Envoie l'invitation « faites votre demande » si elle est due et pas encore envoyée. */
    public function sendInviteIfDue(PersonnelLeavePlan $plan, ?Carbon $now = null): bool
    {
        if ($plan->notice_sent_at || !$this->isInviteDue($plan, $now) || $this->hasMatchingRequest($plan)) {
            return false;
        }
        $plan->notice_sent_at = $now ?? now();
        $plan->save();
        NotificationService::planRequestInvite($plan, false);

        return true;
    }

    /** Relance 2 jours après l'invitation si la demande n'est toujours pas déposée. */
    public function sendReminderIfDue(PersonnelLeavePlan $plan, ?Carbon $now = null): bool
    {
        $now = $now ?? now();
        if ($plan->status !== 'approved' || !$plan->notice_sent_at || $plan->reminder_sent_at) {
            return false;
        }
        if ($plan->planned_start_date->copy()->startOfDay()->lt($now->copy()->startOfDay())) {
            return false;
        }
        if ($plan->notice_sent_at->copy()->addDays(self::REMINDER_AFTER_DAYS)->gt($now) || $this->hasMatchingRequest($plan)) {
            return false;
        }
        $plan->reminder_sent_at = $now;
        $plan->save();
        NotificationService::planRequestInvite($plan, true);

        return true;
    }

    /** Traitement quotidien : invitations puis relances. */
    public function runNotices(?Carbon $now = null): array
    {
        $stats = ['invited' => 0, 'reminded' => 0];
        PersonnelLeavePlan::query()->where('status', 'approved')->orderBy('planned_start_date')->chunk(100, function ($chunk) use (&$stats, $now) {
            foreach ($chunk as $plan) {
                try {
                    if ($this->sendInviteIfDue($plan, $now)) {
                        $stats['invited']++;
                    } elseif ($this->sendReminderIfDue($plan->fresh(), $now)) {
                        $stats['reminded']++;
                    }
                } catch (\Throwable $e) {
                    Log::warning('Planning congé: invitation/relance impossible', ['plan_id' => $plan->id, 'error' => $e->getMessage()]);
                }
            }
        });

        return $stats;
    }
}
