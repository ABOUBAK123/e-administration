<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Association « type de document RH -> modele de document » propre a chaque administration.
 */
class PersonnelDocumentBinding extends Model
{
    use HasUuids;

    protected $fillable = ['administration_type', 'administration_id', 'document_type', 'template_id', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'template_id');
    }
}
