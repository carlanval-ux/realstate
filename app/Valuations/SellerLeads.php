<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Acquisition\GhlClient;
use App\Acquisition\GhlError;
use App\Communications\Communications;
use App\Models\User;
use App\Modules\ClartoModules;
use App\WeeklyReport\WeeklySettings;
use Liberu\Foundation\Organizations\Models\Team;
use RuntimeException;
use Throwable;

/**
 * «¿Quieres vender tu casa en menos de 30 días?» (website, between listings). Every step is idempotent, so the job can
 * run again:
 * 1. GHL: the contact (the location as its city) and an opportunity in the owners' acquisition pipeline, first stage
 *    (the same one as the free valuation; a person who already has one there gets a note instead), then the tags
 *    «vendedor», «origen-web-vender-30-dias». «vendedor» is removed first so it is added anew for a returning seller:
 *    the GHL workflow «CLARTO · Captación · WF-14 Vender en 30 días: acuse y aviso» fires on it and sends the person
 *    the WhatsApp «hemos recibido tu mensaje…» and the team the notice.
 * 2. Only when GHL could not take it (not configured or failing) the panel sends both itself — the person by WhatsApp
 *    (e-mail when WhatsApp cannot be sent), the acquisition owner (TARMIO_RESPONSABLE_CAPTACION, else the company
 *    owner) by WhatsApp and e-mail with all the data — so nothing is lost.
 */
final class SellerLeads
{
    public const TAGS = ['vendedor', 'origen-web-vender-30-dias'];

    public const SOURCE = 'Web clarto.es · Vender en 30 días';

    public static function process(SellerLead $lead): void
    {
        self::toGhl($lead);
        if ($lead->ghl_status === 'sincronizada') {
            return;
        }
        $acknowledged = self::acknowledge($lead);
        self::tellTeam($lead->refresh(), $acknowledged);
    }

    private static function toGhl(SellerLead $lead): void
    {
        if (! GhlValuationSync::configured()) {
            $lead->forceFill(['ghl_status' => 'sin_configurar'])->save();

            return;
        }
        if ($lead->ghl_status === 'sincronizada') {
            return;
        }
        $ghl = new GhlClient;
        try {
            if (blank($lead->ghl_contact_id)) {
                $parts = preg_split('/\s+/', trim($lead->name)) ?: [];
                $answer = $ghl->call('POST', '/contacts/upsert', array_filter([
                    'locationId' => config('ghl.location_id'), 'firstName' => array_shift($parts) ?: null, 'lastName' => implode(' ', $parts) ?: null,
                    'name' => $lead->name, 'email' => $lead->email, 'phone' => $lead->phone, 'city' => $lead->location, 'source' => self::SOURCE,
                ], fn ($v): bool => $v !== null && $v !== ''));
                $lead->forceFill(['ghl_contact_id' => (string) ($answer['contact']['id'] ?? '') ?: throw new RuntimeException('GHL no ha devuelto el contacto')])->save();
            }
            if (blank($lead->ghl_opportunity_id)) {
                try {
                    $created = $ghl->call('POST', '/opportunities/', array_filter([
                        'locationId' => config('ghl.location_id'), 'pipelineId' => config('ghl.pipeline_id'), 'pipelineStageId' => config('valoraciones.ghl.stage_id'),
                        'contactId' => $lead->ghl_contact_id, 'status' => 'open', 'source' => self::SOURCE, 'name' => "Vender en 30 días · {$lead->name} · {$lead->location}",
                        'assignedTo' => self::advisor(),
                    ], fn ($v): bool => $v !== null));
                    $opportunity = (string) ($created['opportunity']['id'] ?? '');
                } catch (GhlError $e) {   // the person already has an opportunity in this pipeline (OPPORTUNITY_NO_DUPLICATE)
                    $opportunity = (string) ($e->response->json('meta.existingId') ?? $e->response->json('existingId') ?? '');
                    if ($e->response->status() !== 400 || $opportunity === '') {
                        throw $e;
                    }
                }
                $lead->forceFill(['ghl_opportunity_id' => $opportunity ?: throw new RuntimeException('GHL no ha devuelto la oportunidad')])->save();
                $ghl->note((string) $lead->ghl_contact_id, "{$lead->reference} · Web «Vende tu casa en menos de 30 días»: quiere vender su inmueble en {$lead->location}. Teléfono {$lead->phone}, correo {$lead->email}.");
            }
            $ghl->removeTags((string) $lead->ghl_contact_id, [self::TAGS[0]]);
            $ghl->addTags((string) $lead->ghl_contact_id, self::TAGS);
            $lead->forceFill(['ghl_status' => 'sincronizada', 'ghl_error' => null])->save();
        } catch (Throwable $e) {
            report($e);
            $lead->forceFill(['ghl_status' => 'error', 'ghl_error' => mb_strimwidth($e->getMessage(), 0, 300, '…')])->save();
        }
    }

