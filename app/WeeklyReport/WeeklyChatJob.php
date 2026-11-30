<?php

declare(strict_types=1);

namespace App\WeeklyReport;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Answers a partner's WhatsApp in the queue (WeeklyChat::process), never in the WAHA webhook. */
final class WeeklyChatJob implements ShouldQueue
{
    use Queueable;

    /** Under the worker's retry_after (90 s): the AI gets WeeklyChat::AI_TIMEOUT of it. */
    public int $timeout = 80;

    public int $tries = 3;

    public function __construct(public int $updateId, public int $messageId) {}

    public function handle(): void
    {
        WeeklyChat::process($this->updateId, $this->messageId);
    }
}
