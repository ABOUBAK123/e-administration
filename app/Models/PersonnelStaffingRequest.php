<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;

/**
 * Demande de personnel : un directeur exprime un besoin en profils (emploi + nombre de places).
 */
class PersonnelStaffingRequest extends Model
{
    use HasUuids;

    public const STATUSES = [
        'pending' => 'En attente',
        'accepted' => 'Prise en compte',
        'fulfilled' => 'Satisfaite',
        'rejected' => 'Rejetée',
        'cancelled' => 'Annulée',
    ];

    public const PRIORITIES = [
        'urgent' => 'Urgente',
        'high' => 'Élevée',
        'normal' => 'Normale',
        'low' => 'Faible',
    ];

    protected $fillable = [
        'administration_type', 'administration_id', 'direction_label', 'job_title', 'requested_count',
        'priority', 'desired_date', 'justification', 'status', 'requested_by_user_id',
        'decided_by_user_id', 'decided_at', 'hr_comments',
    ];

    protected $casts = [
        'requested_count' => 'integer',
        'desired_date' => 'date',
        'decided_at' => 'datetime',
    ];

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by_user_id');
    }

    public static function tableReady(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('personnel_staffing_requests');
    }
}
