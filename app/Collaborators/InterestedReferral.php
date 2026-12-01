<?php

declare(strict_types=1);

namespace App\Collaborators;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Liberu\RealEstate\Leads\Models\Lead;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * An interested person (the «Interesados» record, real_estate_leads) sent to a collaborator for one of the properties
 * they collaborate on, with the notice (e-mail + WhatsApp) that carried it. See InterestedReferrals.
 *
 * @property int $id
 * @property int $team_id
 * @property int $collaborator_id
 * @property int $property_id
 * @property int $lead_id
 * @property ?string $note
 * @property ?int $notice_id
 * @property ?int $created_by
 */
final class InterestedReferral extends Model
{
    protected $table = 'clarto_interested_referrals';

    protected $guarded = ['id'];

    public function collaborator(): BelongsTo
    {
        return $this->belongsTo(Collaborator::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class)->withTrashed();
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class)->withTrashed();
    }

    public function notice(): BelongsTo
    {
        return $this->belongsTo(CollaboratorNotice::class);
    }
}
