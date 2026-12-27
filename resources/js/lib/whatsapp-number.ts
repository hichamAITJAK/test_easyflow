/** Meta's quality rating, in words. */
export const qualities: Record<
    string,
    { label: string; hint: string; tone: string }
> = {
    GREEN: {
        label: 'High',
        hint: 'Customers are happy with the messages',
        tone: 'text-success-text',
    },
    YELLOW: {
        label: 'Medium',
        hint: 'Some customers blocked or reported it',
        tone: 'text-warning-text',
    },
    RED: {
        label: 'Low',
        hint: 'Many blocks: Meta may limit this number',
        tone: 'text-destructive-text',
    },
};

export const unrated = {
    label: 'Not rated yet',
    hint: 'Meta rates it after enough messages',
    tone: 'text-muted-foreground',
};

export const qualityOf = (rating: string | null) =>
    qualities[rating ?? ''] ?? unrated;

/** From here on the daily limit deserves a warning. */
export const NEAR_LIMIT = 0.8;
