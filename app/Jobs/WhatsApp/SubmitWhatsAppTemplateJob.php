<?php

namespace App\Jobs\WhatsApp;

use App\Enums\WhatsAppTemplateStatus;
use App\Models\WhatsAppTemplate;
use App\Services\Operations\WhatsApp\WhatsAppTemplateService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One draft of "send all to Meta". Meta's refusal is kept on the template,
 * where it shows; when Meta cannot be reached it simply stays a draft.
 */
class SubmitWhatsAppTemplateJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $templateId) {}

    public function handle(WhatsAppTemplateService $templates): void
    {
        $template = WhatsAppTemplate::withoutGlobalScopes()->find($this->templateId);

        if ($template?->status !== WhatsAppTemplateStatus::DRAFT) {
            return;
        }

        try {
            $templates->submit($template);
        } catch (RequestException $e) {
            // A bad token or a rate limit says nothing about the template.
            if ($e->response->status() !== 400 || $e->response->json('error.code') === 190) {
                Log::warning("WhatsApp template #{$template->id} submit failed: HTTP {$e->response->status()}");

                return;
            }

            $template->refresh()->forceFill([
                'status' => WhatsAppTemplateStatus::REJECTED,
                'rejection_reason' => mb_substr((string) ($e->response->json('error.error_user_msg') ?? $e->response->json('error.message') ?? 'Rejected by Meta'), 0, 1000),
            ])->save();
        } catch (Throwable $e) {
            Log::warning("WhatsApp template #{$template->id} submit failed: ".get_class($e));
        }
    }
}
