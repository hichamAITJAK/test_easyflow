/** Mirrors App\Enums\WhatsAppTemplateStatus. */
export type WhatsAppTemplateStatus =
    'draft' | 'pending' | 'approved' | 'rejected' | 'paused' | 'disabled';

export type WhatsAppTemplateCategory = 'utility' | 'marketing';

export type WhatsAppTemplateLanguage = 'fr' | 'ar' | 'en';

export type WhatsAppTemplateButton = {
    type: 'quick_reply';
    text: string;
    payload?: string | null;
};

export type WhatsAppTemplate = {
    id: number;
    whatsapp_account_id: number;
    name: string;
    /** An imported template keeps Meta's own code, such as en_US. */
    language: WhatsAppTemplateLanguage | (string & {});
    category: WhatsAppTemplateCategory;
    header_type: 'text' | null;
    header_text: string | null;
    body: string;
    footer: string | null;
    buttons: WhatsAppTemplateButton[] | null;
    meta_template_id: string | null;
    status: WhatsAppTemplateStatus;
    rejection_reason: string | null;
    submitted_at: string | null;
    reviewed_at: string | null;
    /** Set when paused here; a pause by Meta leaves it empty. */
    paused_at: string | null;
    created_at: string | null;
    updated_at: string | null;
};

export type WhatsAppAccount = {
    id: number;
    display_phone_number: string | null;
    verified_name: string | null;
    is_default: boolean;
    status: 'active' | 'token_invalid' | string;
    quality_rating: string | null;
    messaging_tier: string | null;
    daily_limit: number | null;
    auto_confirmation_enabled: boolean;
    confirmation_template_id: number | null;
    thank_you_template_id: number | null;
    quiet_start: string | null;
    quiet_end: string | null;
    last_synced_at: string | null;
    created_at: string | null;
};

/** A linked number, with what its menu and dialogs need. */
export type WhatsAppNumber = WhatsAppAccount & {
    stores: { id: number; name: string }[];
    /** To send a test message. */
    approved_templates: WhatsAppTemplate[];
    /** Names of the active ones. */
    automations: string[];
};

/** A linked number as the Numbers page shows it. */
export type WhatsAppNumberRow = WhatsAppNumber & {
    /** Customers written to first over the last 24 hours. */
    reached_today: number;
    templates: Partial<Record<WhatsAppTemplateStatus, number>>;
};

/** A number in the section's switcher. */
export type WhatsAppAccountSummary = Pick<
    WhatsAppAccount,
    'id' | 'display_phone_number' | 'verified_name' | 'is_default'
>;

/** Mirrors App\Enums\WhatsAppAutomationTrigger. */
export type WhatsAppAutomationTrigger =
    | 'order_created'
    | 'order_confirmed'
    | 'order_cancelled'
    | 'order_fake'
    | 'no_answer'
    | 'shipment_created'
    | 'out_for_delivery'
    | 'delivery_failed'
    | 'delivered'
    | 'returned'
    | 'message_received';

/** The last five look at what the message is, not at its words. */
export type WhatsAppKeywordMatch =
    | 'contains'
    | 'exact'
    | 'starts'
    | 'media'
    | 'location'
    | 'first'
    | 'closed'
    | 'any';

export type WhatsAppKeywordTrigger = {
    trigger: 'message_received';
    match: WhatsAppKeywordMatch;
    keywords: string[];
};

export type WhatsAppReplyAction = {
    action: 'send_text';
    text: string;
    /** Sent instead when the text speaks of an order there is none of. */
    text_without_order: string;
};

export type WhatsAppReplyButton = { text: string; payload: string };

export type WhatsAppButtonsAction = Omit<WhatsAppReplyAction, 'action'> & {
    action: 'send_buttons';
    buttons: WhatsAppReplyButton[];
};

/** A ready-made automation, wired to the number's own templates. */
export type WhatsAppRecipe = {
    key: string;
    name: string;
    description: string;
    /** One of those to switch on first. */
    starter: boolean;
    flow: WhatsAppFlow;
};

/** A customer waiting for a person. */
export type WhatsAppRequest = {
    id: number;
    reason: string;
    automation_name: string | null;
    message: string | null;
    phone: string;
    whatsapp: string;
    /** Their chat in the inbox. */
    chat_id: number | null;
    order_id: number | null;
    order_reference: string | null;
    customer_name: string | null;
    /** The bot stays out of this chat. */
    paused: boolean;
    updated_at: string | null;
};

