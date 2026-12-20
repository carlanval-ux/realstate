<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use App\Models\Communication;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One partner's update for one week. content = {pendientes: [{texto}] (last week's open items and how they go),
 * previstos: [{texto}] (planned this week), hecho: [{texto}] (done; updates before 1/12/2026 only), en_curso: [{texto, fecha}], bloqueos: [{que, de_quien}],
 * decisiones: [{tema, propuesta}], datos: string}. Status: pendiente (reminded, not started) → borrador → enviado.
 */
final class WeeklyUpdate extends Model
{
    /** «hecho» only holds updates from before 1/12/2026, when step 1 asked what was done; it is still shown for them. */
    public const SECTIONS = ['pendientes', 'previstos', 'hecho', 'en_curso', 'bloqueos', 'decisiones'];

    protected $table = 'clarto_weekly_updates';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['content' => 'array', 'clarifications' => 'array', 'chat' => 'array', 'submitted_at' => 'datetime', 'reminded_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return Collection<int, Communication> WhatsApps the partner sent to the company line this week (WeeklyReports::inboundAttributes), oldest first */
    public function whatsappMessages(): Collection
    {
        return Communication::query()->where('team_id', $this->team_id)->where('related_type', $this->getMorphClass())
            ->where('related_id', (string) $this->getKey())->where('direction', Communication::IN)->orderBy('id')->get();
    }

    public function pendingClarifications(): int
    {
        return collect((array) $this->clarifications)->filter(fn ($c) => blank($c['answer'] ?? null))->count();
    }

    /** Points the coordinator can ask about: "section: text" by a stable key. @return array<string, string> */
    public function points(): array
    {
        $points = [];
        foreach (self::SECTIONS as $section) {
            foreach ((array) ($this->content[$section] ?? []) as $i => $item) {
                $text = trim((string) ($item['texto'] ?? $item['que'] ?? $item['tema'] ?? ''));
                if ($text !== '') {
                    $points["{$section}.{$i}"] = __('informe.paso.'.$section.'.titulo').': '.mb_strimwidth($text, 0, 120, '…');
                }
            }
        }
        if (filled($this->content['datos'] ?? null)) {
            $points['datos'] = __('informe.paso.datos.titulo').': '.mb_strimwidth((string) $this->content['datos'], 0, 120, '…');
        }

        return $points + ['general' => __('informe.aclaracion.general')];
    }

    /**
     * The update as plain text: the partner's preview and their area in the consolidated report.
     *
     * @param  array<string, mixed>  $content
     */
    public static function text(array $content, bool $withEmpty = true, ?string $locale = null): string
    {
        $out = [];
        foreach (self::SECTIONS as $section) {
            $items = self::items($content, $section, $locale);
            if ($items === [] && (! $withEmpty || $section === 'hecho')) {   // «hecho»: only old updates have it
                continue;
            }
            $out[] = __('informe.paso.'.$section.'.titulo', [], $locale).':';
            $out = array_merge($out, $items === [] ? ['- '.__('informe.texto.nada', [], $locale)] : array_map(fn ($t) => '- '.$t, $items));
        }
        if (filled($content['datos'] ?? null)) {
            $out[] = __('informe.paso.datos.titulo', [], $locale).':';
            $out[] = trim((string) $content['datos']);
        }

        return implode("\n", $out);
    }

    /**
     * One section's points as one line each («Tasación (prevista: 12/12/2026)», «Nota simple → necesita: Bruno»), empty ones left out.
     *
     * @param  array<string, mixed>  $content
     * @return list<string>
     */
    public static function items(array $content, string $section, ?string $locale = null): array
    {
        $date = fn ($d): string => filled($d) ? rescue(fn () => Carbon::parse($d)->format('d/m/Y'), (string) $d, report: false) : '';
        $row = match ($section) {
            'en_curso' => fn (array $i): string => trim((string) ($i['texto'] ?? '').(filled($i['fecha'] ?? null) ? ' ('.__('informe.texto.prevista', ['fecha' => $date($i['fecha'])], $locale).')' : '')),
            'bloqueos' => fn (array $i): string => trim((string) ($i['que'] ?? '').(filled($i['de_quien'] ?? null) ? ' → '.__('informe.texto.de_quien', ['quien' => $i['de_quien']], $locale) : '')),
            'decisiones' => fn (array $i): string => trim((string) ($i['tema'] ?? '').(filled($i['propuesta'] ?? null) ? ' · '.__('informe.texto.propuesta', ['propuesta' => $i['propuesta']], $locale) : '')),
            default => fn (array $i): string => trim((string) ($i['texto'] ?? '')),
        };

        return array_values(array_filter(array_map(fn ($i) => $row((array) $i), (array) ($content[$section] ?? []))));
    }

    public static function isEmpty(array $content): bool
    {
        return trim(self::text($content, withEmpty: false)) === '';
    }
}
