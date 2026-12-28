<?php

namespace App\Http\Controllers\Inbox;

use App\Http\Controllers\Controller;
use App\Jobs\WhatsApp\FetchWhatsAppMediaJob;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use App\Services\Operations\Messages\MessageImage;
use App\Services\Operations\WhatsApp\WhatsAppChats;
use App\Services\Operations\WhatsApp\WhatsAppInbox;
use App\Services\Operations\WhatsApp\WhatsAppMediaStore;
use App\Services\Operations\WhatsApp\WhatsAppMessenger;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The inbox: customers' WhatsApp chats, read and answered by the team
 * (PRD 13.12). One Inertia page, then JSON, like the team's Messages:
 * the page asks every few seconds for what is new. GET and POST only, the
 * host refuses the others.
 */
class InboxController extends Controller
{
    /** Messages loaded at a time; older ones come as the reader scrolls up. */
    private const PAGE = 40;

    private const LIST = 60;

    private const LIST_MAX = 480;

    /** WhatsApp's own limit for a text, and for a photo's caption. */
    private const MAX_LENGTH = 4096;

    private const MAX_CAPTION = 1024;

    public function __construct(
        private readonly WhatsAppInbox $inbox,
        private readonly WhatsAppChats $chats,
        private readonly WhatsAppMessenger $messenger,
        private readonly WhatsAppMediaStore $media,
        private readonly MessageImage $images,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $numbers = WhatsAppAccount::where('business_id', $user->business_id)->count();

        return Inertia::render('inbox/index', [
            ...$this->inbox->chats($user, null, false, self::LIST),
            'numbers' => $numbers,
            'managesWhatsapp' => $user->can('manage-users'),
            'limits' => [
                'imageBytes' => MessageImage::MAX_KILOBYTES * 1024,
                'imageSide' => MessageImage::MAX_SIDE,
                'length' => self::MAX_LENGTH,
                'caption' => self::MAX_CAPTION,
                'page' => self::LIST,
            ],
            'openChat' => $this->wanted($request, $user),
        ]);
    }

    /** The chat a link from elsewhere asks for: ?chat= or ?order=. */
    private function wanted(Request $request, User $user): ?int
    {
        if ($request->integer('chat')) {
            return $this->inbox->visible($user)->whereKey($request->integer('chat'))->value('id');
        }

        $order = $request->integer('order')
            ? Order::where('business_id', $user->business_id)->find($request->integer('order'))
            : null;

        return $order === null ? null : $this->inbox->visible($user)
            ->where(fn (Builder $query) => $query
                ->where('order_id', $order->id)
                ->orWhereHas('messages', fn (Builder $query) => $query->where('order_id', $order->id))
                ->when($order->customer_phone_hash, fn (Builder $query) => $query->orWhere('customer_phone_hash', $order->customer_phone_hash)))
            ->orderByDesc('last_message_at')
            ->value('id');
    }

    /**
     * What is new since the page last asked: the list, and in the open
     * chat the messages that arrived or changed.
     */
    public function feed(Request $request): JsonResponse
    {
        $user = $request->user();
        $now = now();
        $chat = $request->integer('chat')
            ? $this->inbox->visible($user)->find($request->integer('chat'))
            : null;
        $thread = null;

        if ($chat !== null) {
            $since = $this->since($request);

            // The person is looking at it: what arrived is read.
            if ($request->boolean('seen') && $chat->unread_count > 0) {
                $chat->forceFill(['unread_count' => 0])->save();
            }

            $thread = [
                ...$this->state($chat, $user),
                'messages' => $this->inbox->presentMessages($chat->messages()
                    ->with(['sender:id,name', 'replyTo'])
                    ->where(fn (Builder $query) => $query
                        ->where('id', '>', $request->integer('after'))
                        // Delivered, read, or its photo arrived.
                        ->when($since, fn (Builder $query) => $query->orWhere('updated_at', '>=', $since)))
                    ->orderBy('id')
                    ->limit(100)
                    ->get()),
            ];
        }

        return response()->json([
            ...$this->inbox->chats(
                $user,
                $request->string('search')->trim()->limit(80, '')->toString() ?: null,
                $request->boolean('unread'),
                min(max($request->integer('limit') ?: self::LIST, self::LIST), self::LIST_MAX),
                $chat?->id,
            ),
            'thread' => $thread,
            'unread' => $this->inbox->unread($user),
            'now' => $now->toIso8601String(),
        ]);
    }

