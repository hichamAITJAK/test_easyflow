import { Link } from '@inertiajs/react';
import { ChevronRight, ListChecks, Plus, Workflow } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useTranslation } from '@/hooks/use-translation';
import { recipes } from '@/lib/whatsapp-flow';
import { create as createAutomation } from '@/routes/whatsapp/automations';

const row =
    'flex w-full items-center gap-3 rounded-lg px-3 py-2.5 text-left outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring/50';

/** How to start: a ready-made flow, the quick form, or an empty canvas. */
export function NewAutomationDialog({
    accountId,
    onQuickForm,
}: {
    accountId: number;
    onQuickForm: () => void;
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button type="button" size="sm">
                    <Plus className="size-4" />
                    {t('New automation')}
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[calc(100svh-2rem)] overflow-y-auto sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('New automation')}</DialogTitle>
                    <DialogDescription>
                        {t('Start from a ready-made flow and adjust it.')}
                    </DialogDescription>
                </DialogHeader>
                <ul className="-mx-3">
                    {recipes.map((recipe) => (
                        <li key={recipe.key}>
                            <Link
                                href={createAutomation({
                                    query: {
                                        account: accountId,
                                        recipe: recipe.key,
                                    },
                                })}
                                className={row}
                            >
                                <span className="min-w-0 flex-1">
                                    <span className="block text-sm font-medium">
                                        {t(recipe.name)}
                                    </span>
                                    <span className="block text-sm text-muted-foreground">
                                        {t(recipe.description)}
                                    </span>
                                </span>
                                <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                            </Link>
                        </li>
                    ))}
                </ul>
                <div className="grid gap-2 border-t pt-4 sm:grid-cols-2">
                    <Button asChild variant="outline">
                        <Link
                            href={createAutomation({
                                query: { account: accountId },
                            })}
                        >
                            <Workflow className="size-4" />
                            {t('Empty canvas')}
                        </Link>
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            setOpen(false);
                            onQuickForm();
                        }}
                    >
                        <ListChecks className="size-4" />
                        {t('Quick form')}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}
