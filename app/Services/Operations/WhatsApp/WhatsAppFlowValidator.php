<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Enums\UserRole;
use App\Enums\WhatsAppAutomationTrigger;
use App\Models\Store;
use App\Models\User;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppTemplate;
use Illuminate\Validation\ValidationException;

/**
 * Checks a flow from the canvas and returns it rebuilt from known keys
 * only, so nothing unexpected is ever stored or executed. Step problems
 * are keyed `nodes.<id>` for the canvas to show them on the step.
 */
class WhatsAppFlowValidator
{
    private const MAX_NODES = 50;

    /** Longest wait: 30 days, whatever the unit. */
    private const MAX_WAIT = ['minutes' => 43200, 'hours' => 720, 'days' => 30];

    private const MAX_KEYWORDS = 30;

    private const MAX_REPLY = 1000;

    /** @var array<string, array<int, string>> field → operators */
    private const OPERATORS = [
        'store_id' => ['in', 'not_in'],
        'source_platform' => ['in', 'not_in'],
        'customer_city' => ['in', 'not_in'],
        'confirmation_status' => ['in', 'not_in'],
        'total_amount' => ['gte', 'lte'],
        'call_attempts' => ['gte', 'lte'],
        'customer_type' => ['is'],
        'is_blacklisted' => ['is'],
        'customer_replied' => ['is'],
        'address_complete' => ['is'],
        'delivered_orders' => ['gte', 'lte'],
        'refused_orders' => ['gte', 'lte'],
        'days_without_update' => ['gte', 'lte'],
    ];

    /** Steps that answer a message, and those that need time or an order. */
    private const ONLY_AFTER_MESSAGE = ['send_text', 'send_buttons', 'cancel_reasons', 'stop_bot', 'flag_edit'];

    private const NEVER_AFTER_MESSAGE = ['delay', 'set_status', 'send_template', 'require_call'];

    private const MAX_TAG = 30;

    /** @var array<string, string> */
    private array $errors = [];

    public function __construct(private readonly WhatsAppOptoutService $optouts) {}

    /**
     * @param  array<string, mixed>  $flow
     * @return array{nodes: array<int, array<string, mixed>>, edges: array<int, array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public function validate(array $flow, WhatsAppAccount $account): array
    {
        $this->errors = [];
        $nodes = $this->nodes(is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [], $account);
        $edges = $this->edges(is_array($flow['edges'] ?? null) ? $flow['edges'] : [], $nodes);

        if ($this->errors === [] && ! in_array('action', array_column($nodes, 'type'), true)) {
            $this->errors['flow'] = __('Add at least one action: a flow that does nothing cannot be saved.');
        }

        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }

        return ['nodes' => array_values($nodes), 'edges' => $edges];
    }

    /**
     * @phpstan-impure collects into $errors
     *
     * @param  array<mixed>  $input
     * @return array<string, array<string, mixed>>
     */
    private function nodes(array $input, WhatsAppAccount $account): array
    {
        $nodes = [];

        if (count($input) > self::MAX_NODES) {
            $this->errors['flow'] = __('A flow can have at most :max steps.', ['max' => self::MAX_NODES]);

            return [];
        }

        foreach ($input as $node) {
            $id = is_array($node) ? ($node['id'] ?? null) : null;

            if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) || isset($nodes[$id])) {
                $this->errors['flow'] = __('This flow is damaged. Reload the page and try again.');

                return [];
            }

            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $clean = match ($node['type'] ?? null) {
                'trigger' => $this->trigger($data),
                'condition' => $this->condition($data, $account),
                'delay' => $this->delay($data),
                'action' => $this->action($data, $account),
                default => null,
            };

            if (is_string($clean) || $clean === null) {
                $this->errors["nodes.{$id}"] = $clean ?? __('Unknown step.');
            }

