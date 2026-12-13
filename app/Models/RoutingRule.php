<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class RoutingRule extends Model
{
    use HasUuids;

    protected $fillable = ['template_id', 'target_type', 'recipient_id', 'emitter_id', 'sub_entity_code', 'permission', 'target_user_id', 'condition_field', 'condition_operator', 'condition_value', 'priority', 'is_active'];
    protected $casts = ['is_active' => 'boolean', 'priority' => 'integer'];

    public function template() { return $this->belongsTo(DocumentTemplate::class, 'template_id'); }
    public function recipient() { return $this->belongsTo(RecipientAdministration::class, 'recipient_id'); }
    public function emitter() { return $this->belongsTo(IssuingAdministration::class, 'emitter_id'); }
    /** Entité sous tutelle de l'administration ciblée qui doit recevoir le document (null = administration entière). */
    public function subEntity()
    {
        $type = $this->target_type === 'emitter' ? 'emitter' : 'recipient';
        $adminId = $this->target_type === 'emitter' ? $this->emitter_id : $this->recipient_id;

        return SubEntity::query()
            ->where('scope_type', $type)
            ->where('scope_id', (string) $adminId)
            ->whereRaw('UPPER(code) = ?', [strtoupper((string) $this->sub_entity_code)])
            ->first();
    }
    public function targetUser() { return $this->belongsTo(User::class, 'target_user_id'); }
}
