<?php

declare(strict_types=1);

namespace App\Valuations;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** After the API has answered: GoHighLevel, the WhatsApp to the person and the notice to the team (SellerLeads). */
final class ProcessSellerLead implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $sellerLeadId) {}

    public function handle(): void
    {
        if (($lead = SellerLead::query()->find($this->sellerLeadId)) !== null) {
            SellerLeads::process($lead);
        }
    }
}
