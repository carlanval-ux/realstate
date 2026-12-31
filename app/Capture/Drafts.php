<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Service;
use App\Capture\Models\Text;
use App\Models\PropertyTerms;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Owners\SpanishIds;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * The sale mandate to be read before signing it: the same document that will be signed, with what is known so far, blanks
 * for the rest, «draft» on every page and nowhere to sign. It does not need the owner to be on file, asks nothing of
 * DocuSeal and moves nothing in the funnel.
 */
final class Drafts
{
    /** The stage of the messages it goes out with. */
    public const STAGE = 'borrador';

    public const CHANNELS = ['whatsapp', 'email'];

    private const LINK_DAYS = 60;

    public static function ready(Opportunity $on): bool
    {
        return ! in_array($on->estado, ['detectado', 'clasificado', 'captado', 'perdido', 'descartado', 'baja'], true) && self::template($on) !== null && Service::agreeable($on->team_id)->exists();
    }

    /** The screen a notice opens when an owner is waiting for it; without a contract to send, the one to say it went some other way. */
    public static function action(Opportunity $on): string
    {
        return self::ready($on) ? self::STAGE : 'propuestaEnviada';
    }

    /** The one it would be signed with today. */
    public static function template(Opportunity $on): ?FormTemplate
    {
        return self::templateFor($on->party_id);
    }

    private static function templateFor(int|string|null $party): ?FormTemplate
    {
        $type = $party === null ? null : OwnerProfile::query()->where('party_id', $party)->value('person_type');
        $template = OwnerIntakes::template($type ?? 'fisica', OwnerIntakes::SALE_TEMPLATE_KEY);

        return $template?->source === 'docx' && filled($template->pdf_path) ? $template : null;
    }

    /**
     * What it is made with, to be read and changed on the screen.
     *
     * @param  array<string, mixed>  $data  servicio_id, comision, meses, precio, nombre, party_id and property_id: the last three, those of the opportunity unless they come
     * @return array{0: FormTemplate, 1: array<string, ?string>} the document and what goes in it
     *
     * @throws CaptureException
     */
    public static function document(Opportunity $on, array $data): array
    {
        [, $terms] = Service::agreed($on->team_id, $data);
        $data += ['nombre' => $on->person(), 'party_id' => $on->party_id, 'property_id' => $on->property_id];
        $template = self::templateFor($data['party_id']) ?? throw new CaptureException(__('captacion.encargo.sin_plantilla'));
        if (! Mandates::covers($template, $terms)) {
            throw new CaptureException(__('captacion.encargo.plantilla_antigua'));
        }

        return [$template, self::values($on, $template, $terms, trim((string) $data['nombre']), $data['party_id'], $data['property_id'])];
    }

    /**
     * @param  array<string, mixed>  $data  what document() takes, and contrato: what was changed in its text
     * @param  ?array<string, mixed>  $own  the same, already checked
     *
     * @throws CaptureException
     */
    public static function pdf(Opportunity $on, array $data, ?array &$own = null): string
    {
        try {
            [$template, $values] = self::document($on, $data);
            $own = TemplateEditor::own($template, $data['contrato'] ?? null, auth()->id());

            return DocxPdf::toPdf(DocxPdf::draft(DocxPdf::fill(TemplateEditor::tailored($template, $own), $values, [], []), __('captacion.borrador.aviso', locale: 'es')));
        } catch (SigningFailed $e) {
            report($e);
            throw new CaptureException($e->getMessage());
        }
    }

    /**
     * Its link by WhatsApp and the document by e-mail, now. Sent again it is the same link, which always opens the last one.
     * If the owner was waiting for it, from now on it is followed up.
     *
     * @param  array<string, mixed>  $data  the terms, nombre, contrato, email, canales, cuerpo and clave (whoever asks for it, once)
     * @return array<string, ?string> why it did not go out by each way; null when it did
     *
     * @throws CaptureException
     */
    public static function send(Opportunity $on, array $data, ?int $userId): array
    {
        $pdf = self::pdf($on, $data, $own);
        [, $terms] = Service::agreed($on->team_id, $data);
        $key = $on->borrador['clave'] ?? Str::random(12);
        $path = 'captacion/borradores/'.$on->getKey().'-'.$key.'.pdf';
        $on->forceFill(['borrador' => [...$terms, 'nombre' => $data['nombre'] ?? null, 'texto' => $own, 'clave' => $key, 'path' => $path, 'por' => $userId, 'en' => now()->toIso8601String(), 'enviado' => $on->borrador['enviado'] ?? []], 'propuesta' => null]);   // these are the terms now
        $made = Campaigns::compose($on->campaign, $on, self::STAGE, ['enlace_borrador' => self::link($on)], new Text(['team_id' => $on->team_id, 'etapa' => self::STAGE, 'cuerpo' => (string) $data['cuerpo']]));
        if ($made['falta'] !== []) {
            throw new CaptureException(Event::why('faltan_datos').' '.implode(', ', $made['falta']));
        }
        if (! Storage::disk(config('firma.disk'))->put($path, $pdf)) {
            throw new CaptureException(__('captacion.borrador.no_guardado'));
        }
        $on->save();
        if (filled($data['email'] ?? null)) {
            Funnel::reach($on, null, (string) $data['email']);
        }
        $out = [];
        $gone = false;
        foreach (array_intersect(self::CHANNELS, (array) ($data['canales'] ?? [])) as $channel) {
            try {
                $sent = Sender::manual($on, $made['cuerpo'], $data['clave'].':'.$channel, stage: self::STAGE, channel: $channel);
                $out[$channel] = null;
                if ($sent->estado !== 'simulado') {
                    $gone = true;
                    $on->forceFill(['borrador' => [...$on->borrador, 'enviado' => [...$on->borrador['enviado'], $channel => now()->toIso8601String()]]])->save();
                }
            } catch (CaptureException $e) {
                $out[$channel] = $e->getMessage();
            }
        }
        if ($gone && $on->refresh()->estado === 'negociacion' && ($on->analisis['propuesta_pendiente'] ?? false)) {
            Agenda::proposalSent($on);
        }

        return $out;
    }

