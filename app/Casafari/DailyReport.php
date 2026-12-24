<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Casafari\Models\Area;
use App\Casafari\Models\Daily;
use App\Casafari\Models\Lead;
use App\Filament\Intelligence\StudyReport;
use App\Intelligence\Documents\Canvas;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Owners\Responsible;
use App\Valuations\BrandPdf;
use App\Valuations\ReportChrome;
use App\Valuations\ReportData;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What the morning's searches brought, for whoever is chosen in «Zonas»: e-mail, WhatsApp with the link of the PDF, panel
 * notice and a task on the dashboard.
 *
 * Owners' names and phones never leave the panel: the e-mail and the WhatsApp carry none, and the PDF is drawn when
 * someone with a session opens it. So whoever objects or expires is no longer in it either.
 */
final class DailyReport
{
    /** Adverts listed in the e-mail; the PDF has them all. */
    private const IN_EMAIL = 30;

    /** @param list<array{0: string, 1: string}> $zones each place searched today and what came of it */
    public static function make(int|string $teamId, array $zones): ?Daily
    {
        $users = self::recipients($teamId);
        $caller = $users->count() === 1 ? (int) $users->first()->getKey() : null;   // with several, whoever calls takes it
        $daily = DB::transaction(function () use ($teamId, $zones, $caller): ?Daily {
            $new = Lead::query()->where('team_id', $teamId)->where('estado', 'nuevo')->whereNull('daily_id')->whereNull('duplicado_de')->pluck('id');
            if ($new->isEmpty()) {
                return null;
            }
            $daily = Daily::query()->create(['team_id' => $teamId, 'nuevos' => $new->count(), 'zonas' => $zones]);
            foreach ($new->chunk(500) as $ids) {
                Lead::query()->whereIn('id', $ids)->update(['daily_id' => $daily->getKey(), 'asignado_id' => DB::raw('coalesce(asignado_id, '.($caller ?? 'null').')')]);
            }

            return $daily;
        });
        foreach ($users as $user) {
            self::notify($user, $daily, $zones);
        }

        return $daily;
    }

    /** @return array<int, string> id => name of who can be told: the staff that may see the private sellers */
    public static function candidates(int|string|null $teamId): array
    {
        $names = Responsible::options($teamId);
        $users = User::query()->findMany(array_keys($names))->filter(fn (User $user): bool => IntelligenceAccess::allows($user, $teamId, IntelligenceAccess::RADAR));

        return array_intersect_key($names, array_flip($users->modelKeys()));
    }

    /** @return Collection<int, User> who is told and has the task: the people chosen, else the head of sales; and whoever carries an area */
    public static function recipients(int|string|null $teamId, bool $andAreas = true): Collection
    {
        $chosen = DB::table('clarto_casafari_recipients')->where('team_id', $teamId)->pluck('user_id')->all();
        $areas = $andAreas ? Area::query()->where('team_id', $teamId)->where('activa', true)->whereNotNull('responsable_id')->pluck('responsable_id')->all() : [];
        $users = User::query()->findMany(array_intersect($chosen, array_keys(self::candidates($teamId))));

        $users = $users->isNotEmpty() ? $users : new Collection(array_filter([Responsible::fallback($teamId)]));

        return $users->merge(User::query()->findMany(array_intersect($areas, array_keys(self::candidates($teamId)))));
    }

    /** The PDF in the panel: it asks for a session. */
    public static function url(Daily $daily): string
    {
        return route('filament.admin.casafari.diario', ['tenant' => $daily->team_id, 'daily' => $daily->getKey()]);
    }

    /** @return Collection<int, Lead> */
    public static function leads(Daily $daily): Collection
    {
        return $daily->leads()->with('zone')->orderBy('ciudad')->orderByDesc('visto_en')->orderBy('id')->get();
    }

    /** «Piso · Venta · 120.000 € · 80 m² · 3 dorm.» */
    public static function facts(Lead $lead): string
    {
        $type = __('casafari.tipos.'.$lead->tipo);

        return implode(' · ', array_filter([
            $type === 'casafari.tipos.'.$lead->tipo ? null : $type, __('casafari.operaciones.'.$lead->operacion), $lead->precio ? StudyReport::euros($lead->precio) : null,
            $lead->superficie ? number_format($lead->superficie, 0, ',', '.').' m²' : null, $lead->dormitorios ? __('casafari.diario.dormitorios', ['n' => $lead->dormitorios]) : null,
        ]));
    }

