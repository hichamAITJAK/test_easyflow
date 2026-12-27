import { Plus, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/hooks/use-translation';
import { buttonActions } from '@/lib/whatsapp-flow';
import type { WhatsAppButtonsAction, WhatsAppReplyButton } from '@/types';

/** One to three buttons under a reply: the words, and what a tap does. */
export function ButtonFields({
    data,
    onChange,
}: {
    data: WhatsAppButtonsAction;
    onChange: (data: WhatsAppButtonsAction) => void;
}) {
    const { t } = useTranslation();
    const { buttons } = data;

    const set = (index: number, change: Partial<WhatsAppReplyButton>) =>
        onChange({
            ...data,
            buttons: buttons.map((b, i) =>
                i === index ? { ...b, ...change } : b,
            ),
        });

    return (
        <Field>
            <FieldLabel>{t('Buttons')}</FieldLabel>
            <div className="space-y-3">
                {buttons.map((button, index) => (
                    <div key={index} className="flex gap-2">
                        <div className="min-w-0 flex-1 space-y-2">
                            <Input
                                value={button.text}
                                maxLength={20}
                                placeholder={t('Button label')}
                                aria-label={t('Button :n label', {
                                    n: index + 1,
                                })}
                                onChange={(e) =>
                                    set(index, { text: e.target.value })
                                }
                            />
                            <Select
                                value={button.payload}
                                onValueChange={(payload: string) =>
                                    set(index, { payload })
                                }
                            >
                                <SelectTrigger
                                    className="w-full"
                                    aria-label={t('Button :n action', {
                                        n: index + 1,
                                    })}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(buttonActions).map(
                                        ([payload, label]) => (
                                            <SelectItem
                                                key={payload}
                                                value={payload}
                                            >
                                                {t(label)}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                        </div>
                        {buttons.length > 1 && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={t('Remove button')}
                                onClick={() =>
                                    onChange({
                                        ...data,
                                        buttons: buttons.filter(
                                            (_, i) => i !== index,
                                        ),
                                    })
                                }
                            >
                                <X className="size-4" />
                            </Button>
                        )}
                    </div>
                ))}
            </div>
            {buttons.length < 3 && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    className="w-fit"
                    onClick={() =>
                        onChange({
                            ...data,
                            buttons: [
                                ...buttons,
                                {
                                    text: '',
                                    payload:
                                        Object.keys(buttonActions).find(
                                            (p) =>
                                                !buttons.some(
                                                    (b) => b.payload === p,
                                                ),
                                        ) ?? 'agent',
                                },
                            ],
                        })
                    }
                >
                    <Plus className="size-4" />
                    {t('Add button')}
                </Button>
            )}
            <FieldDescription>
                {t('At most 20 characters each.')}
            </FieldDescription>
        </Field>
    );
}
