<?php

namespace App\Console\Commands;

use App\Models\WhatsAppAccount;
use App\Services\Operations\WhatsApp\WhatsAppRecipes;
use Illuminate\Console\Command;

/**
 * Gives numbers linked before the ready-made automations existed their
 * templates (drafts) and automations (switched off). New numbers get them
 * when they are linked.
 */
class InstallWhatsAppDefaultsCommand extends Command
{
    protected $signature = 'whatsapp:install-defaults';

    protected $description = 'Add the ready-made WhatsApp templates and automations to every linked number';

    public function handle(WhatsAppRecipes $recipes): int
    {
        WhatsAppAccount::withoutGlobalScopes()->orderBy('id')->each(function (WhatsAppAccount $account) use ($recipes): void {
            $this->info("Number #{$account->id}: {$recipes->install($account)} automations added.");
        });

        return self::SUCCESS;
    }
}
