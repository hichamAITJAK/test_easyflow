<?php

namespace App\Events\WhatsApp;

use App\Models\WhatsAppTemplate;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/** Meta approved, rejected, paused or disabled a template. */
class WhatsAppTemplateReviewed
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly WhatsAppTemplate $template) {}
}
