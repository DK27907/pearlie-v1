<?php

namespace App\Jobs;

use App\Services\AnnouncementService;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendBulkNotification implements ShouldQueue
{
    use Batchable, Queueable;

    public int $tries = 3;

    public array $backoff = [10, 30];

    public function __construct(
        public readonly int $announcementId,
        public readonly int $appointmentRequestId,
        public readonly int $hospitalId,
    ) {}

    public function handle(AnnouncementService $announcements): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $announcements->sendRecipient(
            $this->announcementId,
            $this->appointmentRequestId,
            $this->hospitalId,
        );
    }
}
