<?php

declare(strict_types=1);

namespace App\Console\Commands\Intelligence;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Registradores open data (opendata.registradores.org, ODbL 1.0), #220: residential sales per province and quarter
 * since 2007 (€/m² and number of sales), as provincial context. The file is named after its last quarter, so the latest
 * names are tried in turn. The portal refuses some automated downloads: then the source is left «caída» (data kept)
 * and the CSV, downloaded by hand from the portal, is loaded with --fichero. Never worked around.
 */
final class ImportRegistradores extends OfficialImport
{
    public const BASE = 'https://opendata.registradores.org/data-integration/compraventas-residencial-trimestres-provincias-es/';

    protected $signature = 'clarto:inteligencia-registradores {--fichero= : CSV descargado a mano del portal de datos abiertos de Registradores}';

    protected $description = 'Importa de los datos abiertos de Registradores las compraventas de vivienda por provincia y trimestre';

    protected function sourceKey(): string
    {
        return 'registradores';
    }

    protected function import(): string
    {
        $file = (string) $this->option('fichero');
        if ($file !== '') {
            $csv = is_file($file) ? (string) file_get_contents($file) : throw new RuntimeException("No existe el fichero {$file}.");
        } else {
            $csv = $this->download();
        }
        $rows = $this->rows($csv);
        $this->store($rows, CarbonImmutable::today());

        return sprintf('Registradores: compraventas de %d provincias hasta %s; %s.', count(array_unique(array_column($rows, 2))), max(array_column($rows, 3)), $this->countsText());
    }

    private function download(): string
    {
        $errors = [];
        $quarter = CarbonImmutable::today()->firstOfQuarter();
        for ($i = 1; $i <= 4; $i++) {
            $q = $quarter->subQuarters($i);
            $url = self::BASE.'RP_ComprvResid_2007-'.$q->quarter.'t'.$q->year.'.csv';
            try {
                return $this->fetch($url);
            } catch (RuntimeException $e) {
                $errors[] = $e->getMessage();
            }
        }

        throw new RuntimeException(implode(' ', array_unique($errors)).' Descarga el CSV de compraventas por provincias desde opendata.registradores.org con el navegador y cárgalo con «php artisan clarto:inteligencia-registradores --fichero=ruta.csv».');
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: float, 5: string, 6: int|null, 7: string}>
     */
    private function rows(string $csv): array
    {
        $lines = preg_split('/\r?\n/', trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $csv))) ?: [];
        $head = array_map(fn (string $h): string => strtolower(trim($h)), str_getcsv((string) array_shift($lines), ';', '"', ''));
        if (($missing = array_diff(['geo', 'cod-prv', 'ano', 'trim', 'viv-pm2', 'viv-num'], $head)) !== []) {
            throw new RuntimeException('CSV de Registradores sin las columnas '.implode(', ', $missing).' (formato cambiado).');
        }
        $out = [];
        foreach ($lines as $line) {
            $cells = str_getcsv($line, ';', '"', '');
            if (count($cells) < count($head)) {
                continue;
            }
            $r = array_combine($head, array_slice($cells, 0, count($head)));
            $value = str_replace(',', '.', (string) $r['viv-pm2']);
            if (strcasecmp(trim((string) $r['geo']), 'Provincia') !== 0 || ! is_numeric($r['cod-prv']) || ! is_numeric($value) || ! preg_match('/^\d{4}$/', trim((string) $r['ano'])) || ! preg_match('/^[1-4]$/', trim((string) $r['trim']))) {
                continue;
            }
            $out[] = ['precio_compraventa', 'provincia', str_pad(trim((string) $r['cod-prv']), 2, '0', STR_PAD_LEFT), trim((string) $r['ano']).'-Q'.trim((string) $r['trim']),
                (float) $value, '€/m²', is_numeric($r['viv-num']) ? (int) $r['viv-num'] : null, 'Registradores, compraventas de vivienda inscritas por provincia y trimestre (datos abiertos, ODbL 1.0).'];
        }
        if (count(array_unique(array_column($out, 2))) < 50) {
            throw new RuntimeException('CSV de Registradores con '.count(array_unique(array_column($out, 2))).' provincias; se esperaban 50 (formato cambiado).');
        }

        return $out;
    }
}
