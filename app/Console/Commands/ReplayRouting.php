<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Services\RoutingRuleService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class ReplayRouting extends Command
{
    protected $signature = 'routing:replay
        {--document=* : Id(s) de document à rejouer}
        {--title= : Filtre sur le titre (contient)}
        {--template= : Id du modèle à appliquer quand le document n\'en porte pas (anciens documents)}
        {--dry-run : Affiche la règle retenue sans rien créer}';

    protected $description = 'Rejoue les règles de routage sur des documents déjà signés (anciens documents sans partage)';

    public function handle(RoutingRuleService $service): int
    {
        $query = Document::query()->where('status', 'signed');
        if (Schema::hasColumn('documents', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }
        if ($ids = array_filter((array) $this->option('document'))) {
            $query->whereIn('id', $ids);
        }
        if ($title = trim((string) $this->option('title'))) {
            $query->where('title', 'like', '%' . $title . '%');
        }

        $forced = trim((string) $this->option('template')) ?: null;
        $dry = (bool) $this->option('dry-run');
        $total = 0;

        foreach ($query->orderBy('created_at')->get() as $document) {
            $result = $service->replay($document, $forced, $dry);

            if (!$result['template_id']) {
                $this->line("- {$document->title} : aucun modèle (utilisez --template=ID)");
                continue;
            }
            if (!$result['rule']) {
                $this->line("- {$document->title} : aucune règle applicable");
                continue;
            }

            $label = $service->targetLabel($result['rule']);
            $this->info(($dry ? '[simulation] ' : '') . "- {$document->title} → {$label} : {$result['created']} partage(s) créé(s)");
            $total += $result['created'];

            // Mémorise le modèle pour que le document soit rattaché à l'avenir.
            if (!$dry && $forced && !$document->source_template_id && Schema::hasColumn('documents', 'source_template_id')) {
                Document::withoutEvents(fn () => $document->forceFill(['source_template_id' => $forced])->save());
            }
        }

        $this->info("Terminé : {$total} partage(s) créé(s).");

        return self::SUCCESS;
    }
}
