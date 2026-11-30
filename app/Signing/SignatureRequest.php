<?php

declare(strict_types=1);

namespace App\Signing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One document sent for signature, with the exact version sent (template snapshot, values, PDF hash). */
final class SignatureRequest extends Model
{
    public const STATUSES = [
        'borrador' => ['Draft', 'gray'],
        'enviada' => ['Sent', 'info'],
        'en_curso' => ['In progress', 'warning'],
        'completada' => ['Signed by everyone', 'success'],
        'rechazada' => ['Declined', 'danger'],
        'caducada' => ['Expired', 'gray'],
        'anulada' => ['Cancelled', 'gray'],
        'error' => ['Error', 'danger'],
    ];

    /** States that never go back (a late or out-of-order webhook cannot reopen them). */
    public const FINAL = ['completada', 'rechazada', 'caducada', 'anulada'];

    protected $table = 'clarto_signature_requests';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['template_snapshot' => 'array', 'values' => 'array', 'sent_at' => 'datetime', 'completed_at' => 'datetime', 'reconciled_at' => 'datetime', 'expires_at' => 'datetime'];
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(FormTemplate::class, 'form_template_id');
    }

    public function signers(): HasMany
    {
        return $this->hasMany(SignatureSigner::class)->orderBy('position');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SignatureDocument::class);
    }

    public function smsMessages(): HasMany
    {
        return $this->hasMany(SmsMessage::class)->latest('id');
    }

    public function isFinal(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }

    public function statusLabel(): string
    {
        return __(self::STATUSES[$this->status][0] ?? $this->status);
    }

    /** Open requests: sent and not finished (what the follow-up and the «Resumen» card count). */
    public function scopeOpen(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereIn('status', ['enviada', 'en_curso']);
    }

    /** Who has to sign now (signing order): the first one that has neither signed nor declined; null when finished. */
    public function waitingSigner(): ?SignatureSigner
    {
        if ($this->isFinal()) {
            return null;
        }

        return $this->signers->first(fn (SignatureSigner $s): bool => ! in_array($s->status, ['firmado', 'rechazado'], true));
    }

    /** Since when that signer is waiting: the previous signer's signature or, for the first one, the send. */
    public function waitingSince(): ?\Illuminate\Support\Carbon
    {
        $waiting = $this->waitingSigner();
        if ($waiting === null) {
            return null;
        }
        $previous = $this->signers->filter(fn (SignatureSigner $s): bool => $s->position < $waiting->position && $s->signed_at !== null)->max('signed_at');

        return $previous ? \Illuminate\Support\Carbon::parse($previous) : $this->sent_at;
    }
}