            $nodes[$id] = ['id' => $id, 'type' => $node['type'] ?? 'unknown', 'data' => is_array($clean) ? $clean : []];
        }

        if (count(array_filter($nodes, fn (array $n): bool => $n['type'] === 'trigger')) !== 1) {
            $this->errors['flow'] = __('A flow starts with exactly one trigger.');
        }

        $this->fitTrigger($nodes);

        return $nodes;
    }

    /**
     * Steps that make no sense after this trigger. A keyword can be
     * misread, so it never confirms or cancels an order; and a free text
     * is only accepted by Meta as an answer.
     *
     * @phpstan-impure collects into $errors
     *
     * @param  array<string, array<string, mixed>>  $nodes
     */
    private function fitTrigger(array $nodes): void
    {
        $trigger = collect($nodes)->firstWhere('type', 'trigger');
        $answers = ($trigger['data']['trigger'] ?? null) === WhatsAppAutomationTrigger::MESSAGE_RECEIVED->value;

        foreach ($nodes as $id => $node) {
            $kind = $node['type'] === 'action' ? ($node['data']['action'] ?? null) : $node['type'];

            if ($answers && in_array($kind, self::NEVER_AFTER_MESSAGE, true)) {
                $this->errors["nodes.{$id}"] ??= __('Not possible when a message starts the flow. Remove this step.');
            } elseif (! $answers && in_array($kind, self::ONLY_AFTER_MESSAGE, true)) {
                $this->errors["nodes.{$id}"] ??= in_array($kind, ['send_text', 'send_buttons'], true)
                    ? __('Only possible when a message starts the flow. Send a template instead.')
                    : __('Only possible when a message starts the flow. Remove this step.');
            }
        }
    }

    /**
     * A saved flow is a tree: every step but the trigger is reached one
     * way, and all are reached from the trigger. That rules out loops.
     *
     * @phpstan-impure collects into $errors
     *
     * @param  array<mixed>  $input
     * @param  array<string, array<string, mixed>>  $nodes
     * @return array<int, array<string, mixed>>
     */
    private function edges(array $input, array $nodes): array
    {
        $edges = [];
        $children = [];
        $incoming = [];
        $damaged = false;

        foreach ($input as $edge) {
            $source = is_array($edge) && is_string($edge['source'] ?? null) ? $edge['source'] : '';
            $target = is_array($edge) && is_string($edge['target'] ?? null) ? $edge['target'] : '';
            $handle = is_array($edge) ? ($edge['sourceHandle'] ?? null) : null;

            if (! isset($nodes[$source], $nodes[$target])) {
                $damaged = true;
                break;
            }

            $expected = $nodes[$source]['type'] === 'condition' ? ['true', 'false'] : [null];
            $key = $source.'|'.(is_string($handle) ? $handle : '');

            if (! in_array($handle, $expected, true) || isset($edges[$key]) || isset($incoming[$target]) || $nodes[$target]['type'] === 'trigger') {
                $damaged = true;
                break;
            }

            $incoming[$target] = true;
            $children[$source][] = $target;
            $edges[$key] = ['id' => 'e-'.$source.($handle ? "-{$handle}" : ''), 'source' => $source, 'target' => $target, 'sourceHandle' => $handle];
        }

        $trigger = array_search('trigger', array_column($nodes, 'type', 'id'), true);
        $reached = [];
        $queue = is_string($trigger) || is_int($trigger) ? [(string) $trigger] : [];

        while ($queue !== []) {
            $id = array_pop($queue);
            $reached[$id] = true;
            array_push($queue, ...($children[$id] ?? []));
        }

        if ($damaged || count($reached) !== count($nodes)) {
            $this->errors['flow'] ??= __('This flow is damaged. Reload the page and try again.');
        }

        return array_values($edges);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|string the clean data, or what is wrong
     */
    private function trigger(array $data): array|string
    {
        $trigger = is_string($data['trigger'] ?? null) ? WhatsAppAutomationTrigger::tryFrom($data['trigger']) : null;

        if ($trigger === WhatsAppAutomationTrigger::MESSAGE_RECEIVED) {
            return $this->keywords($data);
        }

        return $trigger ? ['trigger' => $trigger->value] : __('Choose what starts this flow.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|string
     */
    private function keywords(array $data): array|string
    {
        if (in_array($data['match'] ?? null, WhatsAppKeywordMatcher::KINDS, true)) {
            return ['trigger' => WhatsAppAutomationTrigger::MESSAGE_RECEIVED->value, 'match' => $data['match'], 'keywords' => []];
        }

        $keywords = [];

        foreach (is_array($data['keywords'] ?? null) ? $data['keywords'] : [] as $keyword) {
            $keyword = is_string($keyword) ? trim($keyword) : '';
            $normalized = WhatsAppKeywordMatcher::normalize($keyword);

            if ($normalized === '') {
                continue;
            }

            if (mb_strlen($keyword) > 60) {
                return __('A keyword can have at most 60 characters.');
            }

            if ($this->optouts->isStop($keyword)) {
                return __('":word" already unsubscribes the customer. Choose another word.', ['word' => $keyword]);
            }

            $keywords[$normalized] ??= $keyword;
        }

        if ($keywords === [] || ! in_array($data['match'] ?? null, WhatsAppKeywordMatcher::MODES, true)) {
            return __('Add at least one word.');
        }

        if (count($keywords) > self::MAX_KEYWORDS) {
            return __('At most :max words.', ['max' => self::MAX_KEYWORDS]);
        }

        return ['trigger' => WhatsAppAutomationTrigger::MESSAGE_RECEIVED->value, 'match' => $data['match'], 'keywords' => array_values($keywords)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|string
     */
    private function reply(array $data): array|string
    {
        $text = is_string($data['text'] ?? null) ? trim($data['text']) : '';
        $withoutOrder = is_string($data['text_without_order'] ?? null) ? trim($data['text_without_order']) : '';

        if ($text === '') {
            return __('Write the reply.');
        }

        if (max(mb_strlen($text), mb_strlen($withoutOrder)) > self::MAX_REPLY) {
            return __('A reply can have at most :max characters.', ['max' => self::MAX_REPLY]);
        }

        $unknown = array_diff(WhatsAppReplyText::variables($text.$withoutOrder), WhatsAppReplyText::VARIABLES);

        if ($unknown !== []) {
            return __('Unknown variable: :name', ['name' => '{{'.reset($unknown).'}}']);
        }

        return ['action' => 'send_text', 'text' => $text, 'text_without_order' => $withoutOrder];
    }

    /**
     * Meta's limits: three buttons of 20 characters, all different.
     *
     * @return array<int, array{text: string, payload: string}>|string
     */
    private function buttons(mixed $input): array|string
    {
        $buttons = [];

        foreach (is_array($input) ? $input : [] as $button) {
            $text = is_array($button) && is_string($button['text'] ?? null) ? trim($button['text']) : '';
            $payload = is_array($button) ? ($button['payload'] ?? null) : null;

            if ($text === '' || mb_strlen($text) > 20 || ! is_string($payload) || ! in_array($payload, WhatsAppButtonActions::PAYLOADS, true)) {
                return __('Each button needs a text of at most 20 characters and an action.');
            }

            $buttons[$payload] = ['text' => $text, 'payload' => $payload];
        }

        if ($buttons === [] || count($buttons) > 3 || count($buttons) !== count((array) $input) || count(array_unique(array_column($buttons, 'text'))) !== count($buttons)) {
            return __('Add 1 to 3 buttons, each with its own text and action.');
        }

        return array_values($buttons);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|string
     */
    private function delay(array $data): array|string
    {
        if (($data['mode'] ?? null) === 'at_time') {
            $time = $data['time'] ?? null;

            return is_string($time) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)
                ? ['mode' => 'at_time', 'time' => $time]
                : __('Choose a time.');
        }

        $unit = $data['unit'] ?? null;
        $amount = filter_var($data['amount'] ?? null, FILTER_VALIDATE_INT);

        if (! is_string($unit) || ! isset(self::MAX_WAIT[$unit]) || $amount === false || $amount < 1 || $amount > self::MAX_WAIT[$unit]) {
            return __('Choose a wait between 1 minute and 30 days.');
        }

        return ['mode' => 'delay', 'amount' => $amount, 'unit' => $unit];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|string
     */
    private function action(array $data, WhatsAppAccount $account): array|string
    {
        switch ($data['action'] ?? null) {
            case 'send_template':
                $id = filter_var($data['template_id'] ?? null, FILTER_VALIDATE_INT);
                $exists = $id !== false && WhatsAppTemplate::where('whatsapp_account_id', $account->id)->whereKey($id)->exists();

                return $exists ? ['action' => 'send_template', 'template_id' => $id] : __('Choose a template.');

            case 'send_text':
                return $this->reply($data);

            case 'send_buttons':
                $reply = $this->reply($data);

                if (is_string($reply)) {
                    return $reply;
                }

                $buttons = $this->buttons($data['buttons'] ?? null);

                return is_string($buttons) ? $buttons : [...$reply, 'action' => 'send_buttons', 'buttons' => $buttons];

            case 'tag_order':
                $tag = is_string($data['tag'] ?? null) ? trim($data['tag']) : '';

                return $tag !== '' && mb_strlen($tag) <= self::MAX_TAG
                    ? ['action' => 'tag_order', 'tag' => $tag]
                    : __('Write a label of at most :max characters.', ['max' => self::MAX_TAG]);

            case 'require_call':
                return ['action' => 'require_call', 'mode' => ($data['mode'] ?? null) === 'first' ? 'first' : 'confirm'];

            case 'alert_team':
            case 'stop_bot':
            case 'cancel_reasons':
            case 'flag_edit':
                return ['action' => $data['action']];

            case 'set_status':
                return in_array($data['status'] ?? null, WhatsAppFlowWalker::SETTABLE_STATUSES, true)
                    ? ['action' => 'set_status', 'status' => $data['status']]
                    : __('Choose a status.');

            case 'flag_agent':
                return ['action' => 'flag_agent'];

            case 'assign_agent':
                $id = filter_var($data['agent_id'] ?? null, FILTER_VALIDATE_INT);
                $exists = $id !== false && User::where('business_id', $account->business_id)
                    ->where('role', UserRole::CONFIRMATION_AGENT)
                    ->whereKey($id)
                    ->exists();

                return $exists ? ['action' => 'assign_agent', 'agent_id' => $id] : __('Choose an agent.');
        }

        return __('Unknown step.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|string
     */
    private function condition(array $data, WhatsAppAccount $account): array|string
    {
        $incomplete = __('Complete every condition.');
        $groups = $data['groups'] ?? null;

        if (! is_array($groups) || $groups === [] || count($groups) > 10) {
            return $incomplete;
        }

        $clean = [];

        foreach ($groups as $group) {
            if (! is_array($group) || $group === [] || count($group) > 10) {
                return $incomplete;
            }

            $rules = [];

            foreach ($group as $rule) {
                $field = is_array($rule) && is_string($rule['field'] ?? null) ? $rule['field'] : '';

                if (! in_array($rule['op'] ?? null, self::OPERATORS[$field] ?? [], true)) {
                    return $incomplete;
                }

                $value = $this->value($field, $rule['value'] ?? null, $account);

                if ($value === null) {
                    return $incomplete;
                }

                $rules[] = ['field' => $field, 'op' => $rule['op'], 'value' => $value];
            }

            $clean[] = $rules;
        }

        return ['groups' => $clean];
    }

    private function value(string $field, mixed $value, WhatsAppAccount $account): mixed
    {
        switch ($field) {
            case 'total_amount':
                return is_numeric($value) && $value >= 0 && $value <= 10_000_000 ? (float) $value : null;

            case 'call_attempts':
            case 'delivered_orders':
            case 'refused_orders':
            case 'days_without_update':
                $count = filter_var($value, FILTER_VALIDATE_INT);

                return $count !== false && $count >= 0 && $count <= 50 ? $count : null;

            case 'customer_type':
                return in_array($value, ['first_time', 'returning'], true) ? $value : null;

            case 'is_blacklisted':
            case 'customer_replied':
            case 'address_complete':
                return in_array($value, ['yes', 'no'], true) ? $value : null;
        }

        if (! is_array($value) || $value === [] || count($value) > 200) {
            return null;
        }

        if ($field === 'store_id') {
            $ids = array_values(array_unique(array_map('intval', array_filter($value, 'is_numeric'))));

            return $ids !== [] && Store::where('business_id', $account->business_id)->whereKey($ids)->count() === count($ids) ? $ids : null;
        }

        $list = array_values(array_unique(array_filter(
            array_map(fn (mixed $v): string => is_string($v) ? mb_substr(trim($v), 0, 100) : '', $value),
            fn (string $v): bool => $v !== '',
        )));

        if ($field === 'confirmation_status') {
            $list = array_values(array_filter($list, fn (string $v): bool => OrderConfirmationStatus::tryFrom($v) !== null));
        }

        return $list === [] ? null : $list;
    }
}
