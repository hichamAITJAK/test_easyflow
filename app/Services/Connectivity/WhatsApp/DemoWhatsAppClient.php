<?php

namespace App\Services\Connectivity\WhatsApp;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * A demo number's client (see DemoAccess): every call gets the answer
 * Meta gives when all goes well, and nothing is ever sent.
 */
class DemoWhatsAppClient extends WhatsAppCloudClient
{
    protected function http(): PendingRequest
    {
        return Http::baseUrl('https://demo.invalid')
            ->acceptJson()
            ->stub(fn (Request $request): PromiseInterface => Http::response($this->answer($request)));
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(Request $request): array
    {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $id = strtolower((string) Str::ulid());

        if ($request->method() === 'GET') {
            return match (true) {
                str_ends_with($path, '/message_templates') => ['data' => []],
                str_contains($request->url(), 'display_phone_number') => ['quality_rating' => 'GREEN', 'code_verification_status' => 'VERIFIED'],
                default => ['status' => 'APPROVED'],
            };
        }

        return match (true) {
            str_ends_with($path, '/messages') => ['messages' => [['id' => "wamid.demo.{$id}"]]],
            str_ends_with($path, '/message_templates') => ['id' => "demo-{$id}", 'status' => 'APPROVED'],
            str_ends_with($path, '/media') => ['id' => "demo-{$id}"],
            default => ['success' => true],
        };
    }
}
