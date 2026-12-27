import {
    PILL_TABS_COUNT,
    PILL_TABS_LIST,
    PILL_TABS_TRIGGER,
} from '@/components/pill-tabs';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { useTranslation } from '@/hooks/use-translation';
import { categoryLabels } from '@/lib/whatsapp-flow';
import type { FlowCategory } from '@/lib/whatsapp-flow';

export type CategoryChoice = FlowCategory | 'all';

/** All, then each category with how many there are. */
export function CategoryTabs({
    value,
    categories,
    onChange,
}: {
    value: CategoryChoice;
    /** The category of every item, for the counts. */
    categories: FlowCategory[];
    onChange: (value: CategoryChoice) => void;
}) {
    const { t } = useTranslation();

    return (
        <Tabs
            value={value}
            onValueChange={(next) => onChange(next as CategoryChoice)}
            className="max-w-full"
        >
            <TabsList className={PILL_TABS_LIST} aria-label={t('Category')}>
                {(['all', 'order', 'shipping', 'message'] as const).map(
                    (choice) => (
                        <TabsTrigger
                            key={choice}
                            value={choice}
                            className={PILL_TABS_TRIGGER}
                        >
                            {choice === 'all'
                                ? t('All')
                                : t(categoryLabels[choice])}
                            <span className={PILL_TABS_COUNT}>
                                {choice === 'all'
                                    ? categories.length
                                    : categories.filter((c) => c === choice)
                                          .length}
                            </span>
                        </TabsTrigger>
                    ),
                )}
            </TabsList>
        </Tabs>
    );
}
