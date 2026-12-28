<?php

namespace App\Services\Operations\WhatsApp;

use App\Models\WhatsAppMessage;
use App\Services\Connectivity\WhatsApp\WhatsAppCloudClient;
use Illuminate\Http\File as HttpFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The photos, voice messages and files of the inbox, on the private disk.
 * Meta keeps a customer's file for a few days only, so it is copied here.
 */
class WhatsAppMediaStore
{
    public const DISK = 'local';

    /** Message types that carry a file. */
    public const TYPES = ['image', 'audio', 'voice', 'video', 'document', 'sticker'];

    /** Larger than any photo, voice message or video Meta takes. */
    public const MAX_BYTES = 25 * 1024 * 1024;

    /** What the browser may show in the page; the rest is downloaded. */
    private const INLINE = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'audio/ogg' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/aac' => 'aac',
        'audio/amr' => 'amr',
        'video/mp4' => 'mp4',
        'video/3gpp' => '3gp',
    ];

    /** Copy the message's file from Meta. */
    public function fetch(WhatsAppMessage $message): void
    {
        if ($message->media_id === null || $message->media_path !== null) {
            return;
        }

        $account = $message->account()->withoutGlobalScopes()->firstOrFail();
        $client = WhatsAppCloudClient::forToken($account->access_token);
        $media = $client->media($message->media_id);

        if ((int) ($media['file_size'] ?? 0) > self::MAX_BYTES) {
            throw new RuntimeException('WhatsApp media is too large.');
        }

        $mime = $this->mime((string) ($media['mime_type'] ?? $message->media_mime));
        $path = "whatsapp/{$message->business_id}/".Str::uuid().'.'.(self::INLINE[$mime] ?? 'bin');
        $disk = Storage::disk(self::DISK);
        $temporary = (string) tempnam(sys_get_temp_dir(), 'wa');

        try {
            $client->download((string) ($media['url'] ?? ''), $temporary);
            $size = (int) filesize($temporary);

            if ($size === 0 || $size > self::MAX_BYTES) {
                throw new RuntimeException('WhatsApp media is empty or too large.');
            }

            if ($disk->putFileAs(dirname($path), new HttpFile($temporary), basename($path)) === false) {
                throw new RuntimeException('WhatsApp media could not be saved.');
            }
        } finally {
            File::delete($temporary);
        }

        $message->forceFill([
            'media_path' => $path,
            'media_mime' => $mime,
            'media_size' => $size,
            'media_state' => WhatsAppMessage::MEDIA_READY,
        ])->save();
    }

    /** Only known types open in the page: a customer's file is never run. */
    public function opensInline(WhatsAppMessage $message): bool
    {
        return isset(self::INLINE[$message->media_mime]);
    }

    /**
     * @param  list<string>  $paths
     */
    public function delete(array $paths): void
    {
        if ($paths !== []) {
            Storage::disk(self::DISK)->delete($paths);
        }
    }

    /** "audio/ogg; codecs=opus" is "audio/ogg". */
    private function mime(string $value): string
    {
        return mb_substr(strtolower(trim(explode(';', $value)[0])), 0, 100) ?: 'application/octet-stream';
    }
}