    /** One chat: its latest messages, or the ones before `before`. */
    public function thread(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $user = $this->reader($request, $chat);
        $before = $request->integer('before');
        $now = now();

        $messages = $chat->messages()
            ->with(['sender:id,name', 'replyTo'])
            ->when($before, fn (Builder $query) => $query->where('id', '<', $before))
            ->orderByDesc('id')
            ->limit(self::PAGE + 1)
            ->get();

        $hasMore = $messages->count() > self::PAGE;
        $messages = $messages->take(self::PAGE)->reverse()->values();
        $firstUnread = null;

        if (! $before && $chat->unread_count > 0) {
            $firstUnread = $chat->messages()
                ->where('direction', WhatsAppMessage::INBOUND)
                ->orderByDesc('id')
                ->limit($chat->unread_count)
                ->pluck('id')
                ->min();

            $chat->forceFill(['unread_count' => 0])->save();
        }

        return response()->json([
            ...$this->state($chat, $user),
            'messages' => $this->inbox->presentMessages($messages),
            'has_more' => $hasMore,
            'first_unread_id' => $firstUnread,
            'unread' => $this->inbox->unread($user),
            'now' => $now->toIso8601String(),
        ]);
    }

    /** A text or one photo, within 24 hours of the customer's last message. */
    public function send(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $user = $this->reader($request, $chat);
        $account = $this->sender($chat);
        $tooLarge = __('This photo is too large. The limit is :size MB.', ['size' => MessageImage::MAX_KILOBYTES / 1024]);

        $request->validate([
            'key' => ['required', 'string', 'max:64'],
            'body' => ['nullable', 'string', 'max:'.($request->hasFile('image') ? self::MAX_CAPTION : self::MAX_LENGTH)],
            'image' => ['nullable', 'file', 'max:'.MessageImage::MAX_KILOBYTES, 'mimes:jpg,jpeg,png'],
        ], [
            'image.max' => $tooLarge,
            'image.uploaded' => $tooLarge,
            'image.mimes' => __('Only photos (JPG, PNG).'),
        ]);

        $body = trim($request->string('body')->toString());
        $file = $request->file('image');

        if ($body === '' && $file === null) {
            throw ValidationException::withMessages(['body' => __('Write a message or add a photo.')]);
        }

        if ($chat->windowUntil() === null) {
            throw ValidationException::withMessages(['body' => __('More than 24 hours have passed since the customer last wrote. Send a template.')]);
        }

        return $this->once($request, $chat, function () use ($chat, $account, $file, $body, $user): WhatsAppMessage {
            if ($file === null) {
                return $this->messenger->sendText($account, null, $chat->customer_phone, $body, sentBy: $user->id);
            }

            $image = $this->images->store($file, $chat->business_id, 'whatsapp');

            return $this->messenger->sendPhoto($chat, $account, [
                'path' => $image['image_path'],
                'mime' => $image['image_mime'],
                'size' => $image['image_size'],
            ], $body === '' ? null : $body, $user->id);
        });
    }

    /** The templates that can go to this customer, as they would read. */
    public function templates(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $user = $this->reader($request, $chat);
        $order = $this->inbox->orders($user, $chat, 1)->first();

        return response()->json([
            'order' => $order === null ? null : ($order->reference ?? '#'.$order->id),
            'templates' => $this->inbox->sendable($chat, $order)->map(fn (array $row): array => [
                'id' => $row['template']->id,
                'name' => $row['template']->name,
                'language' => $row['template']->language,
                'category' => $row['template']->category->value,
                'body' => $row['body'],
                'buttons' => array_values(array_filter(array_column($row['template']->buttons ?? [], 'text'))),
            ]),
        ]);
    }

    public function sendTemplate(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $user = $this->reader($request, $chat);
        $account = $this->sender($chat);

        $request->validate(['key' => ['required', 'string', 'max:64'], 'template_id' => ['required', 'integer']]);

        $order = $this->inbox->orders($user, $chat, 1)->first();
        $row = $this->inbox->sendable($chat, $order)->first(fn (array $row): bool => $row['template']->id === $request->integer('template_id'));

        if ($row === null) {
            throw ValidationException::withMessages(['template_id' => __('This template cannot be sent to this customer.')]);
        }

        return $this->once($request, $chat, fn (): WhatsAppMessage => $this->messenger->sendChatTemplate($chat, $account, $row['template'], $order, $user->id));
    }

    /** Stop the automatic answers in this chat, or let them start again. */
    public function bot(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $user = $this->reader($request, $chat);
        $request->validate(['paused' => ['required', 'boolean']]);
        $this->chats->pauseBot($chat, $request->boolean('paused'));

        return response()->json($this->state($chat, $user));
    }

    public function markUnread(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $user = $this->reader($request, $chat);
        $chat->forceFill(['unread_count' => max(1, $chat->unread_count)])->save();

        return response()->json(['unread' => $this->inbox->unread($user)]);
    }

