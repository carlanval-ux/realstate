<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Collaborator;
use App\Collaborators\Import\CollaboratorImport;
use App\Owners\OwnerProfile;
use App\SearchRequests\SearchRequest;
use App\Support\Places;
use App\Valuations\Municipalities;
use Illuminate\Console\Command;
use Liberu\RealEstate\Properties\Models\City;

/**
 * Read only: the municipalities saved before the INE's standard form (App\Support\Places) and what each would become.
 * Changes nothing; whatever it lists is fixed by hand in the panel (or resolves itself the next time it is saved).
 */
final class ReviewMunicipalities extends Command
{
    protected $signature = 'clarto:municipios-revisar';

    protected $description = 'Lista los municipios guardados que no están en formato INE y la sugerencia de cada uno (solo lectura)';

    public function handle(): int
    {
        $suggest = function (?string $town, ?string $postcode = null, ?string $province = null): string {
            [$official, $error] = Places::official($town, null, $postcode, $province);

            return $official !== null ? $official['nombre'].' ('.$official['ine'].')' : '— '.($error ?? 'no se pudo comprobar');
        };
        $total = 0;
        $section = function (string $title, array $headers, array $rows) use (&$total): void {
            $this->newLine();
            $this->info($title.': '.count($rows));
            if ($rows !== []) {
                $this->table($headers, $rows);
            }
            $total += count($rows);
        };

        $section('Ciudades del panel sin código INE', ['id', 'ciudad', 'región', 'sugerencia'],
            City::query()->whereNull('ine_code')->with('region')->orderBy('id')->get()
                ->map(fn (City $c): array => [$c->id, $c->name, $c->region?->name, $suggest($c->name, null, $c->region?->name)])->all());

        $owners = [];
        foreach (OwnerProfile::query()->orderBy('id')->get() as $p) {
            foreach (['fiscal', 'registered', 'postal'] as $prefix) {
                if (filled($p->{$prefix.'_city'}) && blank($p->{$prefix.'_city_ine'}) && in_array(strtoupper((string) $p->{$prefix.'_country'}), ['', 'ES'], true)) {
                    $owners[] = [$p->party_id, $prefix, $p->{$prefix.'_city'}, $p->{$prefix.'_postal_code'}, $suggest($p->{$prefix.'_city'}, $p->{$prefix.'_postal_code'})];
                }
            }
        }
        $section('Propietarios con municipio sin código INE', ['contacto', 'domicilio', 'municipio', 'CP', 'sugerencia'], $owners);

        $section('Solicitudes de búsqueda con municipio sin código INE', ['id', 'municipio', 'sugerencia'],
            SearchRequest::query()->whereNotNull('municipality')->where('municipality', '!=', '')->whereNull('municipality_ine')->orderBy('id')->get()
                ->map(fn (SearchRequest $r): array => [$r->id, $r->municipality, $suggest($r->municipality)])->all());

        $section('Colaboradores con el domicilio en una sola línea (sin separar)', ['id', 'colaborador', 'domicilio'],
            Collaborator::query()->whereNotNull('address')->where('address', '!=', '')->whereNull('address_street')->orderBy('id')->get()
                ->map(fn (Collaborator $c): array => [$c->id, $c->name, $c->address])->all());

        $scopes = [];
        $official = array_flip(Municipalities::ine());
        foreach (CollaboratorImport::query()->orderBy('id')->get() as $import) {
            foreach ((array) ($import->scope['municipios'] ?? []) as $town) {
                if (is_string($town) && ! isset($official[$town])) {
                    $scopes[] = [$import->id, $import->collaborator_id, $town, $suggest($town, null, ($import->scope['provincias'][0] ?? null) ?: null)];
                }
            }
        }
        $section('Ámbitos de importación con municipios fuera de la lista INE', ['importación', 'colaborador', 'municipio', 'sugerencia'], $scopes);

        $this->newLine();
        $this->line("Total: {$total}. No se ha cambiado nada.");

        return self::SUCCESS;
    }
}
