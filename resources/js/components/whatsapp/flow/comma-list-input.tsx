import { useState } from 'react';
import { Input } from '@/components/ui/input';

/** Several short values typed in one field, separated by commas. */
export function CommaListInput({
    value,
    onChange,
    ...props
}: {
    value: string[];
    onChange: (values: string[]) => void;
} & Pick<
    React.ComponentProps<'input'>,
    'id' | 'placeholder' | 'aria-label' | 'aria-invalid'
>) {
    const [text, setText] = useState(value.join(', '));

    return (
        <Input
            {...props}
            value={text}
            onChange={(e) => {
                setText(e.target.value);
                onChange(
                    e.target.value
                        // The Arabic comma too.
                        .split(/[,،]/)
                        .map((item) => item.trim())
                        .filter(Boolean),
                );
            }}
        />
    );
}
