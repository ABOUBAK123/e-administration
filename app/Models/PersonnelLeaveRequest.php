<?php

namespace App\Models;

use App\Models\Concerns\LogsPersonnelActivity;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\Traits\LogsActivity;

class PersonnelLeaveRequest extends Model
{
    use HasUuids;
    use LogsActivity;
    use LogsPersonnelActivity;

    protected $fillable = [
        'employee_id',
        'leave_type_id',
        'requested_by_user_id',
        'approved_by_user_id',
        'administration_type',
        'administration_id',
        'start_date',
        'end_date',
        'return_date',
        'requested_days',
        'approved_days',
        'status',
        'reason',
        'manager_comments',
        'hr_comments',
        'unexpected_absence',
        'attachment_disk',
        'attachment_path',
        'attachment_original_name',
        'attachment_mime_type',
        'attachment_size',
        'approved_at',
        'rejected_at',
        'metadata',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'return_date' => 'date',
        'requested_days' => 'decimal:2',
        'approved_days' => 'decimal:2',
        'unexpected_absence' => 'boolean',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'metadata' => 'array',
    ];

    /**
     * Justificatifs de la demande : liste metadata.attachments (plusieurs fichiers), sinon l'ancien fichier unique.
     * Chaque entrée : index, original_name, size, mime, path, disk.
     */
    public function attachmentList(): array
    {
        $list = [];
        $meta = data_get($this->metadata, 'attachments');
        if (is_array($meta)) {
            foreach (array_values($meta) as $i => $a) {
                if (!empty($a['path'])) {
                    $list[] = ['index' => $i, 'original_name' => (string) ($a['original_name'] ?? basename($a['path'])), 'size' => $a['size'] ?? null, 'mime' => $a['mime'] ?? null, 'path' => $a['path'], 'disk' => $a['disk'] ?? 'local'];
                }
            }
        }
        if (empty($list) && $this->attachment_path) {
            $list[] = ['index' => 0, 'original_name' => (string) ($this->attachment_original_name ?: basename($this->attachment_path)), 'size' => $this->attachment_size, 'mime' => $this->attachment_mime_type, 'path' => $this->attachment_path, 'disk' => $this->attachment_disk ?: 'local'];
        }

        return $list;
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(PersonnelEmployee::class, 'employee_id');
    }

    public function leaveType(): BelongsTo
    {
        return $this->belongsTo(PersonnelLeaveType::class, 'leave_type_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }
}
