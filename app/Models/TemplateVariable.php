<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class TemplateVariable extends Model
{
    use HasUuids;

    protected $fillable = ['template_id', 'key', 'label', 'field_type', 'required', 'placeholder', 'default_value', 'options'];
    protected $casts = ['required' => 'boolean'];

    public function template() { return $this->belongsTo(DocumentTemplate::class); }

    /**
     * Éléments d'une liste : toujours un tableau de textes. Des anciennes lignes contiennent du JSON
     * encodé deux fois (« "[]" »), qui ne doit pas faire échouer l'affichage.
     */
    protected function options(): Attribute
    {
        $normalize = function ($value): array {
            for ($i = 0; $i < 3 && is_string($value); $i++) {
                $value = json_decode($value, true);
            }
            if (!is_array($value)) {
                return [];
            }

            return array_values(array_filter(
                array_map(fn ($item) => is_scalar($item) ? trim((string) $item) : '', $value),
                fn ($item) => $item !== ''
            ));
        };

        return Attribute::make(
            get: fn ($value) => $normalize($value),
            set: fn ($value) => json_encode($normalize($value), JSON_UNESCAPED_UNICODE),
        );
    }
}
