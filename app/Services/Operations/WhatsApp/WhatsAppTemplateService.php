<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppTemplateCategory;
use App\Enums\WhatsAppTemplateStatus;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Templates (PRD 13.4): authoring with named variables, the translation
 * to Meta's positional components for review and for sending, and the
 * three ready-made templates every linked number starts with.
 */
class WhatsAppTemplateService
{
    /** Sample data for the live preview and for Meta's review examples. */
    public const SAMPLE = [
        'customer_name' => 'Fatima',
        'product' => 'Montre connectée X2',
        'qty' => '1',
        'total' => '299 MAD',
        'store_name' => 'Ma Boutique',
        'order_reference' => 'EF-10234',
    ];

    /**
     * Create the three starter templates as drafts on a freshly linked
     * number. The business edits the wording, then submits each one.
     */
    public function seedDefaults(WhatsAppAccount $account): void
    {
        foreach ($this->defaults() as $default) {
            WhatsAppTemplate::withoutGlobalScopes()->firstOrCreate(
                ['whatsapp_account_id' => $account->id, 'name' => $default['name'], 'language' => $default['language']],
                ['business_id' => $account->business_id, 'status' => WhatsAppTemplateStatus::DRAFT, ...$default],
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function defaults(): array
    {
        return [
            [
                'name' => 'order_confirmation',
                'language' => 'fr',
                'category' => WhatsAppTemplateCategory::UTILITY,
                'header_type' => 'text',
                'header_text' => 'Confirmation de commande',
                'body' => "Bonjour {{customer_name}}, merci pour votre commande {{order_reference}} chez {{store_name}} : {{qty}} × {{product}} pour {{total}}.\n\nMerci de confirmer pour que nous puissions l'expédier.",
                'footer' => 'Paiement à la livraison',
                'buttons' => [
                    ['type' => 'quick_reply', 'text' => '✅ Confirmer', 'payload' => WhatsAppTemplate::BUTTON_CONFIRM],
                    ['type' => 'quick_reply', 'text' => '✏️ Modifier', 'payload' => WhatsAppTemplate::BUTTON_EDIT],
                    ['type' => 'quick_reply', 'text' => '❌ Annuler', 'payload' => WhatsAppTemplate::BUTTON_CANCEL],
                ],
            ],
            [
                'name' => 'out_for_delivery',
                'language' => 'fr',
                'category' => WhatsAppTemplateCategory::UTILITY,
                'header_type' => null,
                'header_text' => null,
                'body' => "Bonjour {{customer_name}}, votre commande {{order_reference}} ({{product}}) est en cours de livraison aujourd'hui. Merci de garder votre téléphone à portée de main : le livreur vous appellera. Montant à préparer : {{total}}.",
                'footer' => null,
                'buttons' => [],
            ],
            [
                'name' => 'thank_you_delivered',
                'language' => 'fr',
                'category' => WhatsAppTemplateCategory::UTILITY,
                'header_type' => null,
                'header_text' => null,
                'body' => 'Merci {{customer_name}} ! Votre commande {{order_reference}} a bien été livrée. Toute l\'équipe {{store_name}} vous remercie pour votre confiance.',
                'footer' => null,
                'buttons' => [],
            ],
        ];
    }

    /**
     * The values a template's variables take for this order.
     *
     * @return array<string, string>
     */
    public function valuesFor(Order $order): array
    {
        $order->loadMissing(['items', 'store']);
        $first = $order->items->first();
        $qty = (int) $order->items->sum('quantity');
        $product = $first->product_name_snapshot ?? '';

        if ($order->items->count() > 1) {
            $product .= ' +'.($order->items->count() - 1);
        }

        return [
            'customer_name' => trim((string) $order->customer_name) !== '' ? Str::of((string) $order->customer_name)->explode(' ')->first() : 'client',
            'product' => $product !== '' ? $product : 'votre commande',
            'qty' => (string) max($qty, 1),
            'total' => number_format((float) $order->total_amount, 0, ',', ' ').' MAD',
            'store_name' => $order->store->name ?? $order->business->name ?? '',
            'order_reference' => (string) ($order->reference ?? $order->id),
        ];
    }

    /**
     * Fill the named variables in for a preview.
     *
     * @param  array<string, string>  $values
     */
    public function render(string $text, array $values): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/',
            fn (array $m): string => (string) ($values[$m[1]] ?? $m[0]),
            $text,
        );
    }

    /**
     * Meta's name rule: lowercase letters, digits and underscores.
     */
    public static function metaName(string $name): string
    {
        // Already a Meta name, imported ones included: sent exactly as is.
        if (preg_match('/^[a-z0-9_]{1,512}$/', $name) === 1) {
            return $name;
        }

        $slug = Str::of($name)->ascii()->lower()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString();

        return $slug !== '' ? Str::limit($slug, 512, '') : 'template_'.Str::lower(Str::random(6));
    }

    /**
     * Meta's components for review (positional variables + examples).
     *
     * @return array<int, array<string, mixed>>
     */
    public function metaComponents(WhatsAppTemplate $template): array
    {
        $variables = $template->bodyVariables();
        $positions = array_flip($variables);
        $body = (string) preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/',
            fn (array $m): string => isset($positions[$m[1]]) ? '{{'.($positions[$m[1]] + 1).'}}' : $m[0],
            $template->body,
        );

        $components = [];

        if ($template->header_type === 'text' && filled($template->header_text)) {
            $components[] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $template->header_text];
        }

