import { router } from '@inertiajs/react';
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
import { useTranslation } from '@/hooks/use-translation';
import { destroy } from '@/routes/whatsapp/accounts';
import type { WhatsAppNumber } from '@/types';

/** Names what stops before a number goes (PRD 13.3). */
export function UnlinkDialog({
    number,
    onClose,
}: {
    number: WhatsAppNumber;
    onClose: () => void;
}) {
    const { t } = useTranslation();

    return (
        <AlertDialog open onOpenChange={onClose}>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        {t('Unlink :number?', {
                            number: number.display_phone_number ?? '',
                        })}
                    </AlertDialogTitle>
                    <AlertDialogDescription asChild>
                        <div className="space-y-3">
                            <p>
                                {t(
                                    'Its message history and usage are deleted here, and its templates too (they stay in your Meta account). Auto-confirmation stops, and so do these automations:',
                                )}
                            </p>
                            {number.automations.length > 0 ? (
                                <ul className="max-h-48 list-inside list-disc overflow-y-auto text-foreground">
                                    {number.automations.map((name, i) => (
                                        <li key={i}>{name}</li>
                                    ))}
                                </ul>
                            ) : (
                                <p>{t('No active automation.')}</p>
                            )}
                        </div>
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <AlertDialogFooter>
                    <AlertDialogCancel>{t('Keep')}</AlertDialogCancel>
                    <AlertDialogAction
                        variant="destructive"
                        onClick={() => router.delete(destroy(number.id).url)}
                    >
                        {t('Unlink number')}
                    </AlertDialogAction>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
