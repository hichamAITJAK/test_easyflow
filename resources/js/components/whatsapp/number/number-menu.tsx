import { Link, router } from '@inertiajs/react';
import {
    KeyRound,
    MoreHorizontal,
    RefreshCw,
    Send,
    Settings,
    Star,
    Store,
    Unlink,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { NumberDialogKind } from '@/components/whatsapp/number/number-dialogs';
import { useTranslation } from '@/hooks/use-translation';
import {
    defaultMethod as makeDefault,
    refresh,
} from '@/routes/whatsapp/accounts';
import { show } from '@/routes/whatsapp/numbers';
import type { WhatsAppNumber } from '@/types';

/** Everything that can be done to a number, in one menu. */
export function NumberMenu({
    number,
    onOpen,
    manage = false,
}: {
    number: WhatsAppNumber;
    onOpen: (kind: NumberDialogKind) => void;
    /** Offer the number's own page. */
    manage?: boolean;
}) {
    const { t } = useTranslation();
    const post = (url: string) =>
        router.post(url, {}, { preserveScroll: true });

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    aria-label={t('More actions')}
                >
                    <MoreHorizontal />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-56">
                {manage && (
                    <DropdownMenuItem asChild>
                        <Link href={show(number.id)}>
                            <Settings />
                            {t('Manage')}
                        </Link>
                    </DropdownMenuItem>
                )}
                {!number.is_default && (
                    <DropdownMenuItem
                        onSelect={() => post(makeDefault(number.id).url)}
                    >
                        <Star />
                        {t('Make default')}
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem onSelect={() => onOpen('stores')}>
                    <Store />
                    {t('Choose stores')}
                </DropdownMenuItem>
                {number.status === 'active' && (
                    <DropdownMenuItem onSelect={() => onOpen('test')}>
                        <Send />
                        {t('Send a test')}
                    </DropdownMenuItem>
                )}
                <DropdownMenuItem onSelect={() => post(refresh(number.id).url)}>
                    <RefreshCw />
                    {t('Check with Meta')}
                </DropdownMenuItem>
                <DropdownMenuItem onSelect={() => onOpen('token')}>
                    <KeyRound />
                    {t('Replace token')}
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    variant="destructive"
                    onSelect={() => onOpen('unlink')}
                >
                    <Unlink />
                    {t('Unlink number')}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
