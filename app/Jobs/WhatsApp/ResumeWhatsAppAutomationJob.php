<?php

namespace App\Jobs\WhatsApp;

use App\Models\WhatsAppScheduledStep;
use App\Services\Operations\WhatsApp\WhatsAppFlowWalker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Continues a run whose wait is over. */
class ResumeWhatsAppAutomationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $stepId) {}

    public function handle(WhatsAppFlowWalker $walker): void
    {
        $step = WhatsAppScheduledStep::withoutGlobalScopes()->find($this->stepId);

        if ($step !== null && $step->status === WhatsAppScheduledStep::QUEUED) {
            $walker->resume($step);
        }
    }
}
