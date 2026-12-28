<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\UserRole;
use App\Enums\WhatsAppTemplateCategory;
use App\Enums\WhatsAppTemplateStatus;
use App\Models\Order;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Who reads and answers which customer chat (PRD 13.12), and what the
 * inbox shows of it.
 *
 * The admin and the account manager see every chat of the business. A
 * confirmation agent sees the customers of the orders assigned to them.
 */
class WhatsAppInbox
{
    public const ROLES = [UserRole::ADMIN, UserRole::ACCOUNT_MANAGER, UserRole::CONFIRMATION_AGENT];

    /** How many recent chats a search by name looks through: names are encrypted. */
    private const SEARCH_DEPTH = 500;

    public function __construct(
        private readonly WhatsAppTemplateService $templates,
        private readonly WhatsAppOptoutService $optouts,
    ) {}

    public function uses(User $user): bool
    {
        return $user->business_id !== null && in_array($user->role, self::ROLES, true);
    }

    /**
     * @return Builder<WhatsAppChat>
     */
    public function visible(User $user): Builder
    {
        return WhatsAppChat::query()
            ->where('whatsapp_chats.business_id', $user->business_id)
            ->when(! $user->role->runsBusiness(), fn (Builder $query) => $query->whereExists(
                fn ($orders) => $orders->selectRaw('1')
                    ->from('orders')
                    ->whereColumn('orders.business_id', 'whatsapp_chats.business_id')
                    ->where('orders.assigned_agent_id', $user->id)
                    ->whereNull('orders.deleted_at')
                    ->where(fn ($same) => $same
                        ->whereColumn('orders.customer_phone_hash', 'whatsapp_chats.customer_phone_hash')
                        ->orWhereColumn('orders.id', 'whatsapp_chats.order_id')),
            ));
    }

    public function canRead(User $user, WhatsAppChat $chat): bool
    {
        return $this->uses($user) && $this->visible($user)->whereKey($chat->id)->exists();
    }

    /** Chats with something nobody has read yet. */
    public function unread(User $user): int
    {
        return $this->uses($user) ? $this->visible($user)->where('unread_count', '>', 0)->count() : 0;
    }

    /**
     * The chats of the list, newest first. A customer who never wrote is
     * found by searching only: the automations write to everybody.
     *
     * @return array{chats: array<int, array<string, mixed>>, has_more: bool}
     */
    public function chats(User $user, ?string $search, bool $unreadOnly, int $limit, ?int $keep = null): array
    {
        $query = $this->visible($user)
            ->whereNotNull('last_message_at')
            ->with(['order:id,business_id,reference,customer_name,assigned_agent_id', 'account:id,display_phone_number,verified_name', 'lastMessage'])
            ->orderByDesc('last_message_at')
            ->orderByDesc('id');

        if ($search !== null) {
            $query->whereIn('id', $this->matching($user, $search));
        } else {
            $query->whereNotNull('last_inbound_at');
        }

        if ($unreadOnly) {
            // The chat being read stays in the list once read.
            $query->where(fn (Builder $query) => $query->where('unread_count', '>', 0)->when($keep, fn (Builder $query) => $query->orWhere('id', $keep)));
        }

        $chats = $query->limit($limit + 1)->get();

        return [
            'chats' => $chats->take($limit)->map(fn (WhatsAppChat $chat): array => $this->presentChat($chat))->values()->all(),
            'has_more' => $chats->count() > $limit,
        ];
    }

    /**
     * @return Collection<int, int>
     */
    private function matching(User $user, string $search): Collection
    {
        $needle = Str::lower(Str::ascii($search));
        $raw = Str::lower($search);
        $digits = preg_replace('/\D/', '', $search) ?? '';
        // "+212 6 12…" and "06 12…" are the same number.
        $digits = str_starts_with($digits, '212') ? substr($digits, 3) : ltrim($digits, '0');

        $byContent = $this->visible($user)
            ->with('order:id,business_id,customer_name')
            ->whereNotNull('last_message_at')
            ->orderByDesc('last_message_at')
            ->limit(self::SEARCH_DEPTH)
            ->get()
            ->filter(function (WhatsAppChat $chat) use ($needle, $raw, $digits): bool {
                $name = $chat->order?->customer_name.' '.$chat->customer_name;

                return ($needle !== '' && str_contains(Str::lower(Str::ascii($name)), $needle))
                    || str_contains(Str::lower($name), $raw)
                    || (strlen($digits) >= 3 && str_contains($chat->customer_phone, $digits));
            })
            ->pluck('id');

        $byReference = $this->visible($user)
            ->whereExists(fn ($orders) => $orders->selectRaw('1')
                ->from('orders')
                ->whereColumn('orders.business_id', 'whatsapp_chats.business_id')
                ->when(! $user->role->runsBusiness(), fn ($orders) => $orders->where('orders.assigned_agent_id', $user->id))
                ->where('orders.reference', 'like', '%'.addcslashes($search, '%_\\').'%')
                ->where(fn ($same) => $same
                    ->whereColumn('orders.customer_phone_hash', 'whatsapp_chats.customer_phone_hash')
                    ->orWhereColumn('orders.id', 'whatsapp_chats.order_id')))
            ->limit(self::SEARCH_DEPTH)
            ->pluck('id');

        return $byContent->concat($byReference)->unique()->values();
    }

