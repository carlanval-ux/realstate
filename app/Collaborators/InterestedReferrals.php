<?php

declare(strict_types=1);

namespace App\Collaborators;

use App\Filament\Collaborators\PropertyOrigin;
use App\Filament\Colaboradores\Resources\MyPropertyResource;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Leads\Models\Lead;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;

/**
 * «Avisar de un interesado» (owner, 01/12/2026): from the property record or the collaborator's record, staff link an
 * interested person (the «Interesados» record) to the collaborator of that property and tell them at once, by e-mail
 * and WhatsApp, with the person's name, phone and e-mail so they can start the process. Covered by the signed
 * collaboration agreement (owner): this is the one notice that carries a buyer's data (UpdateMessage never does).
 *
 * Goes through CollaboratorNotices (retries, per-channel status, audit), never through GoHighLevel: a Lead is not a
 * Party, so no GHL hook fires, and the collaborator's own data is never copied anywhere.
 */
final class InterestedReferrals
{
    /** Sends it (one referral = one notice). Refuses what would be wrong rather than sending half of it. */
    public static function send(Property $property, Collaborator $collaborator, Lead $lead, ?string $note = null): InterestedReferral
    {
        throw_unless(Collaborations::enabled(), new RuntimeException(__('colaboradores.module.off')));
        $team = (string) $property->team_id;
        throw_unless((string) $collaborator->team_id === $team && (string) $lead->team_id === $team, new RuntimeException(__('colaboradores.messages.other_team')));
        throw_unless($collaborator->isEnabled(), new RuntimeException(__('colaboradores.statuses.baja')));
        throw_unless(CollaboratorProperty::query()->active()->where('collaborator_id', $collaborator->getKey())->where('property_id', $property->getKey())->exists(),
            new RuntimeException(__('interesados.errors.not_assigned', ['name' => $collaborator->name])));
        throw_if(blank($collaborator->email) && blank($collaborator->whatsapp), new RuntimeException(__('interesados.errors.no_channel', ['name' => $collaborator->name])));
        throw_if(blank($lead->phone) && blank($lead->email), new RuntimeException(__('interesados.errors.no_contact')));

        $referral = DB::transaction(function () use ($property, $collaborator, $lead, $note): InterestedReferral {
            if ($lead->property_id === null) {
                $lead->forceFill(['property_id' => $property->getKey()])->save();   // the record now says which property
            }
            $lead->forceFill(['last_activity_at' => now()])->save();

            return InterestedReferral::query()->create(['team_id' => $property->team_id, 'collaborator_id' => $collaborator->getKey(),
                'property_id' => $property->getKey(), 'lead_id' => $lead->getKey(), 'note' => filled($note) ? trim((string) $note) : null, 'created_by' => auth()->id()]);
        });

        $message = self::message($referral, $property, $collaborator, $lead);
        $notice = CollaboratorNotices::send($collaborator, $property, 'interesado:'.$referral->getKey(), $message['subject'], $message['email'], [$message['whatsapp']]);
        $referral->forceFill(['notice_id' => $notice->getKey()])->save();
        // Audit without the person's data (it is in the notice and in their record).
        Collaborator::log($property, 'interesado_enviado', ['colaborador' => $collaborator->getKey(), 'interesado' => $lead->getKey(), 'aviso' => $notice->getKey()]);

        return $referral;
    }

    /** @return array{subject: string, email: string, whatsapp: string} in the collaborator's language */
    public static function message(InterestedReferral $referral, Property $property, Collaborator $collaborator, Lead $lead): array
    {
        $l = $collaborator->locale ?: 'es';
        $t = fn (string $key, array $r = []): string => __('interesados.mail.'.$key, $r, $l);
        $c = fn (string $key, array $r = []): string => __('colaboradores.mail.'.$key, $r, $l);
        $theirs = PropertyOrigin::of($property)['reference'] ?? null;   // their own reference, if it came from them
        $ref = $property->reference().($theirs ? ' · '.$t('your_ref', ['ref' => $theirs]) : '');
        $data = array_values(array_filter([
            $t('name', ['v' => $lead->name]),
            filled($lead->phone) ? $t('phone', ['v' => $lead->phone]) : null,
            filled($lead->email) ? $t('email', ['v' => $lead->email]) : null,
        ]));
        $intro = $t('intro', ['ref' => $ref, 'place' => UpdateMessage::place($property)]);
        $note = filled($referral->note) ? $t('note', ['v' => $referral->note]) : null;
        $url = rescue(fn () => MyPropertyResource::getUrl('view', ['record' => $property->getKey()], panel: CollaboratorAccess::PANEL), null, false);
        $hello = $c('hello', ['name' => $collaborator->firstName()]);

        $email = implode("\n", array_filter([$hello, '', $intro, '', $t('data'), ...array_map(fn (string $x): string => '- '.$x, $data),
            $note !== null ? "\n".$note : null, '', $t('next'), $url ? $c('panel', ['url' => $url]) : null, '', $c('bye'), $c('signature')], fn ($x) => $x !== null));
        $whatsapp = implode("\n", array_filter([$hello, '', $intro, '', '*'.$t('data').'*', ...array_map(fn (string $x): string => '• '.$x, $data),
            $note !== null ? "\n".$note : null, '', $t('next'), '', '*'.$c('signature').'*'], fn ($x) => $x !== null));

        return ['subject' => $t('subject', ['ref' => $property->reference()]), 'email' => $email, 'whatsapp' => $whatsapp];
    }
}
