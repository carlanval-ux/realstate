<?php

declare(strict_types=1);

namespace App\Collaborators\Import;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** One photo through WatermarkRemoval (queue «marcas-agua», after the default queue: one at a time, low priority). */
final class CleanWatermarkJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * The first photo of a size also learns the collaborator's mark (~1–2 min on ~30 photos), then IOPaint.
     * ponytail: above the queue's retry_after (90 s), safe with the ONE worker staging runs; with several workers raise
     * retry_after of the «marcas-agua» connection above this.
     */
    public int $timeout = 290;

    public int $tries = 1;   // retried by the next import run (AutoPublish::sweep) or by staff from the photo review

    public function __construct(public readonly int $cleanupId) {}

    public function handle(): void
    {
        if (($cleanup = PhotoCleanup::query()->find($this->cleanupId)) !== null) {
            WatermarkRemoval::process($cleanup);
        }
    }
}