        $bodyComponent = ['type' => 'BODY', 'text' => $body];

        if ($variables !== []) {
            $bodyComponent['example'] = ['body_text' => [array_map(fn (string $v): string => self::SAMPLE[$v] ?? $v, $variables)]];
        }

        $components[] = $bodyComponent;

        if (filled($template->footer)) {
            $components[] = ['type' => 'FOOTER', 'text' => $template->footer];
        }

        $buttons = array_values(array_filter($template->buttons ?? [], fn (array $b): bool => filled($b['text'])));

        if ($buttons !== []) {
            $components[] = ['type' => 'BUTTONS', 'buttons' => array_map(fn (array $b): array => [
                'type' => 'QUICK_REPLY',
                'text' => mb_substr((string) $b['text'], 0, 25),
            ], array_slice($buttons, 0, 3))];
        }

        return $components;
    }

    /**
     * The components a send carries: body parameter values in Meta's
     * order, plus each quick-reply button's payload so the tap comes back
     * naming what it means. `$payloadPrefix` replaces those payloads, for
     * sends whose buttons must not act on an order.
     *
     * @param  array<string, string>  $values
     * @return array<int, array<string, mixed>>
     */
    public function sendComponents(WhatsAppTemplate $template, array $values, ?string $payloadPrefix = null): array
    {
        $components = [];
        $variables = $template->bodyVariables();

        if ($variables !== []) {
            $components[] = [
                'type' => 'body',
                'parameters' => array_map(fn (string $v): array => [
                    'type' => 'text',
                    // Meta refuses empty parameters and newlines.
                    'text' => str_replace(["\n", "\r"], ' ', trim((string) ($values[$v] ?? '')) !== '' ? (string) $values[$v] : '-'),
                ], $variables),
            ];
        }

        foreach (array_slice($template->buttons ?? [], 0, 3) as $index => $button) {
            if (! filled($button['text'])) {
                continue;
            }

            $components[] = [
                'type' => 'button',
                'sub_type' => 'quick_reply',
                'index' => (string) $index,
                'parameters' => [['type' => 'payload', 'payload' => $payloadPrefix !== null ? $payloadPrefix.$index : (string) ($button['payload'] ?? 'button_'.$index)]],
            ];
        }

        return $components;
    }

    /**
     * Ask Meta where the template stands, for when the status webhook was
     * missed. Looks the template up by id, or by name and language when
     * it was created outside EasyFlow or the id was never stored.
     *
     * @throws RequestException|ConnectionException
     */
    public function syncStatus(WhatsAppTemplate $template): WhatsAppTemplate
    {
        $account = $template->account()->withoutGlobalScopes()->firstOrFail();
        $client = WhatsAppCloudClient::forToken($account->access_token);

        $remote = null;

        if ($template->meta_template_id) {
            $remote = $client->template($template->meta_template_id);
        } else {
            foreach ($client->templates($account->waba_id, self::metaName($template->name)) as $candidate) {
                if ($candidate['language'] === $template->language) {
                    $remote = $candidate;
                    break;
                }
            }
        }

        if ($remote === null || ! isset($remote['status'])) {
            return $template;
        }

        $status = WhatsAppTemplateStatus::fromMeta((string) $remote['status']);

        $template->forceFill([
            'meta_template_id' => $template->meta_template_id ?? ($remote['id'] ?? null),
            'status' => $status,
            'rejection_reason' => $status === WhatsAppTemplateStatus::REJECTED
                ? mb_substr((string) ($remote['rejected_reason'] ?? 'Rejected by Meta'), 0, 1000)
                : null,
            'reviewed_at' => in_array($status, [WhatsAppTemplateStatus::PENDING, WhatsAppTemplateStatus::DRAFT], true) ? $template->reviewed_at : Carbon::now(),
        ])->save();

        return $template;
    }

    /**
     * Bring in the templates Meta already approved on this number's WABA.
     * Ones EasyFlow already has are left alone, and ones it could not send
     * correctly are reported instead of imported.
     *
     * @return array{imported: int, skipped: array<int, string>}
     *
     * @throws RequestException|ConnectionException
     */
    public function importApproved(WhatsAppAccount $account): array
    {
        $existing = WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_account_id', $account->id)
            ->get(['id', 'name', 'language', 'meta_template_id']);
        $ids = $existing->pluck('meta_template_id')->filter()->flip();
        $keys = $existing->map(fn (WhatsAppTemplate $t): string => self::metaName($t->name).'|'.$t->language)->flip();

        $imported = 0;
        $skipped = [];

        foreach (WhatsAppCloudClient::forToken($account->access_token)->approvedTemplates($account->waba_id) as $remote) {
            $name = (string) ($remote['name'] ?? '');
            $language = (string) ($remote['language'] ?? '');

            if (($remote['status'] ?? null) !== 'APPROVED' || $ids->has((string) $remote['id']) || $keys->has($name.'|'.$language)) {
                continue;
            }

            $content = $this->contentFromMeta($remote);

            if ($content === null) {
                $skipped[] = $name;

                continue;
            }

            WhatsAppTemplate::withoutGlobalScopes()->firstOrCreate(
                ['whatsapp_account_id' => $account->id, 'name' => $name, 'language' => $language],
                [
                    'business_id' => $account->business_id,
                    'meta_template_id' => (string) $remote['id'],
                    'status' => WhatsAppTemplateStatus::APPROVED,
                    'reviewed_at' => Carbon::now(),
                    ...$content,
                ],
            );
            $imported++;
        }

        return ['imported' => $imported, 'skipped' => array_values(array_unique($skipped))];
    }

    /**
     * Our fields from a Meta template, or null when a send would go wrong:
     * Meta's variables do not say which order field they stand for, and
     * media headers, links and other formats have no place here.
     *
     * @param  array<string, mixed>  $remote
     * @return array<string, mixed>|null
     */
    private function contentFromMeta(array $remote): ?array
    {
        $category = WhatsAppTemplateCategory::tryFrom(strtolower((string) ($remote['category'] ?? '')));

        if ($category === null) {
            return null;
        }

        $content = ['category' => $category, 'header_type' => null, 'header_text' => null, 'body' => '', 'footer' => null, 'buttons' => []];

        foreach ($remote['components'] ?? [] as $component) {
            $type = strtoupper((string) ($component['type'] ?? ''));
            $text = (string) ($component['text'] ?? '');

            if (str_contains($text, '{{')) {
                return null;
            }

            if ($type === 'HEADER' && ($component['format'] ?? null) === 'TEXT') {
                $content['header_type'] = 'text';
                $content['header_text'] = $text;
            } elseif ($type === 'BODY') {
                $content['body'] = $text;
            } elseif ($type === 'FOOTER') {
                $content['footer'] = $text;
            } elseif ($type === 'BUTTONS') {
                $buttons = $component['buttons'] ?? [];

                if (count($buttons) > 3 || array_diff(array_column($buttons, 'type'), ['QUICK_REPLY']) !== []) {
                    return null;
                }

                $content['buttons'] = array_map(fn (array $b): array => [
                    'type' => 'quick_reply',
                    'text' => (string) $b['text'],
                    'payload' => 'button_'.substr(md5((string) $b['text']), 0, 6),
                ], $buttons);
            } else {
                return null;
            }
        }

        return $content['body'] !== '' ? $content : null;
    }

    /**
     * Submit (or resubmit after an edit) to Meta. Status becomes PENDING
     * until the template-status webhook says otherwise.
     *
     * @throws RequestException|ConnectionException
     */
    public function submit(WhatsAppTemplate $template): WhatsAppTemplate
    {
        $account = $template->account()->withoutGlobalScopes()->firstOrFail();
        $client = WhatsAppCloudClient::forToken($account->access_token);
        $components = $this->metaComponents($template);

        if ($template->meta_template_id) {
            $client->updateTemplate($template->meta_template_id, [
                'category' => strtoupper($template->category->value),
                'components' => $components,
            ]);
        } else {
            $result = $client->createTemplate($account->waba_id, [
                'name' => self::metaName($template->name),
                'language' => $template->language,
                'category' => strtoupper($template->category->value),
                'allow_category_change' => true,
                'components' => $components,
            ]);

            $template->meta_template_id = $result['id'];

            // Meta sometimes approves instantly.
            if (isset($result['status']) && strtoupper($result['status']) === 'APPROVED') {
                $template->status = WhatsAppTemplateStatus::APPROVED;
                $template->reviewed_at = Carbon::now();
            }
        }

        if ($template->status !== WhatsAppTemplateStatus::APPROVED) {
            $template->status = WhatsAppTemplateStatus::PENDING;
        }

        $template->rejection_reason = null;
        $template->submitted_at = Carbon::now();
        $template->save();

        return $template;
    }
}