    /** Same advisors as the valuations (GHL_ASESORES), in turn. */
    private static function advisor(): ?string
    {
        $ids = GhlValuationSync::advisors();

        return $ids === [] ? null : $ids[SellerLead::query()->whereNotNull('ghl_opportunity_id')->count() % count($ids)];
    }

    /** True when the person got the WhatsApp. */
    private static function acknowledge(SellerLead $lead): bool
    {
        $body = __('clarto.vendedores.acuse', ['nombre' => strtok(trim($lead->name), ' ') ?: $lead->name], 'es');
        $o = ['source' => 'web_vendedores', 'related' => $lead];
        if (ClartoModules::refusal(ClartoModules::WHATSAPP) === null) {
            $sent = rescue(fn () => Communications::send($lead->team_id, null, 'whatsapp', $lead->phone, $body, $o + ['key' => "vendedor:{$lead->getKey()}:acuse:whatsapp"]), null);
            if ($sent?->status === 'enviado') {
                return true;
            }
        }
        rescue(fn () => Communications::send($lead->team_id, null, 'email', $lead->email, $body,
            $o + ['key' => "vendedor:{$lead->getKey()}:acuse:email", 'subject' => __('clarto.vendedores.acuse_asunto', [], 'es')]));

        return false;
    }

    private static function tellTeam(SellerLead $lead, bool $acknowledged): void
    {
        $email = config('tarmio.responsable_captacion');
        $user = (filled($email) ? User::query()->where('email', $email)->first() : null) ?? User::query()->find(Team::query()->find($lead->team_id)?->user_id);
        if ($user === null) {
            return;
        }
        $body = implode("\n", [
            __('clarto.vendedores.aviso', ['ref' => $lead->reference], 'es'), '',
            __('clarto.vendedores.datos', ['nombre' => $lead->name, 'telefono' => $lead->phone, 'email' => $lead->email, 'ubicacion' => $lead->location], 'es'), '',
            __('clarto.vendedores.ghl.'.($lead->ghl_status === 'sincronizada' ? 'ok' : 'no'), [], 'es'),
            __('clarto.vendedores.'.($acknowledged ? 'avisado_whatsapp' : 'avisado_correo'), [], 'es'),
        ]);
        $o = ['source' => 'web_vendedores', 'related' => $lead, 'subject' => __('clarto.vendedores.aviso_asunto', ['ref' => $lead->reference, 'nombre' => $lead->name], 'es')];
        $whatsapp = WeeklySettings::forTeam($lead->team_id)->partner((int) $user->getKey())['whatsapp'] ?? null;
        if (filled($whatsapp) && ClartoModules::refusal(ClartoModules::WHATSAPP) === null) {
            rescue(fn () => Communications::send($lead->team_id, null, 'whatsapp', (string) $whatsapp, $body, $o + ['key' => "vendedor:{$lead->getKey()}:equipo:whatsapp"]));
        }
        if (filled($user->email)) {
            rescue(fn () => Communications::send($lead->team_id, null, 'email', (string) $user->email, $body, $o + ['key' => "vendedor:{$lead->getKey()}:equipo:email"]));
        }
    }
}
