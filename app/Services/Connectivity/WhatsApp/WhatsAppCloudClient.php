<?php

namespace App\Services\Connectivity\WhatsApp;

use App\Support\DemoAccess;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * WhatsAppCloudClient — the single entry point for Meta's WhatsApp Cloud
 * API (Graph API). One instance per linked account: the business's own
 * token goes on every call, except the Embedded Signup code exchange,
 * which uses the platform app's id and secret.
 *
 * Docs: https://developers.facebook.com/docs/whatsapp/cloud-api
 */
class WhatsAppCloudClient
{
    public function __construct(
        protected ?string $accessToken = null,
        protected ?string $apiVersion = null,
    ) {
        $this->apiVersion ??= (string) config('services.whatsapp.api_version', 'v27.0');
    }

    public static function forToken(string $accessToken): self
    {
        return DemoAccess::matches($accessToken) ? new DemoWhatsAppClient($accessToken) : new self($accessToken);
    }

    protected function http(): PendingRequest
    {
        $request = Http::baseUrl("https://graph.facebook.com/{$this->apiVersion}")
            ->acceptJson()
            ->timeout(20);

        return $this->accessToken ? $request->withToken($this->accessToken) : $request;
    }

    /**
     * Exchange the short-lived code Embedded Signup hands the browser for
     * a business token (platform credentials, not a tenant's).
     *
     * @return array{access_token: string, token_type?: string, expires_in?: int}
     *
     * @throws RequestException|ConnectionException
     */
    public function exchangeCode(string $code): array
    {
        return (new self)->http()->get('/oauth/access_token', [
            'client_id' => config('services.whatsapp.app_id'),
            'client_secret' => config('services.whatsapp.app_secret'),
            'code' => $code,
        ])->throw()->json();
    }

    /**
     * Subscribe the platform app to the WABA so its webhooks reach us.
     *
     * @throws RequestException|ConnectionException
     */
    public function subscribeApp(string $wabaId): void
    {
        $this->http()->post("/{$wabaId}/subscribed_apps")->throw();
    }

    /**
     * Register the number for Cloud API messaging (Embedded Signup leaves
     * it unregistered). A 6-digit PIN is required; we generate one and
     * keep nothing — re-registering with a new PIN is always possible.
     *
     * @throws RequestException|ConnectionException
     */
    public function registerPhone(string $phoneNumberId, string $pin): void
    {
        $this->http()->post("/{$phoneNumberId}/register", [
            'messaging_product' => 'whatsapp',
            'pin' => $pin,
        ])->throw();
    }

    /**
     * @return array{display_phone_number?: string, verified_name?: string, quality_rating?: string, messaging_limit_tier?: string, code_verification_status?: string}
     *
     * @throws RequestException|ConnectionException
     */
    public function phoneNumber(string $phoneNumberId): array
    {
        // The limit moved to the business portfolio in v24.0, under a new
        // name; an older version refuses a field it does not know.
        $limit = version_compare(ltrim((string) $this->apiVersion, 'v'), '24.0', '>=')
            ? 'whatsapp_business_manager_messaging_limit'
            : 'messaging_limit_tier';

        $info = $this->http()->get("/{$phoneNumberId}", [
            'fields' => "display_phone_number,verified_name,quality_rating,{$limit},code_verification_status",
        ])->throw()->json();

        if (isset($info[$limit])) {
            $info['messaging_limit_tier'] = $info[$limit];
        }

        return $info;
    }

    /**
     * Submit a template for review.
     *
     * @param  array<string, mixed>  $payload  name, language, category, components
     * @return array{id: string, status?: string, category?: string}
     *
     * @throws RequestException|ConnectionException
     */
    public function createTemplate(string $wabaId, array $payload): array
    {
        return $this->http()->post("/{$wabaId}/message_templates", $payload)->throw()->json();
    }