export type WhatsAppTriggerOption = {
    value: WhatsAppAutomationTrigger;
    label: string;
    category: 'order' | 'shipping' | 'message';
};

export type WhatsAppRuleField =
    | 'store_id'
    | 'source_platform'
    | 'customer_city'
    | 'confirmation_status'
    | 'total_amount'
    | 'call_attempts'
    | 'customer_type'
    | 'is_blacklisted'
    | 'customer_replied'
    | 'address_complete'
    | 'delivered_orders'
    | 'refused_orders'
    | 'days_without_update';

export type WhatsAppRule = {
    field: WhatsAppRuleField;
    op: 'in' | 'not_in' | 'gte' | 'lte' | 'is';
    value: string | number | (string | number)[];
};

/** One step of a flow. Checked by WhatsAppFlowValidator on save. */
export type WhatsAppFlowNode = { id: string } & (
    | {
          type: 'trigger';
          data:
              | {
                    trigger: Exclude<
                        WhatsAppAutomationTrigger,
                        'message_received'
                    >;
                }
              | WhatsAppKeywordTrigger;
      }
    /** Outer array = OR, inner arrays = AND. */
    | { type: 'condition'; data: { groups: WhatsAppRule[][] } }
    | {
          type: 'delay';
          data:
              | {
                    mode: 'delay';
                    amount: number | '';
                    unit: 'minutes' | 'hours' | 'days';
                }
              | { mode: 'at_time'; time: string };
      }
    | {
          type: 'action';
          data:
              | { action: 'send_template'; template_id: number | null }
              | WhatsAppReplyAction
              | WhatsAppButtonsAction
              | { action: 'require_call'; mode: 'first' | 'confirm' }
              | { action: 'tag_order'; tag: string }
              | {
                    action:
                        | 'alert_team'
                        | 'stop_bot'
                        | 'cancel_reasons'
                        | 'flag_edit';
                }
              | {
                    action: 'set_status';
                    status: 'confirmed' | 'cancelled' | 'fake';
                }
              | { action: 'flag_agent' }
              | { action: 'assign_agent'; agent_id: number | null };
      }
);

export type WhatsAppFlowBranch = 'true' | 'false' | null;

export type WhatsAppFlowEdge = {
    id: string;
    source: string;
    target: string;
    sourceHandle?: WhatsAppFlowBranch;
    /** Where flows saved before the canvas kept the branch. */
    label?: WhatsAppFlowBranch;
};

export type WhatsAppFlow = {
    nodes: WhatsAppFlowNode[];
    edges: WhatsAppFlowEdge[];
};

export type WhatsAppAutomation = {
    id: number;
    name: string;
    trigger: WhatsAppAutomationTrigger;
    flow: WhatsAppFlow;
    is_active: boolean;
    sent_count: number;
    created_at: string | null;
    /** The last 30 days, in the list only. */
    stats?: {
        runs: number;
        finished: number;
        failed: number;
        sent: number;
        read_rate: number | null;
        /** Whenever that was. */
        last_run_at: string | null;
    };
};

/** One traversal of a flow, for an order or a customer's message. */
export type WhatsAppAutomationRun = {
    id: number;
    order_id: number | null;
    order_reference: string | null;
    status: 'running' | 'waiting' | 'done' | 'dropped' | 'failed';
    steps: {
        at: string;
        node: string;
        type: string;
        result: string;
        detail: string | null;
    }[];
    created_at: string | null;
};

/** What Meta prices a message as; `service` is anything not a template. */
export type WhatsAppPriceCategory = 'utility' | 'marketing' | 'service';

export type WhatsAppUsageTotals = {
    sent: number;
    delivered: number;
    read: number;
    failed: number;
    /** Delivered, and not billed by Meta. */
    free: number;
    paid: number;
    /** USD. */
    cost: number;
};

type WhatsAppUsageAnswers = { replied: number; confirmed: number };

export type WhatsAppUsageTemplate = WhatsAppUsageTotals &
    WhatsAppUsageAnswers & {
        id: number;
        name: string;
        language: string;
        category: WhatsAppTemplateCategory;
        account_id: number;
    };

export type WhatsAppUsage = {
    range: { from: string; to: string };
    totals: WhatsAppUsageTotals & WhatsAppUsageAnswers;
    previous: WhatsAppUsageTotals & WhatsAppUsageAnswers;
    days: {
        date: string;
        sent: Record<WhatsAppPriceCategory, number>;
        cost: Record<WhatsAppPriceCategory, number>;
    }[];
    categories: (WhatsAppUsageTotals & {
        category: WhatsAppPriceCategory;
        rate: number;
    })[];
    templates: WhatsAppUsageTemplate[];
    numbers: (WhatsAppUsageTotals & {
        id: number;
        phone: string | null;
        name: string | null;
        is_default: boolean;
        stores: string[];
    })[];
};

