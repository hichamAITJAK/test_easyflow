import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/hooks/use-translation';
import { variableSources } from '@/lib/whatsapp-campaign';
import type {
    WhatsAppTemplate,
    WhatsAppVariableRule,
    WhatsAppVariableSource,
} from '@/types';

/** Step 1: which template, and what fills its variables. */
export function MessageStep({
    name,
    onName,
    template,
    templates,
    onTemplate,
    variables,
    onVariable,
    errors,
}: {
    name: string;
    onName: (name: string) => void;
    template: WhatsAppTemplate | null;
    templates: WhatsAppTemplate[];
    onTemplate: (template: WhatsAppTemplate) => void;
    variables: Record<string, WhatsAppVariableRule>;
    onVariable: (name: string, rule: WhatsAppVariableRule) => void;
    errors: Record<string, string>;
}) {
    const { t } = useTranslation();
    const mentionsStop =
        template !== null &&
        /stop|توقف|recevoir/i.test(
            [
                template.body,
                template.footer,
                ...(template.buttons ?? []).map((b) => b.text),
            ].join(' '),
        );

    return (
        <FieldGroup>
            <div className="grid gap-5 sm:grid-cols-2">
                <Field data-invalid={Boolean(errors.name) || undefined}>
                    <FieldLabel htmlFor="campaign_name">
                        {t('Campaign name')}
                    </FieldLabel>
                    <Input
                        id="campaign_name"
                        value={name}
                        onChange={(e) => onName(e.target.value)}
                        placeholder={t('Summer sale')}
                        maxLength={120}
                        aria-invalid={Boolean(errors.name) || undefined}
                    />
                    <FieldDescription>{t('Only you see it.')}</FieldDescription>
                    <FieldError errors={[{ message: errors.name }]} />
                </Field>
                <Field data-invalid={Boolean(errors.template_id) || undefined}>
                    <FieldLabel htmlFor="campaign_template">
                        {t('Template')}
                    </FieldLabel>
                    <Select
                        value={template ? String(template.id) : ''}
                        onValueChange={(id) => {
                            const next = templates.find(
                                (item) => String(item.id) === id,
                            );

                            if (next) {
                                onTemplate(next);
                            }
                        }}
                    >
                        <SelectTrigger
                            id="campaign_template"
                            className="w-full"
                            aria-invalid={
                                Boolean(errors.template_id) || undefined
                            }
                        >
                            <SelectValue placeholder={t('Choose a template')} />
                        </SelectTrigger>
                        <SelectContent>
                            {templates.map((item) => (
                                <SelectItem
                                    key={item.id}
                                    value={String(item.id)}
                                >
                                    {item.name}
                                    <span className="text-muted-foreground uppercase">
                                        {item.language}
                                    </span>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <FieldDescription>
                        {t('Marketing templates approved by Meta.')}
                    </FieldDescription>
                    <FieldError errors={[{ message: errors.template_id }]} />
                </Field>
            </div>

            {Object.keys(variables).length > 0 && (
                <fieldset className="space-y-4">
                    <legend className="text-sm font-medium">
                        {t('What fills the variables')}
                    </legend>
                    {Object.entries(variables).map(([variable, rule]) => {
                        const error = errors[`variables.${variable}.text`];
                        const id = `variable_${variable}`;

                        return (
                            <div
                                key={variable}
                                className="grid gap-2 sm:grid-cols-[9.5rem_1fr_1fr] sm:items-start"
                            >
                                <code className="pt-2 text-xs text-muted-foreground">
                                    {`{{${variable}}}`}
                                </code>
                                <Select
                                    value={rule.source}
                                    onValueChange={(source) =>
                                        onVariable(variable, {
                                            ...rule,
                                            source: source as WhatsAppVariableSource,
                                        })
                                    }
                                >
                                    <SelectTrigger
                                        className="w-full"
                                        aria-label={t('Source of :name', {
                                            name: variable,
                                        })}
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {variableSources.map((source) => (
                                            <SelectItem
                                                key={source.value}
                                                value={source.value}
                                            >
                                                {t(source.label)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <div className="space-y-1.5">
                                    <Input
                                        id={id}
                                        value={rule.text}
                                        onChange={(e) =>
                                            onVariable(variable, {
                                                ...rule,
                                                text: e.target.value,
                                            })
                                        }
                                        maxLength={200}
                                        aria-label={
                                            rule.source === 'text'
                                                ? t('Text for :name', {
                                                      name: variable,
                                                  })
                                                : t('If :name is missing', {
                                                      name: variable,
                                                  })
                                        }
                                        placeholder={
                                            rule.source === 'text'
                                                ? t('Text to show')
                                                : t('If missing, show')
                                        }
                                        aria-invalid={
                                            Boolean(error) || undefined
                                        }
                                    />
                                    {rule.source !== 'text' && (
                                        <p className="text-xs text-muted-foreground">
                                            {t('Shown when we do not have it.')}
                                        </p>
                                    )}
                                    <FieldError errors={[{ message: error }]} />
                                </div>
                            </div>
                        );
                    })}
                </fieldset>
            )}

            {template && !mentionsStop && (
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Anyone who replies STOP leaves your campaigns. Saying so in the template footer keeps people from reporting your number instead.',
                    )}
                </p>
            )}
        </FieldGroup>
    );
}
