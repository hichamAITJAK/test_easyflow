import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { CommaListInput } from '@/components/whatsapp/flow/comma-list-input';
import { useTranslation } from '@/hooks/use-translation';
import { matchesWords, matchLabels } from '@/lib/whatsapp-flow';
import type { WhatsAppKeywordMatch, WhatsAppKeywordTrigger } from '@/types';

/** Which words in a customer's message start the flow. */
export function KeywordFields({
    data,
    problem,
    onChange,
}: {
    data: WhatsAppKeywordTrigger;
    problem?: string;
    onChange: (data: WhatsAppKeywordTrigger) => void;
}) {
    const { t } = useTranslation();

    return (
        <div className="space-y-5 border-b pb-6">
            <Field>
                <FieldLabel htmlFor="keyword_match">
                    {t('The message')}
                </FieldLabel>
                <Select
                    value={data.match}
                    onValueChange={(match: string) =>
                        onChange({
                            ...data,
                            match: match as WhatsAppKeywordMatch,
                        })
                    }
                >
                    <SelectTrigger id="keyword_match" className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {Object.entries(matchLabels).map(([match, label]) => (
                            <SelectItem key={match} value={match}>
                                {t(label)}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
            {matchesWords(data.match) && (
                <Field data-invalid={Boolean(problem) || undefined}>
                    <FieldLabel htmlFor="keywords">
                        {t('One of these words')}
                    </FieldLabel>
                    <CommaListInput
                        id="keywords"
                        value={data.keywords}
                        onChange={(keywords) => onChange({ ...data, keywords })}
                        placeholder="prix, ch7al, بشحال"
                        aria-invalid={Boolean(problem) || undefined}
                    />
                    <FieldDescription>
                        {t(
                            'Separate them with commas and add each spelling your customers use. Capitals and accents do not matter.',
                        )}
                    </FieldDescription>
                    <FieldError errors={[{ message: problem }]} />
                </Field>
            )}
            <p className="text-sm text-muted-foreground">
                {t(
                    'Only one automation answers a message, and the same customer gets this answer once an hour at most. STOP always unsubscribes first.',
                )}
            </p>
        </div>
    );
}