    /** What is written with it, unless whoever sends it says something else. */
    public static function message(Opportunity $on): string
    {
        $locale = $on->campaign->idioma ?? 'es';

        return __('captacion.borrador.mensaje', ['hola' => self::hello($on, $locale)], $locale);
    }

    /** «Hola, Lucía.» */
    public static function hello(Opportunity $on, string $locale): string
    {
        $name = trim(Str::before(trim((string) $on->person()), ' '));

        return __('captacion.borrador.'.($name === '' ? 'hola' : 'hola_nombre'), ['nombre' => $name], $locale);
    }

    /** «WhatsApp 30/12/2026 12:30 · Correo 30/12/2026 12:30» */
    public static function status(Opportunity $on, ?string $locale = null): ?string
    {
        if (blank($on->borrador['clave'] ?? null)) {
            return null;
        }

        return collect($on->borrador['enviado'] ?? [])->map(fn (string $at, string $channel): string => __('captacion.borrador.canales.'.$channel, locale: $locale).' '.now()->parse($at)->timezone(Clock::TZ)->format('d/m/Y H:i'))->implode(' · ') ?: __('captacion.borrador.sin_enviar', locale: $locale);
    }

    /** The PDF without a session, for the owner. Short, as every link a client gets: its code is the credential, for some days since it was last sent. */
    public static function link(Opportunity $on): ?string
    {
        return blank($on->borrador['clave'] ?? null) ? null : rtrim((string) config('app.url'), '/').route('captacion.borrador', ['opportunity' => $on->getKey(), 'clave' => $on->borrador['clave']], false);
    }

    public static function opens(Opportunity $on, string $code): bool
    {
        return filled($on->borrador['clave'] ?? null) && hash_equals((string) $on->borrador['clave'], $code) && now()->parse($on->borrador['en'])->addDays(self::LINK_DAYS)->isFuture();
    }

    /** The last one sent, as it was sent. */
    public static function stored(Opportunity $on): ?string
    {
        return blank($on->borrador['path'] ?? null) ? null : Storage::disk(config('firma.disk'))->get($on->borrador['path']);
    }

    /** Their data goes, and so does the document that has it. Whoever calls it saves. */
    public static function forget(Opportunity $on): void
    {
        if (filled($on->borrador['path'] ?? null)) {
            Storage::disk(config('firma.disk'))->delete($on->borrador['path']);
        }
        $on->borrador = null;
    }

    /**
     * The file of the owner and of the home, if there is one; else what the advert says. A required one nobody knows yet is
     * left as a line to be filled in.
     *
     * @param  array<string, mixed>  $terms
     * @return array<string, ?string>
     */
    private static function values(Opportunity $on, FormTemplate $template, array $terms, string $name, int|string|null $party, int|string|null $property): array
    {
        $lead = $on->lead;
        $ctx = Signing::context(Party::query()->where('team_id', $on->team_id)->find($party), Property::query()->where('team_id', $on->team_id)->find($property), null);
        $filed = filled($ctx['propietario']['perfil']['first_name'] ?? null) || filled($ctx['propietario']['perfil']['legal_name'] ?? null);
        $sale = (new PropertyTerms(['sale_mandate' => $terms['exclusiva'] ? 'exclusiva' : 'sin_exclusiva', 'sale_months' => $terms['meses'], 'sale_renewal' => $terms['prorroga'],
            'sale_commission_pct' => $terms['comision'], 'sale_price' => $terms['precio'], 'sale_penalty_pct' => $terms['penalizacion']]))->saleTerms();
        $town = (string) str((string) $on->town())->afterLast('/')->replaceStart('Área de ', '');
        $ctx['inmueble'] = [...$ctx['inmueble'], ...$sale];
        $ctx['contrato'] = [...$sale, 'venta_modalidad' => $terms['servicio'], 'venta_modalidad_alcance' => $terms['alcance']] + array_filter($ctx['contrato'], filled(...)) + array_filter([
            'propietario_nombre' => $filed ? null : (str_contains($name, ' ') ? Str::beforeLast($name, ' ') : $name), 'propietario_apellido1' => $filed || ! str_contains($name, ' ') ? null : Str::afterLast($name, ' '),
            'propietario_telefono' => $on->phone(), 'propietario_email' => $on->email(),
            'inmueble_tipo' => Lang::has('captacion.inmuebles.'.$lead?->tipo, 'es') ? __('captacion.inmuebles.'.$lead?->tipo, locale: 'es') : null,
            'inmueble_municipio' => $town, 'inmueble_cp' => $lead?->cp, 'inmueble_provincia' => SpanishIds::provinceForPostalCode($lead?->cp),
        ], filled(...));
        $ctx['hoy'] = $ctx['contrato']['fecha_firma'] = null;   // it is not signed today
        $values = Signing::prefill($template, $ctx)['values'];
        foreach ((array) $template->fields as $field) {
            if (($field['required'] ?? false) && blank($values[$field['key']] ?? null)) {
                $values[$field['key']] = Signing::BLANK;
            }
        }

        return $values;
    }
}
