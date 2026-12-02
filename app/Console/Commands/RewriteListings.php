<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Ai\PropertyTextWriter;
use App\Collaborators\Import\AutoPublish;
use App\Collaborators\Import\ImportedProperty;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Writes again, under the current rules of the writer (PropertyTextWriter::RULES), the public texts of imported
 * listings that the writer published itself and nobody edited since. Once per listing and rules version; a person's
 * text is never touched. Stops when the AI quota runs out: run it again later and it carries on.
 */
final class RewriteListings extends Command
{
    protected $signature = 'clarto:reescribir-anuncios {--colaborador= : Only this collaborator import} {--dry-run : List what would be rewritten}';

    protected $description = 'Rewrite the AI texts of imported listings under the current writing rules';

    private const DONE = 'clarto:anuncio-reescrito:';

    public function handle(): int
    {
        $done = 0;
        $ids = ImportedProperty::query()->whereNotNull('property_id')
            ->when($this->option('colaborador'), fn ($q, $c) => $q->where('collaborator_id', (int) $c))->orderBy('property_id')->pluck('property_id');
        foreach ($ids as $id) {
            $property = Property::query()->find($id);
            if ($property === null || Cache::get(self::DONE.$id) === PropertyTextWriter::RULES || ! AutoPublish::writerOwnsTexts($property)) {
                continue;
            }
            if ($this->option('dry-run')) {
                $this->line($property->reference());
                $done++;

                continue;
            }
            if (AutoPublish::rewrite($property, 'textos_reescritos')) {
                Cache::put(self::DONE.$id, PropertyTextWriter::RULES, now()->addYear());
                $this->line($property->reference().': '.$property->title);
                $done++;
            } elseif (Cache::has(AutoPublish::AI_PAUSED)) {
                $this->warn('Sin cupo de IA: vuelve a lanzarlo más tarde y seguirá donde lo dejó.');
                break;
            } else {
                $this->warn($property->reference().': no se ha podido reescribir.');
            }
        }
        $this->info(($this->option('dry-run') ? 'Por reescribir: ' : 'Reescritos: ').$done);

        return self::SUCCESS;
    }
}
