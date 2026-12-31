<?php

declare(strict_types=1);

namespace App\Owners;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * Short link of the «Formulario del propietario»: https://panel…/alta/{code}, 8 characters with no look-alikes
 * (no 0/O, 1/I/L), from the CSPRNG: 31^8 ≈ 8.5·10^11 codes, so with the route's limiter (OwnerIntakeController) they
 * cannot be tried one by one. Only the code's SHA-256 is stored. It expires after DAYS, works once and is blocked after
 * MAX_FAILED invalid sendings. Without party_id it is a «Link de registro»: the owner's file is created on sending.
 */
final class OwnerIntake extends Model
{
    public const DAYS = 7;

    public const MAX_FAILED = 10;

    public const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const LENGTH = 8;

    /** How long a page of the form can be sent after opening it (its anti-CSRF token). */
    private const TOKEN_HOURS = 24;

    /** «alquiler»: rental mandate, the owner also gives rent and expenses and gets the contract to sign. «venta»: sale, only owner and location; the agency does the rest. */
    public const OPERATIONS = ['alquiler', 'venta'];

    /** Languages the page is shown in (the contract signed is always the Spanish one). */
    public const LOCALES = ['es', 'en', 'tr'];

    protected $table = 'clarto_owner_intakes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime', 'revoked_at' => 'datetime', 'used_at' => 'datetime', 'privacy_accepted_at' => 'datetime',
            'withdrawal_informed_at' => 'datetime', 'early_start_requested' => 'boolean', 'answers' => 'array', 'changed_fields' => 'array',
            'consent' => 'array', 'contract_text' => 'array',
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

    public function isSale(): bool
    {
        return $this->operation === 'venta';
    }

    /** A «Link de registro»: no owner yet, the file is created when the form is sent. */
    public function isRegistration(): bool
    {
        return $this->party_id === null;
    }

    /**
     * A new link, for an existing owner (and property) or, with no owner, to register; the code only goes into the URL.
     *
     * @return array{0: self, 1: string} the intake and its URL
     */
    public static function issue(?Party $owner, ?Property $property, ?int $userId, ?string $channel = null, int|string|null $teamId = null, ?string $sentTo = null, string $operation = 'alquiler'): array
    {
        $instruction = $owner && $property ? Instruction::query()->where('property_id', $property->getKey())->where('party_id', $owner->getKey())->latest('id')->first() : null;
        do {
            $code = self::newCode();
        } while (self::query()->where('code_hash', self::hash($code))->exists());
        $intake = self::query()->create([
            'team_id' => $owner?->team_id ?? $teamId, 'party_id' => $owner?->getKey(), 'property_id' => $property?->getKey(), 'instruction_id' => $instruction?->getKey(),
            'operation' => in_array($operation, self::OPERATIONS, true) ? $operation : 'alquiler',
            'code_hash' => self::hash($code), 'channel' => $channel, 'sent_to' => self::mask($sentTo), 'sent_by' => $userId, 'expires_at' => now()->addDays(self::DAYS),
        ]);

        return [$intake, self::url($code)];
    }

    /** Who the link went to, for the proof of consent without keeping the address in clear: «m•••@example.com», «••• ••• 103». */
    public static function mask(?string $to): ?string
    {
        $to = trim((string) $to);
        if ($to === '') {
            return null;
        }
        if (str_contains($to, '@')) {
            [$user, $domain] = explode('@', $to, 2);

            return mb_substr($user, 0, 1).'•••@'.$domain;
        }
        $digits = preg_replace('/\D/', '', $to);

        return '••• ••• '.substr($digits, -3);
    }

    public static function newCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }

    public static function url(string $code): string
    {
        return rtrim((string) config('app.url'), '/').'/alta/'.$code;
    }

    /** @return array{estado: string, intake: ?self} estado: activo | usado | caducado | bloqueado | revocado | desconocido */
    public static function resolve(string $code): array
    {
        $code = strtoupper($code);   // typed by hand from a message: case does not matter
        $intake = preg_match('/^['.self::ALPHABET.']{'.self::LENGTH.'}$/', $code) ? self::query()->where('code_hash', self::hash($code))->first() : null;

        return ['estado' => $intake?->state() ?? 'desconocido', 'intake' => $intake];
    }

    public function state(): string
    {
        return match (true) {
            $this->used_at !== null => 'usado',
            $this->revoked_at !== null => 'revocado',
            $this->party_id !== null && $this->party === null => 'desconocido',
            $this->failed_attempts >= self::MAX_FAILED => 'bloqueado',
            $this->expires_at->isPast() => 'caducado',
            default => 'activo',
        };
    }

    /**
     * Anti-CSRF token of the page (no session here): time and HMAC with the app key, tied to this link. A page from
     * another site cannot forge it, and it is only valid for TOKEN_HOURS.
     */
    public function formToken(?int $time = null): string
    {
        $time ??= now()->getTimestamp();

        return $time.'.'.hash_hmac('sha256', 'alta|'.$this->getKey().'|'.$time, (string) config('app.key'));
    }

    /** Opens the form for somebody of the team who fills it in for the owner: it says who, and nobody else can make one. */
    public function teamToken(int $userId): string
    {
        return $userId.'.'.hash_hmac('sha256', 'alta-equipo|'.$this->getKey().'|'.$userId, (string) config('app.key'));
    }

    /** Who of the team is filling it in; null when it is the owner. */
    public function teamUser(mixed $token): ?User
    {
        return is_string($token) && preg_match('/^(\d{1,10})\.[0-9a-f]{64}$/', $token, $m) && hash_equals($this->teamToken((int) $m[1]), $token)
            ? User::query()->find((int) $m[1]) : null;
    }

    public function validToken(mixed $token): bool
    {
        if (! is_string($token) || ! preg_match('/^(\d{10})\.[0-9a-f]{64}$/', $token, $m)) {
            return false;
        }
        $age = now()->getTimestamp() - (int) $m[1];

        return $age >= 0 && $age <= self::TOKEN_HOURS * 3600 && hash_equals($this->formToken((int) $m[1]), $token);
    }
}