    /**
     * Edit an existing template (puts it back in review).
     *
     * @param  array<string, mixed>  $payload  category and/or components
     *
     * @throws RequestException|ConnectionException
     */
    public function updateTemplate(string $metaTemplateId, array $payload): void
    {
        $this->http()->post("/{$metaTemplateId}", $payload)->throw();
    }

    /**
     * A template's current review status at Meta, by id.
     *
     * @return array{id?: string, status?: string, rejected_reason?: string, name?: string, language?: string}
     *
     * @throws RequestException|ConnectionException
     */
    public function template(string $metaTemplateId): array
    {
        return $this->http()->get("/{$metaTemplateId}", ['fields' => 'name,language,status,rejected_reason'])->throw()->json();
    }

    /**
     * Templates of a WABA, optionally one name only.
     *
     * @return array<int, array{id: string, name: string, language: string, status: string, rejected_reason?: string}>
     *
     * @throws RequestException|ConnectionException
     */
    public function templates(string $wabaId, ?string $name = null): array
    {
        return $this->http()->get("/{$wabaId}/message_templates", array_filter([
            'fields' => 'name,language,status,rejected_reason',
            'name' => $name,
            'limit' => 100,
        ]))->throw()->json('data') ?? [];
    }

    /**
     * Every approved template of a WABA with its content, page by page.
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws RequestException|ConnectionException
     */
    public function approvedTemplates(string $wabaId): array
    {
        $templates = [];
        $after = null;

        // Meta caps a WABA at a few thousand templates; the bound only
        // guards against a cursor that never ends.
        for ($page = 0; $page < 60; $page++) {
            $response = $this->http()->get("/{$wabaId}/message_templates", array_filter([
                'fields' => 'id,name,language,status,category,components',
                'status' => 'APPROVED',
                'limit' => 100,
                'after' => $after,
            ]))->throw();

            array_push($templates, ...($response->json('data') ?? []));
            $after = $response->json('paging.cursors.after');

            if (! $response->json('paging.next') || ! $after) {
                break;
            }
        }

        return $templates;
    }

    /**
     * @throws RequestException|ConnectionException
     */
    public function deleteTemplate(string $wabaId, string $name): void
    {
        $this->http()->delete("/{$wabaId}/message_templates", ['name' => $name])->throw();
    }

    /**
     * Send any message payload; returns Meta's message id.
     *
     * @param  array<string, mixed>  $message  The body minus messaging_product/to.
     *
     * @throws RequestException|ConnectionException
     */
    public function sendMessage(string $phoneNumberId, string $to, array $message): string
    {
        $response = $this->http()->post("/{$phoneNumberId}/messages", [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            ...$message,
        ])->throw()->json();

        return (string) ($response['messages'][0]['id'] ?? '');
    }

    /**
     * @param  array<int, array<string, mixed>>  $components
     *
     * @throws RequestException|ConnectionException
     */
    public function sendTemplate(string $phoneNumberId, string $to, string $name, string $language, array $components): string
    {
        return $this->sendMessage($phoneNumberId, $to, [
            'type' => 'template',
            'template' => [
                'name' => $name,
                'language' => ['code' => $language],
                'components' => $components,
            ],
        ]);
    }

    /**
     * @throws RequestException|ConnectionException
     */
    public function sendText(string $phoneNumberId, string $to, string $body): string
    {
        return $this->sendMessage($phoneNumberId, $to, [
            'type' => 'text',
            'text' => ['preview_url' => false, 'body' => $body],
        ]);
    }

    /**
     * A photo already uploaded with uploadMedia().
     *
     * @throws RequestException|ConnectionException
     */
    public function sendImage(string $phoneNumberId, string $to, string $mediaId, ?string $caption): string
    {
        return $this->sendMessage($phoneNumberId, $to, [
            'type' => 'image',
            'image' => array_filter(['id' => $mediaId, 'caption' => $caption]),
        ]);
    }

