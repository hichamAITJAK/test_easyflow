<?php

namespace App\Enums;

enum WhatsAppMessageStatus: string
{
    case QUEUED = 'queued';
    case SENT = 'sent';
    case DELIVERED = 'delivered';
    case READ = 'read';
    case FAILED = 'failed';
    case RECEIVED = 'received';

    /** Statuses only move forward: a late "sent" never undoes a "read". */
    public function rank(): int
    {
        return match ($this) {
            self::QUEUED => 0,
            self::SENT => 1,
            self::DELIVERED => 2,
            self::READ => 3,
            self::FAILED => 4,
            self::RECEIVED => 5,
        };
    }
}
