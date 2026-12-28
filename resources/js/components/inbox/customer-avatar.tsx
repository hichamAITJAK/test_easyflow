import { UserRound } from 'lucide-react';
import { Avatar, AvatarFallback } from '@/components/ui/avatar';

/** Initials when the name is known, a plain figure when it is not. */
export function CustomerAvatar({ name }: { name: string | null }) {
    const initials = (name ?? '')
        .trim()
        .split(/\s+/u)
        .slice(0, 2)
        .map((part) => Array.from(part)[0] ?? '')
        .join('')
        .toUpperCase();

    return (
        <Avatar size="lg" aria-hidden>
            <AvatarFallback className="bg-accent text-[13px] font-semibold text-accent-foreground">
                {initials || <UserRound className="size-4.5" />}
            </AvatarFallback>
        </Avatar>
    );
}
