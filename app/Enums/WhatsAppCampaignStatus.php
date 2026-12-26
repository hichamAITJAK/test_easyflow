<?php

namespace App\Enums;

enum WhatsAppCampaignStatus: string
{
    case DRAFT = 'draft';
    case SCHEDULED = 'scheduled';
    case SENDING = 'sending';
    case PAUSED = 'paused';
    case DONE = 'done';
    case CANCELLED = 'cancelled';

    /** Nothing has been sent yet, so everything can still change. */
    public function isEditable(): bool
    {
        return in_array($this, [self::DRAFT, self::SCHEDULED], true);
    }

    public function isOver(): bool
    {
        return in_array($this, [self::DONE, self::CANCELLED], true);
    }
}
