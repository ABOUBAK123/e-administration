<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Document extends Model
{
    use HasUuids, SoftDeletes;

    protected $fillable = [
        'id', 'title', 'description', 'file_path', 'signed_file_path', 'final_file_path', 'file_size', 'mime_type',
        'status', 'owner_id', 'created_by', 'issuing_administration_id',
        'recipient_administration_id', 'document_number', 'sub_entity_code', 'qr_token', 'signed_at',
        'source_template_id',
    ];

    protected $casts = ['signed_at' => 'datetime', 'file_size' => 'integer'];

    protected static function booted(): void
    {
        // Règles de routage : dès que le document passe à « signé », il est acheminé vers la cible de la règle.
        static::updated(function (self $document): void {
            if ($document->wasChanged('status') && $document->status === 'signed') {
                app(\App\Services\RoutingRuleService::class)->routeOnSignature($document);
            }
        });
    }

    public function owner() { return $this->belongsTo(User::class, 'owner_id'); }
    public function versions() { return $this->hasMany(DocumentVersion::class); }
    public function signatures() { return $this->hasMany(Signature::class); }
    public function qrCodes() { return $this->hasMany(QrCode::class); }
    public function executions() { return $this->hasMany(WorkflowExecution::class); }
    public function preferences() { return $this->hasMany(DocumentUserPreference::class); }
    public function signatureRequests() { return $this->hasMany(SignatureRequest::class); }
    public function issuingAdministration() { return $this->belongsTo(IssuingAdministration::class, 'issuing_administration_id'); }
}