    public static function pdf(Daily $daily): string
    {
        $date = $daily->created_at?->timezone('Europe/Madrid')->format('d/m/Y');
        $c = new Canvas(new BrandPdf(), function (BrandPdf $pdf, int $n) use ($date): void {
            ReportChrome::header($pdf, mb_strtoupper(__('casafari.diario.titulo')), (string) $date);
            $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, BrandPdf::H - ReportChrome::FOOTER_TOP, ReportChrome::SAND);
            $pdf->rect(0, ReportChrome::FOOTER_TOP, BrandPdf::W, 2, ReportChrome::ORANGE);
            $pdf->text(Canvas::LEFT, 812, __('casafari.diario.pie').' '.__('casafari_api.fuente_localidad'), 'text', 8, ReportChrome::SECONDARY);
            $pdf->textRight(Canvas::RIGHT, 812, (string) $n, 'text-bold', 8, ReportChrome::SECONDARY);
        });
        $leads = self::leads($daily);
        $c->newPage();
        $c->heading(trans_choice('casafari.diario.nuevos', $leads->count(), ['n' => $leads->count()]));
        $c->bullets(array_map(fn (array $z): string => $z[0].': '.$z[1], $daily->zonas));
        $c->paragraph(__('casafari.particulares.aviso'), 'text', 8.6, Canvas::MUTED);

        foreach ($leads->groupBy(fn (Lead $lead): string => (string) $lead->place()) as $zone => $rows) {
            $c->y += 8;
            $c->subheading($zone !== '' ? (string) $zone : __('casafari.diario.sin_zona'));
            foreach ($rows as $lead) {
                self::card($c, $lead);
            }
        }

        return $c->pdf->output(__('casafari.diario.titulo').' · '.$date);
    }

    private static function card(Canvas $c, Lead $lead): void
    {
        $width = Canvas::RIGHT - Canvas::LEFT;
        $c->room(58);
        $c->pdf->text(Canvas::LEFT, $c->y + 11, $c->fit($lead->titulo ?: __('casafari.particulares.ver'), $width, 'text-bold', 10), 'text-bold', 10, ReportChrome::GREEN);
        $c->pdf->link(Canvas::LEFT, $c->y, $width, 15, (string) $lead->url);
        $c->pdf->text(Canvas::LEFT, $c->y + 25, $c->fit(implode(' · ', array_filter([self::facts($lead), $lead->lugar, $lead->portal, $lead->visto_en?->format('d/m/Y')])), $width, 'text', 9), 'text', 9, Canvas::INK);
        $phone = $lead->telefono ?: __('casafari.particulares.sin_telefono');
        $c->pdf->text(Canvas::LEFT, $c->y + 40, $phone, 'text-bold', 10.5, ReportChrome::DARK);
        $w = $c->pdf->width($phone, 'text-bold', 10.5);
        if ($lead->telefono && ($digits = preg_replace('/[^\d+]/', '', $lead->telefono))) {
            $c->pdf->link(Canvas::LEFT, $c->y + 29, $w, 15, 'tel:'.$digits);
        }
        $c->pdf->text(Canvas::LEFT + $w + 10, $c->y + 40, $c->fit((string) $lead->nombre, $width - $w - 10, 'text', 9), 'text', 9, Canvas::MUTED);
        $c->pdf->line(Canvas::LEFT, $c->y + 49, Canvas::RIGHT, $c->y + 49, ReportChrome::LINE, 0.5);
        $c->y += 54;
    }

    /** @param list<array{0: string, 1: string}> $zones */
    private static function notify(User $user, ?Daily $daily, array $zones): void
    {
        $summary = implode("\n", array_map(fn (array $z): string => $z[0].': '.$z[1], $zones));
        if ($daily === null) {   // nothing to call about: only the bell, with why
            rescue(fn () => Notification::make()->info()->title(__('casafari.diario.nada'))->body(nl2br(e($summary)))->sendToDatabase($user), report: true);

            return;
        }
        $url = self::url($daily);
        $title = trans_choice('casafari.diario.asunto', $daily->nuevos, ['n' => $daily->nuevos]);

        rescue(fn () => Notification::make()->success()->icon('heroicon-o-phone-arrow-up-right')->title($title)->body(nl2br(e($summary)))
            ->actions([Action::make('abrir')->label(__('casafari.diario.abrir_pdf'))->url($url, true)])->sendToDatabase($user), report: true);
        if (filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            $data = ['title' => $title, 'daily' => $daily, 'url' => $url, 'leads' => self::leads($daily)->take(self::IN_EMAIL), 'web' => ReportData::WEB];
            rescue(fn () => Mail::send(['html' => 'casafari::diario'], $data, fn ($m) => $m->to($user->email)->subject($title)), report: true);
        }
        $refusal = Responsible::whatsApp($daily->team_id, $user, $title."\n".$summary."\n\n".__('casafari.diario.whatsapp', ['url' => $url]), 'casafari-diario-'.$daily->getKey().'-'.$user->getKey());
        if ($refusal !== null) {
            Log::warning('CASAFARI: daily WhatsApp not sent', ['daily' => $daily->getKey(), 'user' => $user->getKey(), 'motivo' => $refusal]);
        }
    }
}
