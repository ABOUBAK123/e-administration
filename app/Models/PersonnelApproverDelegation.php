<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Intérim de validation des congés choisi par un valideur pour une période donnée.
 */
class PersonnelApproverDelegation extends Model
{
    use HasUuids;

    protected $fillable = ['user_id', 'delegate_user_id', 'start_date', 'end_date', 'note', 'is_active'];

    protected $casts = ['start_date' => 'date', 'end_date' => 'date', 'is_active' => 'boolean'];

    public function delegate(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delegate_user_id');
    }

    public function scopeActiveOn($query, $day = null)
    {
        $d = ($day ?? now())->toDateString();

        return $query->where('is_active', true)->whereDate('start_date', '<=', $d)->whereDate('end_date', '>=', $d);
    }
}
