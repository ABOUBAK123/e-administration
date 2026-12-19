<?php

namespace App\Models;

use App\Models\Concerns\LogsPersonnelActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Traits\LogsActivity;

class PersonnelEmployeeDocument extends Model
{
    use HasUuids;
    use LogsActivity;
    use LogsPersonnelActivity;

    protected $fillable = [
        'employee_id',
        'category',
        'label',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'size',
        'uploaded_by_user_id',
    ];

    /** Catégories produites par l'application : ni modifiables ni supprimables. */
    public const GENERATED_CATEGORIES = ['virtual_card_signed', 'certificate', 'decision'];

    /**
     * Un document n'est modifiable / supprimable que par la personne qui l'a téléversé
     * (CV ancien sans traçabilité : l'agent propriétaire de la fiche). Jamais un document généré.
     */
    public function isManageableBy(?User $user): bool
    {
        if (!$user || in_array((string) $this->category, self::GENERATED_CATEGORIES, true)) {
            return false;
        }
        if (!empty($this->uploaded_by_user_id)) {
            return (string) $this->uploaded_by_user_id === (string) $user->id;
        }

        return strtolower((string) $this->category) === 'cv'
            && (string) ($this->employee?->linked_user_id ?? '') === (string) $user->id;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(PersonnelEmployee::class, 'employee_id');
    }
}
