<?php

declare(strict_types=1);

namespace App\InboundMail;

use App\Acquisition\GhlClient;
use App\Collaborators\Collaborator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Liberu\RealEstate\Parties\Models\Party;
use Throwable;

/**
 * «Para» of «Nuevo correo» and «Reenviar»: addresses found by name or e-mail among GHL contacts (clients and suppliers
 * live there), the panel's contacts and collaborators, and people who already wrote to the mailbox. A complete
 * address typed by hand is always offered too. GHL failing or not configured only leaves its results out.
 */
final class RecipientSearch
{
    /** @return array<string, string> e-mail => «Nombre — e-mail · origen» */
    public static function find(int|string $teamId, string $search, int $limit = 15): array
    {
        $search = trim($search);
        if (mb_strlen($search) < 2) {
            return [];
        }
        $like = '%'.$search.'%';
        $found = [];
        $add = function (?string $email, ?string $name, string $source) use (&$found): void {
            $email = Str::lower(trim((string) $email));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) && ! isset($found[$email])) {
                $found[$email] = (filled($name) ? trim((string) $name).' — ' : '').$email.' · '.__('correo.destinatario.'.$source);
            }
        };

        foreach (self::ghl($search) as $c) {
            $add($c['email'] ?? null, ($c['contactName'] ?? null) ?: trim(($c['firstName'] ?? '').' '.($c['lastName'] ?? '')) ?: ($c['companyName'] ?? null), 'ghl');
        }
        Party::query()->forTeam($teamId)->whereNotNull('email')->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('email', 'like', $like))
            ->limit(10)->get(['name', 'email'])->each(fn (Party $p) => $add($p->email, $p->name, 'contacto'));
        Collaborator::query()->where('team_id', $teamId)->whereNotNull('email')
            ->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('legal_name', 'like', $like)->orWhere('email', 'like', $like))
            ->limit(10)->get(['name', 'email'])->each(fn (Collaborator $c) => $add($c->email, $c->name, 'colaborador'));
        InboundMail::query()->where('team_id', $teamId)->where('is_auto', false)->where(fn ($q) => $q->where('from_email', 'like', $like)->orWhere('from_name', 'like', $like))
            ->latest('id')->limit(30)->get(['from_email', 'from_name'])->each(fn (InboundMail $m) => $add($m->from_email, $m->from_name, 'escribio'));

        $found = array_slice($found, 0, $limit - 1, true);
        $add($search, null, 'escrita');   // last, so a known name wins over the bare address

        return $found;
    }

    /** @return list<array<string, mixed>> */
    private static function ghl(string $search): array
    {
        if (blank(config('ghl.token')) || blank(config('ghl.location_id'))) {
            return [];
        }
        try {
            return array_values((array) (app(GhlClient::class)->get('/contacts/?'.http_build_query(['locationId' => config('ghl.location_id'), 'query' => $search, 'limit' => 10]))['contacts'] ?? []));
        } catch (Throwable $e) {
            Log::warning('Buscador de destinatarios: GHL no responde', ['error' => $e->getMessage()]);

            return [];
        }
    }
}
