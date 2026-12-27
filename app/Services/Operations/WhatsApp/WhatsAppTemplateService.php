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
 * ready-made templates every linked number starts with.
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
        'city' => 'Casablanca',
        'courier' => 'Ozon Express',
        'tracking_number' => 'OZ123456789',
    ];

    /**
     * Create the starter templates as drafts on a freshly linked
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
        $utility = WhatsAppTemplateCategory::UTILITY;
        $marketing = WhatsAppTemplateCategory::MARKETING;
        $decide = ['Confirmer' => 'confirm', 'Modifier' => 'edit', 'Annuler' => 'cancel'];

        $rows = [
            ['order_confirmation', $utility, "Bonjour {{customer_name}}, merci pour votre commande {{order_reference}} chez {{store_name}} : {{qty}} × {{product}} pour {{total}}, à livrer à {{city}}.\n\nMerci de confirmer pour que nous puissions l'expédier.", $decide, 'Paiement à la livraison'],
            ['confirmation_reminder', $utility, "Bonjour {{customer_name}}, votre commande {{order_reference}} ({{product}}, {{total}}) attend toujours votre confirmation.\n\nUn seul clic suffit pour que nous l'expédiions.", $decide, 'Paiement à la livraison'],
            ['no_answer_followup', $utility, "Bonjour {{customer_name}}, nous avons essayé de vous appeler pour votre commande {{order_reference}} : {{product}}, {{total}}.\n\nQue souhaitez-vous faire ?", ['Confirmer' => 'confirm', 'Me rappeler plus tard' => 'call_later', 'Annuler' => 'cancel']],
            ['vip_confirmation', $utility, 'Ravi de vous revoir {{customer_name}} ! Votre commande {{order_reference}} est prête : {{product}}, {{total}}. On vous l\'envoie ?', $decide],
            ['order_confirmed', $utility, 'Merci {{customer_name}}, votre commande {{order_reference}} est confirmée. Nous la préparons et le livreur vous appellera avant de passer. Pensez à préparer {{total}} en espèces.'],
            ['address_request', $utility, "Bonjour {{customer_name}}, il nous manque votre adresse complète pour livrer la commande {{order_reference}}.\n\nRépondez à ce message avec la rue, le quartier et la ville, ou envoyez votre position."],
            ['order_shipped', $utility, 'Bonjour {{customer_name}}, votre commande {{order_reference}} est partie avec {{courier}}. Numéro de suivi : {{tracking_number}}. Le livreur vous appellera à son arrivée.'],
            ['delivery_today', $utility, "Bonjour {{customer_name}}, votre commande {{order_reference}} arrive aujourd'hui. Préparez {{total}} et gardez votre téléphone allumé, s'il vous plaît.", ['Je suis disponible' => 'available', 'Reporter' => 'postpone']],
            ['delivery_failed', $utility, "Bonjour {{customer_name}}, le livreur n'a pas pu vous remettre la commande {{order_reference}}.\n\nQuand peut-il repasser ?", ['Demain' => 'tomorrow', 'Un autre jour' => 'other_day', 'Annuler' => 'delivery_cancel']],
            ['delivery_delayed', $utility, 'Bonjour {{customer_name}}, la livraison de votre commande {{order_reference}} prend plus de temps que prévu. Toutes nos excuses : nous relançons le transporteur et vous tenons au courant.'],
            ['order_refused', $utility, "Bonjour {{customer_name}}, votre commande {{order_reference}} nous revient.\n\nPouvez-vous nous dire pourquoi ? Votre réponse nous aide à nous améliorer.", ['Le produit' => 'refusal_product', 'Le prix' => 'refusal_price', 'Le délai' => 'refusal_delay']],
            ['order_delivered', $utility, "Merci {{customer_name}} ! Votre commande {{order_reference}} a bien été livrée.\n\nSi quelque chose ne va pas, dites-le-nous d'abord : nous trouverons une solution.", ["J'ai un problème" => 'problem']],
            ['review_request', $marketing, 'Bonjour {{customer_name}}, êtes-vous satisfait de votre commande {{order_reference}} ({{product}}) ? Votre avis compte pour nous.', ['Très satisfait' => 'rate_good', 'Pas satisfait' => 'rate_bad']],
            ['cross_sell', $marketing, 'Bonjour {{customer_name}}, vous avez aimé {{product}} ? {{store_name}} a d\'autres produits qui vont bien avec. Envie de les voir ?', ['Voir les produits' => 'products', 'Parler à un conseiller' => 'agent'], 'Répondez STOP pour ne plus recevoir nos offres'],
            ['reorder_reminder', $marketing, 'Bonjour {{customer_name}}, il est peut-être temps de refaire le plein de {{product}}. {{store_name}} peut vous le renvoyer rapidement.', ['Commander à nouveau' => 'agent', 'Voir les produits' => 'products'], 'Répondez STOP pour ne plus recevoir nos offres'],
        ];

        return array_map(fn (array $row): array => [
            'name' => $row[0],
            'language' => 'fr',
            'category' => $row[1],
            'header_type' => null,
            'header_text' => null,
            'body' => $row[2],
            'footer' => $row[4] ?? null,
            'buttons' => array_map(
                fn (string $text, string $payload): array => ['type' => 'quick_reply', 'text' => $text, 'payload' => $payload],
                array_keys($row[3] ?? []),
                array_values($row[3] ?? []),
            ),
        ], $rows);
    }

    /**
     * The values a template's variables take for this order.
     *
     * @return array<string, string>
     */
    public function valuesFor(Order $order): array
    {
        $order->loadMissing(['items', 'store', 'deliveryAccount.courier']);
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
            'city' => (string) $order->customer_city,
            'courier' => $order->deliveryAccount->courier->name ?? 'notre transporteur',
            'tracking_number' => trim((string) $order->courier_tracking_number) ?: 'bientôt disponible',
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
            ...$template->verdict($status),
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
     * A draft with the same content, under the first free name.
     */
    public function duplicate(WhatsAppTemplate $template): WhatsAppTemplate
    {
        $taken = WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_account_id', $template->whatsapp_account_id)
            ->where('language', $template->language)
            ->pluck('name')
            ->map(fn (string $name): string => self::metaName($name))
            ->flip();

        $base = mb_substr(self::metaName($template->name), 0, 110).'_copy';
        $name = $base;

        for ($n = 2; $taken->has($name); $n++) {
            $name = $base.'_'.$n;
        }

        return WhatsAppTemplate::create([
            ...$template->only(['business_id', 'whatsapp_account_id', 'language', 'category', 'header_type', 'header_text', 'body', 'footer', 'buttons']),
            'name' => $name,
            'status' => WhatsAppTemplateStatus::DRAFT,
        ]);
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
        $template->paused_at = null;
        $template->submitted_at = Carbon::now();
        $template->save();

        return $template;
    }
}
