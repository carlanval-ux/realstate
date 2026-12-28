<?php

declare(strict_types=1);

namespace App\Transfers;

use App\Models\User;
use App\Signing\FormTemplate;
use App\Transfers\Fees\TariffRules;
use App\Transfers\Models\Tariff;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Throwable;
use ZipArchive;

/**
 * The company's fee schedule and Word templates from a file it keeps to itself, so that none of it is ever in the code.
 * Everything comes in as a draft: a person reads and approves it. All of it or, if anything is wrong, nothing.
 */
final class PrivateSetup
{
    /** Bytes. The templates travel inside in base64. */
    private const MAX_FILE = 12 * 1024 * 1024;

    private const MAX_DOCX = 2 * 1024 * 1024;

    private const MAX_UNPACKED = 30 * 1024 * 1024;

    private const ROLES = [
        ['key' => 'cliente', 'label' => 'Cliente', 'docuseal_role' => 'CLIENTE', 'from' => 'other', 'optional' => false],
        ['key' => 'clarto', 'label' => 'CLARTO', 'docuseal_role' => 'CLARTO', 'from' => 'staff', 'optional' => false],
    ];

    /**
     * @return array{tarifa: ?int, plantillas: int} the new draft of the fee schedule (null: the same one was already there) and how many templates were added
     *
     * @throws TransferException
     */
    public static function load(int $teamId, string $json, User $by): array
    {
        if (strlen($json) > self::MAX_FILE) {
            throw self::invalid(__('traspasos_documentos.carga.grande'));
        }
        $data = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', $json), true, 32);
        if (! is_array($data) || (blank($data['tarifa'] ?? null) && blank($data['plantillas'] ?? null))) {
            throw self::invalid(__('traspasos_documentos.carga.vacio'));
        }
        $validator = Validator::make($data, [
            'tarifa' => ['nullable', 'array'],
            'vigente_desde' => ['nullable', 'date_format:Y-m-d'],
            'plantillas' => ['nullable', 'array', 'list', 'max:20'],
            'plantillas.*' => ['array'],
            'plantillas.*.clave' => ['required', 'string', 'max:80', 'regex:/^'.Documents::PREFIX.'[a-z0-9]+(-[a-z0-9]+)*$/D', 'distinct'],
            'plantillas.*.nombre' => ['required', 'string', 'max:255'],
            'plantillas.*.docx' => ['required', 'string'],
            'plantillas.*.fields' => ['nullable', 'array', 'list', 'max:200'],
            'plantillas.*.fields.*' => ['array'],
            'plantillas.*.fields.*.key' => ['required', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_]+$/D'],
            'plantillas.*.fields.*.label' => ['required', 'string', 'max:160'],
            'plantillas.*.fields.*.required' => ['nullable', 'boolean'],
        ]);
        if ($validator->fails()) {
            throw self::invalid($validator->errors()->first());
        }
        $values = $data['tarifa'] ?? null;
        if (filled($values) && ($problems = TariffRules::problems($values)) !== []) {
            throw self::invalid(implode(' ', $problems));
        }
        $documents = array_map(fn (array $row): array => [...$row, 'bytes' => self::word($row)], $data['plantillas'] ?? []);

        $written = [];
        try {
            return DB::transaction(function () use ($teamId, $values, $data, $by, $documents, &$written): array {
                $tariff = filled($values) ? self::tariff($teamId, $values, $data['vigente_desde'] ?? null, $by) : null;
                foreach ($documents as $row) {
                    self::template($row, $written);
                }

                return ['tarifa' => $tariff, 'plantillas' => count($written)];
            });
        } catch (Throwable $e) {
            Storage::disk(config('firma.disk'))->delete($written);

            throw $e;
        }
    }

