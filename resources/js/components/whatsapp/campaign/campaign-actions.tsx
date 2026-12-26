import { router } from '@inertiajs/react';
import { Copy, MoreHorizontal, Pause, Play, Trash2, X } from 'lucide-react';
import { useState } from 'react';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import {
    cancel,
    destroy,
    duplicate,
    pause,
    resume,
} from '@/routes/whatsapp/campaigns';
import type { WhatsAppCampaign } from '@/types';

/**
 * What can be done with a campaign in its current state. The detail page
 * shows pause and resume as a button of their own.
 */
export function CampaignActions({
    campaign,
    prominent = false,
}: {
    campaign: WhatsAppCampaign;
    prominent?: boolean;
}) {
    const { t } = useTranslation();
    const [confirming, setConfirming] = useState(false);
    const { status } = campaign;
    const cancellable = ['scheduled', 'sending', 'paused'].includes(status);
    const post = (url: string) =>
        router.post(url, {}, { preserveScroll: true });

    const toggle =
        status === 'sending'
            ? {
                  label: t('Pause'),
                  icon: Pause,
                  run: () => post(pause(campaign.id).url),
              }
            : status === 'paused'
              ? {
                    label: t('Resume'),
                    icon: Play,
                    run: () => post(resume(campaign.id).url),
                }
              : null;

    return (
        <div className="flex items-center gap-2">
            {prominent && toggle && (
                <Button type="button" variant="outline" onClick={toggle.run}>
                    <toggle.icon className="size-4" />
                    {toggle.label}
                </Button>
            )}

            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon"
                        aria-label={t('More actions')}
                    >
                        <MoreHorizontal className="size-4" />
                    </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-44">
                    {!prominent && toggle && (
                        <DropdownMenuItem onSelect={toggle.run}>
                            <toggle.icon />
                            {toggle.label}
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuItem
                        onSelect={() => router.post(duplicate(campaign.id).url)}
                    >
                        <Copy />
                        {t('Duplicate')}
                    </DropdownMenuItem>
                    {(cancellable || status === 'draft') && (
                        <DropdownMenuSeparator />
                    )}
                    {cancellable && (
                        <DropdownMenuItem
                            variant="destructive"
                            onSelect={() => setConfirming(true)}
                        >
                            <X />
                            {t('Cancel campaign')}
                        </DropdownMenuItem>
                    )}
                    {status === 'draft' && (
                        <DropdownMenuItem
                            variant="destructive"
                            onSelect={() =>
                                router.delete(destroy(campaign.id).url)
                            }
                        >
                            <Trash2 />
                            {t('Delete draft')}
                        </DropdownMenuItem>
                    )}
                </DropdownMenuContent>
            </DropdownMenu>

            <AlertDialog open={confirming} onOpenChange={setConfirming}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('Cancel this campaign?')}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {status === 'scheduled'
                                ? t(
                                      'It will not be sent. You can duplicate it later.',
                                  )
                                : t(
                                      ':count people have not been written to yet, and will not be. Messages already sent stay sent.',
                                      {
                                          count: formatCount(
                                              campaign.funnel.pending,
                                          ),
                                      },
                                  )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Keep it')}</AlertDialogCancel>
                        <AlertDialogAction
                            variant="destructive"
                            onClick={() => post(cancel(campaign.id).url)}
                        >
                            {t('Cancel campaign')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </div>
    );
}
