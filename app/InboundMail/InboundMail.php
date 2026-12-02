<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Models\Communication;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Storage;

/**
 * Copy of one message read from the company mailbox (headers, text, sanitised HTML, attachments on the private disk)
 * and what triage did with it. Bodies are encrypted at rest; the mailbox itself is never modified.
 */
final class InboundMail extends Model
{
    public const DISK = 'local';

    /** status => label key */
    public const STATUSES = ['entrada', 'revisar', 'enrutado', 'archivado', 'atendido'];

    /** «servicio»: notices of the service providers the company uses (DocuSeal, Factúralo, GHL, Google, pisos.com…). */
    public const CATEGORIES = ['solicitud', 'propietario', 'colaborador', 'cliente', 'consulta', 'proveedor', 'servicio', 'administracion', 'publicidad', 'otros', 'automatico'];

    /** Communications source of a «Reenviar» (logged on the message, never counted as a reply). */
    public const FORWARD_SOURCE = 'correo_reenvio';

    /** Areas of a new enquiry (consulta). */
    public const AREAS = ['inmobiliaria', 'alquiler', 'gestoria', 'mercantil', 'extranjeria', 'fiscal', 'otros'];

    /** Who gets the TARMIO task of an «Entrada» item: one owner per area, plus suppliers and official notices. */
    public const OWNER_KEYS = [...self::AREAS, 'proveedor', 'administracion'];

    protected $table = 'clarto_inbound_mails';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'text_body' => 'encrypted', 'html_body' => 'encrypted', 'attachments' => 'array', 'is_auto' => 'boolean',
            'sent_at' => 'datetime', 'reviewed_at' => 'datetime', 'assigned_at' => 'datetime', 'archived_at' => 'datetime', 'trashed_at' => 'datetime', 'confidence' => 'float',
        ];
    }

    protected static function booted(): void
    {
        self::deleting(function (self $mail): void {
            $paths = array_values(array_filter(array_column((array) $mail->attachments, 'path')));
            if ($paths !== []) {
                Storage::disk(self::DISK)->delete($paths);
            }
        });
    }

    /** Everything sent from the panel about this message: replies and forwards. */
    public function thread(): MorphMany
    {
        return $this->morphMany(Communication::class, 'related');
    }

    /** Replies sent from the panel (forwards are not answers). */
    public function replies(): MorphMany
    {
        return $this->thread()->where('source', '!=', self::FORWARD_SOURCE);
    }

    /** Staff member of the team it is assigned to (sees it, is told, can reply). */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function categoryLabel(?string $category = null): string
    {
        $category ??= $this->category;

        return $category === null ? '—' : __('correo.categoria.'.$category);
    }

    public function areaLabel(?string $area = null): ?string
    {
        $area ??= $this->area;

        return $area === null ? null : __('correo.area.'.$area);
    }

    public function sender(): string
    {
        return trim(($this->from_name ? $this->from_name.' ' : '').'<'.$this->from_email.'>');
    }
}