    /** The count beside the menu link. */
    public function unread(Request $request): JsonResponse
    {
        return response()->json(['unread' => $this->inbox->unread($request->user())]);
    }

    /** A photo, a voice message or a file, for whoever may read the chat. */
    public function media(Request $request, WhatsAppMessage $message): BinaryFileResponse
    {
        $this->reader($request, $message->chat);

        $disk = Storage::disk(WhatsAppMediaStore::DISK);
        abort_if($message->media_path === null || ! $disk->exists($message->media_path), 404);

        $path = $disk->path($message->media_path);
        $headers = [
            // Only this person's browser may keep it.
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ];

        // A customer can send any file. Photos, sound and video open here;
        // the rest is only ever downloaded.
        if ($request->boolean('download') || ! $this->media->opensInline($message)) {
            $extension = pathinfo($message->media_path, PATHINFO_EXTENSION);
            $name = trim((string) preg_replace('/[\/\\\\%\x00-\x1F\x7F]+/u', '-', (string) $message->media_name));

            return response()->download($path, $name !== '' ? $name : "whatsapp-{$message->id}.{$extension}", [...$headers, 'Content-Type' => 'application/octet-stream']);
        }

        return response()->file($path, [...$headers, 'Content-Type' => (string) $message->media_mime]);
    }

    /** Ask Meta again for a file that did not arrive. */
    public function fetchMedia(Request $request, WhatsAppMessage $message): JsonResponse
    {
        $this->reader($request, $message->chat);

        if ($message->media_state === WhatsAppMessage::MEDIA_FAILED && $message->media_id !== null) {
            $message->forceFill(['media_state' => WhatsAppMessage::MEDIA_PENDING])->save();
            FetchWhatsAppMediaJob::dispatch($message->id);
        }

        return response()->json(['message' => $this->inbox->presentMessages(collect([$message->refresh()->load(['sender:id,name', 'replyTo'])]))[0]]);
    }

    private function reader(Request $request, ?WhatsAppChat $chat): User
    {
        $user = $request->user();
        // Not "forbidden": whether the chat exists is not theirs to know.
        abort_if($chat === null || ! $this->inbox->canRead($user, $chat), 404);

        return $user;
    }

    private function sender(WhatsAppChat $chat): WhatsAppAccount
    {
        $account = $chat->account;
        $reason = $this->inbox->blocked($account);

        if ($account === null || $reason !== null) {
            throw ValidationException::withMessages(['body' => (string) $reason]);
        }

        return $account;
    }

    /**
     * Send once per key: when the connection drops, the page sends the
     * same message again without knowing whether the first one left.
     *
     * @param  Closure(): WhatsAppMessage  $send
     */
    private function once(Request $request, WhatsAppChat $chat, Closure $send): JsonResponse
    {
        $user = $request->user();
        $key = "inbox-send:{$user->id}:{$chat->id}:".hash('sha256', $request->string('key')->toString());

        if (! Cache::add($key, 0, now()->addMinutes(30))) {
            $message = $chat->messages()->find((int) Cache::get($key));
            abort_if($message === null, 409, __('This message is already on its way.'));
        } else {
            try {
                $message = $send();
            } catch (\Throwable $e) {
                Cache::forget($key);

                throw $e;
            }

            Cache::put($key, $message->id, now()->addMinutes(30));
            $chat->refresh();

            if ($message->error === null) {
                $this->chats->answered($chat);
            }
        }

        return response()->json([
            ...$this->state($chat, $user),
            'message' => $this->inbox->presentMessages(collect([$message->load(['sender:id,name', 'replyTo'])]))[0],
        ]);
    }

    /**
     * The open chat, apart from its messages.
     *
     * @return array<string, mixed>
     */
    private function state(WhatsAppChat $chat, User $user): array
    {
        $chat->loadMissing(['order', 'account', 'lastMessage']);

        return [
            'chat' => $this->inbox->presentChat($chat),
            'window_until' => $chat->windowUntil()?->toIso8601String(),
            'blocked' => $this->inbox->blocked($chat->account),
            'bot_paused' => $chat->botPaused(),
            'orders' => $this->inbox->orders($user, $chat)->map(fn (Order $order): array => [
                'id' => $order->id,
                'reference' => $order->reference ?? '#'.$order->id,
                'total' => (float) $order->total_amount,
                'city' => $order->customer_city,
                'confirmation_status' => $order->confirmation_status->value,
                'delivery_status' => $order->delivery_status?->value,
            ])->values()->all(),
        ];
    }

    private function since(Request $request): ?Carbon
    {
        try {
            $value = $request->string('since')->toString();

            // A second of slack: two clocks never tick together.
            return $value === '' ? null : Carbon::parse($value)->subSecond();
        } catch (\Throwable) {
            return null;
        }
    }
}
