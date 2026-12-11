<?php

declare(strict_types=1);

namespace App\Owners;

use App\Valuations\ReportLinks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Personal link of the «Formulario del propietario» (https://panel…/p/{code}). The code comes from the valuation
 * report links' generator (128-bit CSPRNG, 22 base64url chars) and only its SHA-256 is stored: the URL carries
 * nothing else. It expires after DAYS, works once, and is blocked after MAX_FAILED invalid sendings.
 */
final class OwnerIntake extends Model
{
    public const DAYS = 7;

    public const MAX_FAILED = 10;

    protected $table = 'clarto_owner_intakes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'used_at' => 'datetime', 'privacy_accepted_at' => 'datetime',
            'withdrawal_informed_at' => 'datetime', 'early_start_requested' => 'boolean', 'answers' => 'array', 'changed_fields' => 'array',
        ];
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function instruction(): BelongsTo
    {
        return $this->belongsTo(Instruction::class);
    }

    /**
     * A new link for this owner (and property, when there is one): the code, in clear, only goes into the message.
     *
     * @return array{0: self, 1: string} the intake and its URL
     */
    public static function issue(Party $owner, ?Property $property, ?int $userId, ?string $channel = null): array
    {
        $code = ReportLinks::newCode();
        $instruction = $property ? Instruction::query()->where('property_id', $property->getKey())->where('party_id', $owner->getKey())->latest('id')->first() : null;
        $intake = self::query()->create([
            'team_id' => $owner->team_id, 'party_id' => $owner->getKey(), 'property_id' => $property?->getKey(), 'instruction_id' => $instruction?->getKey(),
            'code_hash' => ReportLinks::hash($code), 'channel' => $channel, 'sent_by' => $userId, 'expires_at' => now()->addDays(self::DAYS),
        ]);

        return [$intake, self::url($code)];
    }

    public static function url(string $code): string
    {
        return rtrim((string) config('app.url'), '/').'/p/'.$code;
    }

    /** @return array{estado: string, intake: ?self} estado: activo | usado | caducado | bloqueado | revocado | desconocido */
    public static function resolve(string $code): array
    {
        $intake = preg_match('/^'.ReportLinks::PATTERN.'$/', $code) ? self::query()->where('code_hash', ReportLinks::hash($code))->first() : null;

        return ['estado' => $intake?->state() ?? 'desconocido', 'intake' => $intake];
    }

    public function state(): string
    {
        return match (true) {
            $this->used_at !== null => 'usado',
            $this->revoked_at !== null => 'revocado',
            $this->party === null => 'desconocido',
            $this->failed_attempts >= self::MAX_FAILED => 'bloqueado',
            $this->expires_at->isPast() => 'caducado',
            default => 'activo',
        };
    }
}
