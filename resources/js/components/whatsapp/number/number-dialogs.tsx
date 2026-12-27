import { StoresDialog } from '@/components/whatsapp/number/stores-dialog';
import { TestMessageDialog } from '@/components/whatsapp/number/test-message-dialog';
import { UnlinkDialog } from '@/components/whatsapp/number/unlink-dialog';
import { ReplaceTokenDialog } from '@/components/whatsapp/replace-token-dialog';
import type { WhatsAppNumber } from '@/types';

export type NumberDialogKind = 'stores' | 'test' | 'token' | 'unlink';

export type NumberDialog = {
    kind: NumberDialogKind;
    number: WhatsAppNumber;
    /** The template a test starts with. */
    templateId?: number;
};

/**
 * The dialog a number's menu, card or alert asked for. Mounted per
 * opening, so each one starts from the number as it is now.
 */
export function NumberDialogs({
    dialog,
    onClose,
    stores,
    sample,
}: {
    dialog: NumberDialog | null;
    onClose: () => void;
    stores: { id: number; name: string }[];
    sample: Record<string, string>;
}) {
    if (!dialog) {
        return null;
    }

    const { number } = dialog;

    switch (dialog.kind) {
        case 'stores':
            return (
                <StoresDialog
                    number={number}
                    stores={stores}
                    onClose={onClose}
                />
            );
        case 'test':
            return (
                <TestMessageDialog
                    number={number}
                    templateId={dialog.templateId}
                    sample={sample}
                    onClose={onClose}
                />
            );
        case 'token':
            return <ReplaceTokenDialog account={number} onClose={onClose} />;
        case 'unlink':
            return <UnlinkDialog number={number} onClose={onClose} />;
    }
}
