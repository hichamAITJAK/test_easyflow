import {
    Clock,
    FileCheck2,
    GitBranch,
    Headset,
    MessageSquareText,
    UserRoundCheck,
} from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useTranslation } from '@/hooks/use-translation';
import { stepKindLabels } from '@/lib/whatsapp-flow';
import type { StepKind } from '@/lib/whatsapp-flow';

export const stepIcons: Record<StepKind, LucideIcon> = {
    condition: GitBranch,
    delay: Clock,
    send_template: MessageSquareText,
    set_status: FileCheck2,
    flag_agent: Headset,
    assign_agent: UserRoundCheck,
};

const groups: { label: string; kinds: StepKind[] }[] = [
    {
        label: 'Then do',
        kinds: ['send_template', 'flag_agent', 'assign_agent', 'set_status'],
    },
    { label: 'Before going on', kinds: ['delay', 'condition'] },
];

/** The steps a flow can continue with, behind any "+" on the canvas. */
export function AddStepMenu({
    onAdd,
    children,
}: {
    onAdd: (kind: StepKind) => void;
    children: ReactNode;
}) {
    const { t } = useTranslation();

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>{children}</DropdownMenuTrigger>
            <DropdownMenuContent align="center" className="w-60">
                {groups.map((group, i) => (
                    <DropdownMenuGroup key={group.label}>
                        {i > 0 && <DropdownMenuSeparator />}
                        <DropdownMenuLabel>{t(group.label)}</DropdownMenuLabel>
                        {group.kinds.map((kind) => {
                            const Icon = stepIcons[kind];

                            return (
                                <DropdownMenuItem
                                    key={kind}
                                    onSelect={() => onAdd(kind)}
                                >
                                    <Icon className="size-4" />
                                    {t(stepKindLabels[kind])}
                                </DropdownMenuItem>
                            );
                        })}
                    </DropdownMenuGroup>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
