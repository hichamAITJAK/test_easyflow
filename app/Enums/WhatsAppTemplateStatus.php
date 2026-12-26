<?php

namespace App\Enums;

/**
 * Where a template stands with Meta. DRAFT is ours only (never submitted);
 * the rest mirror Meta's review states.
 */
enum WhatsAppTemplateStatus: string
{
    case DRAFT = 'draft';
    case PENDING = 'pending';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case PAUSED = 'paused';
    case DISABLED = 'disabled';

    public static function fromMeta(string $status): self
    {
        return match (strtoupper($status)) {
            'APPROVED' => self::APPROVED,
            'REJECTED' => self::REJECTED,
            'PAUSED' => self::PAUSED,
            'DISABLED' => self::DISABLED,
            default => self::PENDING,
        };
    }
}