    /**
     * Hand Meta a file to send; returns its media id.
     *
     * @throws RequestException|ConnectionException
     */
    public function uploadMedia(string $phoneNumberId, string $contents, string $mime): string
    {
        $extension = $mime === 'image/png' ? 'png' : 'jpg';

        $id = (string) $this->http()
            ->attach('file', $contents, "photo.{$extension}", ['Content-Type' => $mime])
            ->post("/{$phoneNumberId}/media", ['messaging_product' => 'whatsapp', 'type' => $mime])
            ->throw()
            ->json('id');

        return $id !== '' ? $id : throw new RuntimeException('Meta did not accept the photo.');
    }

    /**
     * Where a customer's file can be downloaded, for the next five minutes.
     *
     * @return array{url?: string, mime_type?: string, file_size?: int}
     *
     * @throws RequestException|ConnectionException
     */
    public function media(string $mediaId): array
    {
        return $this->http()->get("/{$mediaId}")->throw()->json();
    }

    /**
     * Save a file from the address media() gave. The token goes along, so
     * only to Meta's own hosts.
     *
     * @throws RequestException|ConnectionException
     */
    public function download(string $url, string $to): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || preg_match('/(^|\.)(fbsbx\.com|facebook\.com|fbcdn\.net|whatsapp\.net)$/', $host) !== 1) {
            throw new RuntimeException('Unexpected WhatsApp media address.');
        }

        Http::withToken((string) $this->accessToken)->timeout(40)->sink($to)->get($url)->throw();
    }

    /**
     * An interactive list (up to 10 rows), used for the cancel-reason
     * picker. Only valid inside a 24h customer-service window, which a
     * button tap has just opened.
     *
     * @param  array<int, array{id: string, title: string, description?: string}>  $rows
     *
     * @throws RequestException|ConnectionException
     */
    public function sendList(string $phoneNumberId, string $to, string $body, string $buttonLabel, array $rows): string
    {
        return $this->sendMessage($phoneNumberId, $to, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'list',
                'body' => ['text' => $body],
                'action' => [
                    'button' => mb_substr($buttonLabel, 0, 20),
                    'sections' => [['rows' => array_map(fn (array $row): array => [
                        'id' => $row['id'],
                        'title' => mb_substr($row['title'], 0, 24),
                        ...(isset($row['description']) ? ['description' => mb_substr($row['description'], 0, 72)] : []),
                    ], array_slice($rows, 0, 10))]],
                ],
            ],
        ]);
    }

    /**
     * Up to three reply buttons under a free text.
     *
     * @param  array<int, array{payload: string, text: string}>  $buttons
     *
     * @throws RequestException|ConnectionException
     */
    public function sendButtons(string $phoneNumberId, string $to, string $body, array $buttons): string
    {
        return $this->sendMessage($phoneNumberId, $to, [
            'type' => 'interactive',
            'interactive' => [
                'type' => 'button',
                'body' => ['text' => $body],
                'action' => ['buttons' => array_map(fn (array $button): array => [
                    'type' => 'reply',
                    'reply' => ['id' => $button['payload'], 'title' => mb_substr($button['text'], 0, 20)],
                ], array_slice($buttons, 0, 3))],
            ],
        ]);
    }

    /**
     * Mark an inbound message as read (shows the blue ticks to the customer).
     * Failures are ignored by callers: it is cosmetic.
     *
     * @throws RequestException|ConnectionException
     */
    public function markRead(string $phoneNumberId, string $metaMessageId): void
    {
        $this->http()->post("/{$phoneNumberId}/messages", [
            'messaging_product' => 'whatsapp',
            'status' => 'read',
            'message_id' => $metaMessageId,
        ])->throw();
    }

    /**
     * The E.164 digits Meta expects as a recipient, from a Moroccan local
     * number (06… → 2126…) or an already international one.
     */
    public static function recipient(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        if (strlen($digits) === 10 && str_starts_with($digits, '0')) {
            return '212'.substr($digits, 1);
        }

        if (strlen($digits) === 9 && in_array($digits[0], ['6', '7', '5'], true)) {
            return '212'.$digits;
        }

        return $digits;
    }
}
