<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Signing\SignatureRequest;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a signature request is of: a paper of one payer of a quote, or of one person of a transfer.
 *
 * @property ?int $transfer_id
 * @property ?int $quote_id
 * @property ?int $payer_id
 * @property ?int $person_id
 * @property string $tipo which paper (App\Transfers\Documents)
 * @property int $signature_request_id
 * @property ?int $enviado_por
 */
final class TransferSignature extends Model
{
    protected $table = 'clarto_transfer_signatures';

    protected $guarded = ['id'];

    /** @return BelongsTo<SignatureRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(SignatureRequest::class, 'signature_request_id');
    }

    /** @return BelongsTo<Transfer, $this> */
    public function transfer(): BelongsTo
    {
        return $this->belongsTo(Transfer::class);
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /** @return BelongsTo<Payer, $this> */
    public function payer(): BelongsTo
    {
        return $this->belongsTo(Payer::class);
    }

    /** @return BelongsTo<Person, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
