<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * Planning de congé : date prévisionnelle de congé annuel d'un agent, validée par la même
 * chaîne hiérarchique que le congé annuel (metadata.approval_workflow).
 */
class PersonnelLeavePlan extends Model
{
    use HasUuids;

    protected $fillable = [
        'employee_id', 'administration_type', 'administration_id', 'plan_year',
        'planned_start_date', 'planned_end_date', 'planned_days', 'note', 'status',
        'requested_by_user_id', 'decided_by_user_id', 'approved_at', 'rejected_at', 'manager_comments',
        'notice_sent_at', 'reminder_sent_at', 'metadata',
    ];

    protected $casts = [
        'planned_start_date' => 'date',
        'planned_end_date' => 'date',
        'planned_days' => 'float',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'notice_sent_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(PersonnelEmployee::class, 'employee_id');
    }

    public function currentApproverId(): string
    {
        return (string) data_get($this->metadata, 'approval_workflow.current_approver_user_id', '');
    }

    /** Date de retour (calculée à la création, sinon lendemain ouvré de la fin). */
    public function returnDate(): \Carbon\Carbon
    {
        $stored = data_get($this->metadata, 'planned_return_date');

        return $stored ? \Carbon\Carbon::parse($stored) : \App\Services\Personnel\LeavePlanService::returnDateFor($this->planned_end_date);
    }

    public static function tableReady(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('personnel_leave_plans');
    }
}
