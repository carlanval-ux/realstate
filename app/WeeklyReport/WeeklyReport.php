<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use Illuminate\Database\Eloquent\Model;

/** Tuesday's consolidated report of one week: editable summary and body, sent to the partners. */
final class WeeklyReport extends Model
{
    protected $table = 'clarto_weekly_reports';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['sent_at' => 'datetime'];   // week stays 'Y-m-d' text: queried by equality
    }

    /** What is sent and exported: summary first, then the body. */
    public function fullText(): string
    {
        return trim(__('informe.texto.resumen', [], 'es')."\n".trim((string) $this->summary)."\n\n".trim((string) $this->body));
    }
}
