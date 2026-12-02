<?php

declare(strict_types=1);

namespace App\Valuations;

use Illuminate\Database\Eloquent\Model;

/**
 * A person who asked through the website to sell their home «en menos de 30 días» (SellerLeads): name, phone, e-mail
 * and where the property is, nothing else (owner: the fewer fields, the more people fill them in).
 *
 * @property string $request_id
 * @property ?string $reference
 * @property string $name
 * @property string $email
 * @property string $phone
 * @property string $location
 * @property ?string $ghl_contact_id
 * @property ?string $ghl_opportunity_id
 */
final class SellerLead extends Model
{
    protected $table = 'clarto_seller_leads';

    protected $guarded = [];

    protected $casts = ['consent' => 'array', 'attribution' => 'array'];
}
