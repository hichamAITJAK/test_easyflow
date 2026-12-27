import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Field, FieldLabel } from '@/components/ui/field';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { stores as assignStores } from '@/routes/whatsapp/accounts';
import type { WhatsAppNumber } from '@/types';

/** Which stores send from this number. */
export function StoresDialog({
    number,
    stores,
    onClose,
}: {
    number: WhatsAppNumber;
    stores: { id: number; name: string }[];
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const [chosen, setChosen] = useState(number.stores.map((s) => s.id));
    const [saving, setSaving] = useState(false);

    const save = () =>
        router.put(
            assignStores(number.id).url,
            { store_ids: chosen },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: onClose,
            },
        );

    return (
        <Dialog open onOpenChange={onClose}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {t('Stores for :number', {
                            number: number.display_phone_number ?? '',
                        })}
                    </DialogTitle>
                    <DialogDescription>
                        {number.is_default
                            ? t(
                                  'The default number also covers every store not assigned elsewhere.',
                              )
                            : t(
                                  'A store assigned here is moved away from its previous number.',
                              )}
                    </DialogDescription>
                </DialogHeader>
                {stores.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t('No store yet')}
                    </p>
                ) : (
                    <div className="-mx-1 max-h-80 space-y-2 overflow-y-auto p-1">
                        {stores.map((store) => (
                            <FieldLabel
                                key={store.id}
                                htmlFor={`store-${store.id}`}
                            >
                                <Field orientation="horizontal">
                                    <Checkbox
                                        id={`store-${store.id}`}
                                        checked={chosen.includes(store.id)}
                                        onCheckedChange={(on) =>
                                            setChosen(
                                                on === true
                                                    ? [...chosen, store.id]
                                                    : chosen.filter(
                                                          (id) =>
                                                              id !== store.id,
                                                      ),
                                            )
                                        }
                                    />
                                    <span className="font-medium">
                                        {store.name}
                                    </span>
                                </Field>
                            </FieldLabel>
                        ))}
                    </div>
                )}
                <DialogFooter>
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('Cancel')}
                    </Button>
                    <Button type="button" disabled={saving} onClick={save}>
                        {saving && <Spinner />}
                        {t('Save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
