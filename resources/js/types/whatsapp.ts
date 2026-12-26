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
    language: WhatsAppTemplateLanguage;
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
    last_synced_at: string | null;
    created_at: string | null;
};

/** A linked number as the Numbers list shows it. */
export type WhatsAppNumberRow = WhatsAppAccount & {
    stores: { id: number; name: string }[];
    templates_approved: number;
    templates_total: number;
    automations_active: number;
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
    | 'out_for_delivery'
    | 'delivered'
    | 'returned';

export type WhatsAppAutomation = {
    id: number;
    name: string;
    trigger: WhatsAppAutomationTrigger;
    template_id: number | null;
    store_ids: number[] | null;
    is_active: boolean;
    sent_count: number;
    created_at: string | null;
};

export type WhatsAppUsage = {
    month: string;
    sent: number;
    delivered: number;
    read: number;
    failed: number;
    received: number;
    conversations: number;
    estimated_cost_usd: number;
    cost_per_conversation_usd: number;
    by_day: { date: string; sent: number }[];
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