    /**
     * This customer's orders that this person may open, latest first.
     *
     * @return Collection<int, Order>
     */
    public function orders(User $user, WhatsAppChat $chat, int $limit = 5): Collection
    {
        return Order::query()
            ->where('business_id', $chat->business_id)
            ->where(fn (Builder $query) => $query
                ->where('customer_phone_hash', $chat->customer_phone_hash)
                ->when($chat->order_id, fn (Builder $query) => $query->orWhere('id', $chat->order_id)))
            ->when(! $user->role->runsBusiness(), fn (Builder $query) => $query->where('assigned_agent_id', $user->id))
            ->latest('ordered_at')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    /**
     * The approved templates that can go to this customer now, already
     * filled in. One with variables needs an order to fill them from, and
     * an offer never goes to someone who said no to offers.
     *
     * @return Collection<int, array{template: WhatsAppTemplate, body: string}>
     */
    public function sendable(WhatsAppChat $chat, ?Order $order): Collection
    {
        $values = $order !== null ? $this->templates->valuesFor($order) : [];
        $optedOut = $this->optouts->has($chat->business_id, $chat->customer_phone_hash);

        return WhatsAppTemplate::query()
            ->where('whatsapp_account_id', $chat->whatsapp_account_id)
            ->where('status', WhatsAppTemplateStatus::APPROVED)
            ->when($optedOut, fn (Builder $query) => $query->where('category', '!=', WhatsAppTemplateCategory::MARKETING))
            ->orderBy('category', 'desc')
            ->orderBy('name')
            ->get()
            ->filter(fn (WhatsAppTemplate $template): bool => $order !== null || $template->bodyVariables() === [])
            ->map(fn (WhatsAppTemplate $template): array => [
                'template' => $template,
                'body' => $this->templates->render($template->body, $values),
            ])
            ->values();
    }

    /** Why nobody can write from this number now, or null when they can. */
    public function blocked(?WhatsAppAccount $account): ?string
    {
        if (! config('services.whatsapp.enabled', true)) {
            return (string) __('WhatsApp messages are switched off.');
        }

        return $account?->isActive() ? null : (string) __('This number is no longer connected. An admin can reconnect it in WhatsApp.');
    }

    /**
     * @return array<string, mixed>
     */
    public function presentChat(WhatsAppChat $chat): array
    {
        $last = $chat->lastMessage;

        return [
            'id' => $chat->id,
            'name' => trim((string) $chat->order?->customer_name) ?: $chat->customer_name,
            'phone' => $this->phone($chat->customer_phone),
            'number' => $chat->account?->display_phone_number,
            'unread' => $chat->unread_count,
            'last_message_at' => $chat->last_message_at?->toIso8601String(),
            'preview' => $last === null ? null : [
                'direction' => $last->direction,
                'type' => $last->type,
                'body' => $last->body === null ? null : Str::limit($last->body, 120),
                'failed' => $last->status->value === 'failed',
            ],
        ];
    }

    /**
     * @param  Collection<int, WhatsAppMessage>  $messages
     * @return array<int, array<string, mixed>>
     */
    public function presentMessages(Collection $messages): array
    {
        return $messages->map(fn (WhatsAppMessage $message): array => [
            'id' => $message->id,
            'direction' => $message->direction,
            'type' => $message->type,
            'body' => $message->body,
            'status' => $message->status->value,
            'error' => $this->problem($message->error),
            'created_at' => $message->created_at?->toIso8601String(),
            // Who spoke for the business: a person, or what sent it.
            'author' => $message->sender?->name,
            'source' => match (true) {
                $message->direction === WhatsAppMessage::INBOUND => 'customer',
                $message->sent_by !== null => 'person',
                $message->campaign_id !== null => 'campaign',
                default => 'bot',
            },
            'media' => $message->media_state === null ? null : [
                'state' => $message->media_state,
                'url' => $message->media_path !== null ? route('inbox.media', $message) : null,
                'mime' => $message->media_mime,
                'size' => $message->media_size,
                'name' => $message->media_name,
            ],
            'reply_to' => $message->replyTo === null || $message->replyTo->chat_id !== $message->chat_id ? null : [
                'id' => $message->replyTo->id,
                'direction' => $message->replyTo->direction,
                'type' => $message->replyTo->type,
                'body' => $message->replyTo->body === null ? null : Str::limit($message->replyTo->body, 160),
            ],
        ])->values()->all();
    }

    /** Why a message did not leave, in words that say what to do. */
    private function problem(?string $error): ?string
    {
        if ($error === null) {
            return null;
        }

        $code = preg_match('/^\(#(\d+)\)/', $error, $m) === 1 ? (int) $m[1] : null;

        return match (true) {
            $code === 190 => (string) __('The WhatsApp access has expired. An admin can replace the token in WhatsApp.'),
            $code === 131026 => (string) __('This phone cannot receive WhatsApp messages.'),
            $code === 131030 => (string) __('A test number only writes to phones added at Meta.'),
            $code === 131042 => (string) __('Meta asks for a payment method on the WhatsApp account.'),
            $code === 131047 => (string) __('More than 24 hours have passed since the customer last wrote. Send a template.'),
            $code !== null, str_starts_with($error, 'HTTP request returned') => (string) __('WhatsApp refused this message.').($code !== null ? " (#{$code})" : ''),
            str_starts_with($error, 'cURL error') => (string) __('WhatsApp did not answer. Try again.'),
            default => $error,
        };
    }

    /** 06… for a Moroccan number, else as WhatsApp gave it. */
    public function phone(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        if (preg_match('/^(?:212|0)?([5-7]\d{8})$/', $digits, $m) === 1) {
            return '0'.$m[1];
        }

        return $digits === '' ? $phone : '+'.$digits;
    }
}