    /** @param array<string, mixed> $values */
    private static function tariff(int $teamId, array $values, ?string $from, User $by): ?int
    {
        $versions = Tariff::query()->where('team_id', $teamId)->where('estado', '!=', 'retirada')->orderByDesc('version')->lockForUpdate()->get();
        // Loose on purpose: the database may give the keys back in another order, and "100" and "100.00" are the same amount.
        if ($versions->contains(fn (Tariff $one): bool => $one->valores == $values)) {
            return null;
        }
        $tariff = Tariff::query()->create(['team_id' => $teamId, 'valores' => $values, 'vigente_desde' => $from,
            'anterior_id' => $versions->first()?->getKey(), 'creado_por' => $by->getKey()]);

        return (int) $tariff->getKey();
    }

    /**
     * Unless that same document was already there.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $written  the files left on the disk, which no transaction takes back
     */
    private static function template(array $row, array &$written): void
    {
        $versions = FormTemplate::query()->where('key', $row['clave']);
        if ((clone $versions)->where('status', '!=', 'retirado')->where('pdf_sha256', hash('sha256', $row['bytes']))->exists()) {
            return;
        }
        $version = (int) $versions->max('version') + 1;
        $path = 'firma/plantillas/'.$row['clave'].'-v'.$version.'.docx';
        if (! Storage::disk(config('firma.disk'))->put($path, $row['bytes'])) {
            throw self::invalid(__('traspasos_documentos.carga.sin_guardar', ['nombre' => $row['nombre']]));
        }
        $written[] = $path;
        (new FormTemplate())->forceFill([
            'key' => $row['clave'], 'version' => $version, 'name' => $row['nombre'], 'status' => 'borrador', 'signature_level' => 'simple',
            'source' => 'docx', 'pdf_path' => $path, 'roles' => self::ROLES,
            'fields' => array_map(fn (array $field): array => ['key' => $field['key'], 'label' => $field['label'], 'source' => '', 'required' => (bool) ($field['required'] ?? false), 'role' => 'cliente'], $row['fields'] ?? []),
        ])->save();
    }

    /**
     * A Word document and nothing else: no macros, no embedded objects, nothing fetched from outside when it is converted.
     *
     * @param  array<string, mixed>  $row
     */
    private static function word(array $row): string
    {
        $refuse = fn (): TransferException => new TransferException('word_invalido', ['nombre' => $row['nombre']]);
        $bytes = base64_decode($row['docx'], true);
        if ($bytes === false || ! str_starts_with($bytes, "PK\x03\x04") || strlen($bytes) > self::MAX_DOCX) {
            throw $refuse();
        }
        $tmp = (string) tempnam(sys_get_temp_dir(), 'traspaso-docx-');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive();
        try {
            if ($zip->open($tmp, ZipArchive::RDONLY) !== true) {
                throw $refuse();
            }
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $size += $entry['size'] ?? 0;
                if ($entry === false || $size > self::MAX_UNPACKED || preg_match('#vba|macro|activeX|embeddings|oleObject|\.bin$|(^|/)\.\.(/|$)#i', $entry['name']) === 1) {
                    throw $refuse();
                }
            }
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('/\.(xml|rels)$/i', $name) === 1 && ! self::safe((string) $zip->getFromIndex($i))) {
                    throw $refuse();
                }
            }
            if ($zip->locateName('word/document.xml') === false || $zip->locateName('[Content_Types].xml') === false) {
                throw $refuse();
            }
        } finally {
            if ($zip->filename !== '') {
                $zip->close();
            }
            @unlink($tmp);
        }

        return $bytes;
    }

    /** Well formed, in UTF-8, without a DTD, not of a macro document and with no relation outside but a link to click. */
    private static function safe(string $xml): bool
    {
        $dom = new DOMDocument();
        if (str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, 'macroEnabled') !== false || ! rescue(fn (): bool => $dom->loadXML($xml, LIBXML_NONET), false, false)) {
            return false;
        }

        return array_all(iterator_to_array($dom->getElementsByTagNameNS('*', 'Relationship'), false),
            fn (DOMElement $relation): bool => strcasecmp(trim($relation->getAttribute('TargetMode')), 'External') !== 0 || str_ends_with($relation->getAttribute('Type'), '/hyperlink'));
    }

    private static function invalid(mixed $detail): TransferException
    {
        return new TransferException('archivo_invalido', ['detalle' => (string) $detail]);
    }
}
