<?php

namespace App\Console\Commands;

use App\Services\Operations\WhatsApp\WhatsAppCampaignSender;
use Illuminate\Console\Command;

/** Starts due campaigns and sends the next messages of running ones (PRD 13.7). */
class SendWhatsAppCampaignsCommand extends Command
{
    protected $signature = 'whatsapp:send-campaigns {--seconds=45 : How long to keep sending}';

    protected $description = 'Send WhatsApp campaigns, within Meta\'s daily limit';

    public function handle(WhatsAppCampaignSender $sender): int
    {
        $this->info("Attempted {$sender->run((int) $this->option('seconds'))} message(s).");

        return self::SUCCESS;
    }
}
