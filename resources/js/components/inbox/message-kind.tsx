import {
    Contact,
    FileText,
    Image as ImageIcon,
    MapPin,
    Mic,
    SmilePlus,
    Sticker,
    Video,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

/** What a message without words is called, by WhatsApp type. */
const KINDS: Record<string, { label: string; icon: LucideIcon }> = {
    image: { label: 'Photo', icon: ImageIcon },
    video: { label: 'Video', icon: Video },
    audio: { label: 'Voice message', icon: Mic },
    voice: { label: 'Voice message', icon: Mic },
    document: { label: 'Document', icon: FileText },
    sticker: { label: 'Sticker', icon: Sticker },
    location: { label: 'Location shared', icon: MapPin },
    contacts: { label: 'Contact shared', icon: Contact },
    reaction: { label: 'Reaction', icon: SmilePlus },
};

export const messageKind = (type: string) => KINDS[type] ?? null;

/** English key: what the message says when it has no text of its own. */
export const kindLabel = (type: string): string =>
    KINDS[type]?.label ??
    (type === 'template' ? 'Template' : 'Message not shown here');
