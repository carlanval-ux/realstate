<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Filament\Resources\ValuationRequestResource;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Notice to the person in charge of valuations («Responsable de valoraciones» in the settings; else the team owner) for
 * every request the website sends, once (team_notified_at): an e-mail and a panel notice with a link to the request.
 * When it could not be valued (revision / error) the e-mail says why, what the client was told, and carries the
 * internal PDF with everything the client gave (ValuationDossier), to prepare the valuation by hand and call the seller.
 * With an estimate it also carries the client's report.
 */
final class ValuationTeamNotice
{
    public static function responsible(int|string $teamId): ?User
    {
        $id = ValuationSetting::current()->responsible_user_id ?? Team::query()->whereKey($teamId)->value('user_id');

        return $id === null ? null : User::query()->find($id);
    }

    /** Once per request (the first time it is processed); $force sends it again (panel action). */
    public static function notify(ValuationRequest $request, bool $force = false): bool
    {
        $run = $request->currentRun;
        $user = self::responsible($request->team_id);
        if ($run === null || $user === null || $request->anonymized_at !== null || ($request->team_notified_at !== null && ! $force)) {
            return false;
        }

        $failed = $run->status !== 'estimada';
        $place = mb_convert_case((string) ($request->catastro['municipio'] ?? $request->property['municipio'] ?? ''), MB_CASE_TITLE);
        $name = (string) ($request->contact['nombre'] ?? '');
        $limited = ! $failed && ! empty($run->result['fiabilidad_limitada']);   // sent as a «first orientation» (scarce data)
        $price = number_format((float) ($run->result['precio_central'] ?? 0), 0, ',', '.').' €';
        $title = match (true) {
            $failed => "Valoración sin estimar {$request->reference} · {$place}: hay que prepararla y llamar a {$name}",
            $limited => "Valoración poco fiable {$request->reference} · {$place} · {$price}: llamar a {$name} para afinarla",
            default => "Nueva valoración {$request->reference} · {$place} · {$price}",
        };
        $url = rescue(fn () => ValuationRequestResource::getUrl('index', panel: 'admin', tenant: Team::query()->find($request->team_id)), url('/admin'), report: false);

        $sent = collect(ValuationRequestResource::sentMessages($request))->map(fn (array $m): string => '- '.$m['canal'].' a '.$m['a'].' ('.$m['fecha'].', '.$m['estado'].')'
            .($m['asunto'] !== '' ? ': «'.$m['asunto'].'»' : ''))->implode("\n");
        $body = implode("\n\n", array_filter([
            match (true) {
                $failed => 'La herramienta no ha podido valorar esta solicitud. Hay que preparar la valoración a mano (botón «Valorar a mano» en la ficha), enviarla y contactar con el cliente para captar el inmueble. Si faltan datos de precios de la zona, consulta a mano el precio medio de compraventa del municipio en el Portal Estadístico del Notariado (penotariado.com) y anótalo como fuente en «Método».',
                $limited => 'Se le ha enviado al cliente la estimación como «primera orientación» (su localidad tiene pocos datos) y se le ofrece una valoración precisa sin compromiso. Conviene llamarle para afinarla (si hace falta, «Valorar a mano» en la ficha) y captar el inmueble.',
                default => 'Ha llegado una solicitud de valoración nueva y se le ha enviado la estimación al cliente.',
            },
            ValuationDossier::confirmed($request) ? null : 'IMPORTANTE · '.ValuationDossier::SIN_CATASTRO.'.',
            'Cliente: '.implode(' · ', array_filter([$name, $request->contact['telefono'] ?? null, $request->contact['email'] ?? null, $request->contact['franja'] ?? null])),
            'Idioma del cliente: '.ClientLanguage::teamName(ClientLanguage::of($request)).' (el informe, el correo y el WhatsApp le llegan en este idioma'
                .(ClientLanguage::of($request) === 'es' ? ').' : '; si se valora a mano, escribe el resumen en este idioma).'),
            'Inmueble: '.$request->address().(filled($request->property['municipio_ine'] ?? null) ? ' · '.$request->property['municipio'].' (INE '.$request->property['municipio_ine'].')' : '')
                .(filled($request->property['municipio_escrito'] ?? null) ? ' · el cliente escribió «'.$request->property['municipio_escrito'].'»' : ''),
            $failed ? 'Motivo (interno): '.($run->message ?: $request->last_error ?: '—') : null,
            $sent !== '' ? "Lo que se le ha enviado al cliente:\n".$sent : 'Al cliente todavía no se le ha enviado nada.',
            'Ficha en el panel: '.$url,
            'Adjunta: ficha interna con todos los datos que dio el cliente (documento interno, no reenviar)'.($failed ? '.' : ' y el informe que recibió.'),
        ]));

        $dossier = ValuationDossier::pdf($request);
        $report = ! $failed && $run->pdf_path !== null ? Storage::disk(ValuationEngine::DISK)->get($run->pdf_path) : null;
        $pdfs = ['ficha-'.$request->reference.'.pdf' => $dossier] + ($report !== null ? ['informe-'.$request->reference.'.pdf' => $report] : []);
        $mailed = rescue(function () use ($user, $title, $body, $pdfs, $request): bool {
            Mail::to((string) $user->email)->send(new ValuationTeamNoticeMail($request, $title, $body, $pdfs));

            return true;
        }, false, report: true);
        $panelText = ($failed ? 'No se ha podido valorar: prepárala a mano y contacta con el cliente.' : ($limited ? 'Enviada como primera orientación: llama al cliente para afinarla.' : 'Estimación enviada al cliente.'))
            .(ValuationDossier::confirmed($request) ? '' : ' '.ValuationDossier::SIN_CATASTRO.'.');
        rescue(fn () => Notification::make()->title($title)->body($panelText)
            ->icon('heroicon-o-calculator')->{$failed || $limited ? 'warning' : 'success'}()
            ->actions([Action::make('abrir')->label('Abrir la ficha')->url($url)])->sendToDatabase($user), report: true);

        $request->forceFill(['team_notified_at' => now()])->saveQuietly();

        return $mailed;
    }
}
