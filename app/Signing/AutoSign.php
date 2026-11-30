<?php

declare(strict_types=1);

namespace App\Signing;

use Illuminate\Support\Facades\Storage;

/**
 * CLARTO's automatic signature (config clarto.firma_automatica): the signer whose DocuSeal role is «CLARTO» gets no
 * invitation e-mail and, as soon as everyone else has signed, the panel completes its part through DocuSeal's API with
 * Carlos's signature. DocuSeal seals the PDF with the account's certificate and records it in the audit log.
 *
 * The signature is the image uploaded in «Formularios → Firma automática de CLARTO» (IMAGE on the signing disk) or,
 * without one, the representative's name (config clarto.empresa.representante) as a typed signature.
 */
final class AutoSign
{
    public const ROLE = 'CLARTO';

    public const IMAGE = 'firma/clarto/firma-automatica.png';

    public static function enabled(): bool
    {
        return (bool) config('clarto.firma_automatica', false);
    }

    public static function isFor(SignatureSigner $signer): bool
    {
        return self::enabled() && ($signer->provider_role ?: $signer->role) === self::ROLE;
    }

    /** The CLARTO signer whose turn it is: everyone else has signed and it has not (nor declined). */
    public static function due(SignatureRequest $request): ?SignatureSigner
    {
        $signers = $request->signers()->get();
        $clarto = $signers->first(fn (SignatureSigner $s): bool => self::isFor($s) && ! in_array($s->status, ['firmado', 'rechazado'], true));
        $others = $signers->reject(fn (SignatureSigner $s): bool => self::isFor($s));

        return $clarto !== null && filled($clarto->provider_submitter_id) && $others->isNotEmpty()
            && $others->every(fn (SignatureSigner $s): bool => $s->status === 'firmado') ? $clarto : null;
    }

    /**
     * DocuSeal fields that sign CLARTO's part: «Firma CLARTO» (the tag of the generated documents) with the image as
     * base64 or, without one, the typed name.
     *
     * @return list<array{name: string, default_value: string, readonly: bool}>
     */
    public static function fields(): array
    {
        $disk = Storage::disk(config('firma.disk'));
        $value = $disk->exists(self::IMAGE)
            ? base64_encode((string) $disk->get(self::IMAGE))
            : (string) config('clarto.empresa.representante');

        return [['name' => 'Firma '.self::ROLE, 'default_value' => $value, 'readonly' => true]];
    }
}