export type WhatsAppUsagePeriod = '7d' | '30d' | 'month' | 'last_month';

export type WhatsAppUsageFilters = {
    period: WhatsAppUsagePeriod;
    number: number | null;
    store: number | null;
};

/** This month, in USD. */
export type WhatsAppBudget = {
    limit: number | null;
    spent: number;
    projected: number;
    ends_on: string;
    passes_on: string | null;
};

export type WhatsAppNumberPeriod = '24h' | '7d' | '30d';

export type WhatsAppNumberStats = {
    totals: WhatsAppUsageTotals;
    previous: WhatsAppUsageTotals;
    bars: {
        /** Start of the slot on the merchant's clock, `yyyy-MM-ddTHH:mm`. */
        at: string;
        delivered: number;
        failed: number;
        /** Sent, no news from Meta yet. */
        waiting: number;
        sent: number;
        cost: number;
    }[];
};

/** Mirrors App\Enums\WhatsAppMessageStatus. */
export type WhatsAppMessageStatus =
    'queued' | 'sent' | 'delivered' | 'read' | 'failed' | 'received';

/** One WhatsApp message on an order's detail (no phone: it is hidden). */
export type WhatsAppMessage = {
    id: number;
    order_id: number | null;
    template_id: number | null;
    direction: 'in' | 'out';
    type: string;
    body: string | null;
    button_payload: string | null;
    status: WhatsAppMessageStatus;
    error: string | null;
    sent_at: string | null;
    delivered_at: string | null;
    read_at: string | null;
    created_at: string | null;
    template?: { id: number; name: string } | null;
};

/** Mirrors App\Enums\WhatsAppCampaignStatus. */
export type WhatsAppCampaignStatus =
    'draft' | 'scheduled' | 'sending' | 'paused' | 'done' | 'cancelled';

export type WhatsAppCampaignFunnel = {
    pending: number;
    sent: number;
    delivered: number;
    read: number;
    replied: number;
    failed: number;
    skipped: number;
    opted_out: number;
};

/** Where a template variable's value comes from. */
export type WhatsAppVariableSource =
    'first_name' | 'city' | 'last_product' | 'last_store' | 'text';

/** `text` is the value itself, or the fallback when the source is empty. */
export type WhatsAppVariableRule = {
    source: WhatsAppVariableSource;
    text: string;
};

export type WhatsAppAudienceType = 'customers' | 'file';

export type WhatsAppAudienceFilters = {
    cities?: string[];
    store_ids?: number[];
    delivered?: boolean;
    last_order?: 'any' | 'within' | 'before';
    days?: number;
};

export type WhatsAppCampaign = {
    id: number;
    name: string;
    status: WhatsAppCampaignStatus;
    pause_reason: 'user' | 'number' | 'template' | 'errors' | null;
    template_id: number | null;
    template_name: string | null;
    audience_type: WhatsAppAudienceType;
    respect_quiet_hours: boolean;
    recipients_count: number;
    funnel: WhatsAppCampaignFunnel;
    scheduled_at: string | null;
    started_at: string | null;
    finished_at: string | null;
    created_at: string | null;
};

/** What the wizard needs on top, to edit a saved campaign. */
export type WhatsAppCampaignDraft = WhatsAppCampaign & {
    variables: Record<string, WhatsAppVariableRule>;
    audience: WhatsAppAudienceFilters;
    /** On the merchant's clock, `yyyy-MM-ddTHH:mm`. */
    scheduled_local: string | null;
};

export type WhatsAppAudienceCount = {
    matched: number;
    blacklisted: number;
    opted_out: number;
    invalid: number;
    duplicates: number;
    recipients: number;
};

/** What campaigns may still send; null means no limit. */
export type WhatsAppCapacity = {
    per_day: number | null;
    left: number | null;
    known: boolean;
};

export type WhatsAppCampaignRecipient = {
    id: number;
    name: string | null;
    phone: string | null;
    status:
        | 'pending'
        | 'sending'
        | 'sent'
        | 'delivered'
        | 'read'
        | 'failed'
        | 'skipped';
    error: string | null;
    sent_at: string | null;
    clicked_button: string | null;
    reply: string | null;
    replied_at: string | null;
    opted_out_at: string | null;
};
