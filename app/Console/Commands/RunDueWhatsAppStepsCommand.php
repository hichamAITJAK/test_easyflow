<?php

namespace App\Console\Commands;

use App\Jobs\WhatsApp\ResumeWhatsAppAutomationJob;
use App\Models\WhatsAppScheduledStep;
use Illuminate\Console\Command;

/** Queues every automation step whose wait is over (PRD 13.6). */
class RunDueWhatsAppStepsCommand extends Command
{
    protected $signature = 'whatsapp:run-due-steps';

    protected $description = 'Resume WhatsApp automations whose wait is over';

    public function handle(): int
    {
        $ids = WhatsAppScheduledStep::withoutGlobalScopes()
            ->where('status', WhatsAppScheduledStep::PENDING)
            ->where('run_at', '<=', now())
            ->orderBy('run_at')
            ->limit(1000)
            ->pluck('id');

        foreach ($ids as $id) {
            // Claimed first, so an overlapping run cannot send it twice.
            $claimed = WhatsAppScheduledStep::withoutGlobalScopes()
                ->whereKey($id)
                ->where('status', WhatsAppScheduledStep::PENDING)
                ->update(['status' => WhatsAppScheduledStep::QUEUED]);

            if ($claimed === 1) {
                ResumeWhatsAppAutomationJob::dispatch((int) $id);
            }
        }

        $this->info("Resumed {$ids->count()} step(s).");

        return self::SUCCESS;
    }
}
