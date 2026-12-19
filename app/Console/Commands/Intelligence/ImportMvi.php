<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use App\Intelligence\Data\Providers\MviImport;
use App\Intelligence\IntelligenceAccess;
use App\Modules\ClartoModules;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * «Inteligencia inmobiliaria» (#219): imports the Excel or XML a person of the team exported from a manual consultation
 * of the MVI of the Registradores, as registry witnesses of closed sales for that team. Running it again with the same
 * file imports nothing new. The panel's «Importar MVI» action (block 4) calls MviImport::import() the same way.
 */
final class ImportMvi extends Command
{
    protected $signature = 'clarto:inteligencia-mvi-importar
        {fichero : Excel (.xls, .xlsx), CSV o XML exportado por el MVI}
        {--team= : Empresa (id) que hizo la consulta}
        {--usuario= : Persona (id) que hizo la consulta}
        {--consulta= : Fecha de la consulta, AAAA-MM-DD (por defecto, hoy)}
        {--municipio= : Código INE para las filas que no traen municipio}';

    protected $description = 'Importa el fichero de una consulta manual del MVI de Registradores como testigos de cierre';

    public function handle(): int
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        $file = (string) $this->argument('fichero');
        $team = $this->option('team');
        if (! is_numeric($team) || ! DB::table('teams')->where('id', $team)->exists()) {
            $this->error('Indica la empresa con --team=<id>.');

            return self::INVALID;
        }
        if (! is_file($file) || ! is_readable($file)) {
            $this->error("No encuentro el fichero «{$file}».");

            return self::INVALID;
        }
        $municipio = $this->option('municipio');
        if ($municipio !== null && ! preg_match('/^\d{5}$/', (string) $municipio)) {
            $this->error('--municipio debe ser un código INE de 5 cifras.');

            return self::INVALID;
        }

        try {
            $consulta = CarbonImmutable::parse((string) ($this->option('consulta') ?? 'today'));
            $summary = MviImport::import((string) file_get_contents($file), basename($file), (int) $team,
                is_numeric($this->option('usuario')) ? (int) $this->option('usuario') : null, $consulta, $municipio);
        } catch (RuntimeException|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf('MVI: %d testigos importados, %d repetidos, %d filas rechazadas.', $summary['importadas'], $summary['repetidas'], $summary['rechazadas']));
        foreach (array_slice($summary['rechazos'], 0, 20) as $r) {
            $this->line("  fila {$r['fila']}: {$r['motivo']}");
        }

        return self::SUCCESS;
    }
}
