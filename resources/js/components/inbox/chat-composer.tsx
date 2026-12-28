import {
    AlertCircle,
    Image as ImageIcon,
    LayoutTemplate,
    Send,
    X,
} from 'lucide-react';
import {
    useCallback,
    useEffect,
    useImperativeHandle,
    useRef,
    useState,
} from 'react';
import type { Ref } from 'react';
import { clock, sameDay } from '@/components/messages/chat-time';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslation } from '@/hooks/use-translation';
import { shrinkPhoto } from '@/lib/messages-api';
import type { InboxLimits } from '@/types/inbox';

/** WhatsApp takes no other photo. */
const PHOTO_TYPES = ['image/jpeg', 'image/png'];

/** What was being typed to each customer, kept while the page is open. */
const typed = new Map<number, string>();

export type ComposerHandle = { addPhoto: (file: File) => void };

/** Where the team writes: text, one photo, or a template. */
export function ChatComposer({
    ref,
    chatId,
    limits,
    windowUntil,
    onSend,
    onTemplate,
}: {
    ref?: Ref<ComposerHandle>;
    chatId: number;
    limits: InboxLimits;
    windowUntil: string;
    onSend: (body: string, file: File | null) => void;
    onTemplate: () => void;
}) {
    const { t, locale } = useTranslation();
    const [body, setBody] = useState(() => typed.get(chatId) ?? '');
    const [photo, setPhoto] = useState<{ file: File; url: string } | null>(
        null,
    );
    const [preparing, setPreparing] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const field = useRef<HTMLTextAreaElement>(null);
    const picker = useRef<HTMLInputElement>(null);
    const photoUrl = useRef<string | null>(null);

    const putPhoto = useCallback((file: File | null) => {
        if (photoUrl.current) {
            URL.revokeObjectURL(photoUrl.current);
        }

        photoUrl.current = file ? URL.createObjectURL(file) : null;
        setPhoto(file ? { file, url: photoUrl.current! } : null);
    }, []);

    useEffect(
        () => () => {
            if (photoUrl.current) {
                URL.revokeObjectURL(photoUrl.current);
            }
        },
        [],
    );

    const megabytes = Math.round(limits.imageBytes / 1024 / 1024);

    const addPhoto = useCallback(
        (file: File) => {
            setError(null);

            if (!PHOTO_TYPES.includes(file.type)) {
                setError(t('Only photos (JPG, PNG).'));

                return;
            }

            setPreparing(true);
            shrinkPhoto(file, limits.imageSide)
                .then((ready) => {
                    if (ready.size > limits.imageBytes) {
                        setError(
                            t(
                                'This photo is too large. The limit is :size MB.',
                                { size: megabytes },
                            ),
                        );
                    } else {
                        putPhoto(ready);
                    }
                })
                .finally(() => setPreparing(false));
        },
        [limits.imageBytes, limits.imageSide, megabytes, t, putPhoto],
    );

    useImperativeHandle(ref, () => ({ addPhoto }), [addPhoto]);

    const write = (value: string) => {
        setBody(value);

        if (value) {
            typed.set(chatId, value);
        } else {
            typed.delete(chatId);
        }
    };

    const tooLong = photo !== null && body.length > limits.caption;
    const ready =
        !preparing && !tooLong && (body.trim() !== '' || photo !== null);

    const submit = () => {
        if (!ready) {
            return;
        }

        onSend(body.trim(), photo?.file ?? null);
        putPhoto(null);
        setError(null);
        write('');
        field.current?.focus();
    };

    const time = clock(windowUntil, locale);
    const until = sameDay(windowUntil, new Date().toISOString())
        ? time
        : t('tomorrow :time', { time });

    const problem = tooLong
        ? t('With a photo, the text is limited to :count characters.', {
              count: limits.caption,
          })
        : error;

    return (
        <div className="flex-none border-t bg-card px-3 pt-2.5 pb-3">
            {(photo || preparing) && (
                <div className="mb-2">
                    {preparing ? (
                        <span className="flex size-[72px] items-center justify-center rounded-lg border bg-muted">
                            <Spinner />
                        </span>
                    ) : (
                        <span className="relative inline-block">
                            <img
                                src={photo!.url}
                                alt={t('Photo to send')}
                                className="size-[72px] rounded-lg border object-cover"
                            />
                            <button
                                type="button"
                                onClick={() => putPhoto(null)}
                                aria-label={t('Remove photo')}
                                className="absolute -top-1.5 -right-1.5 flex size-6 items-center justify-center rounded-full bg-foreground text-background outline-none focus-visible:ring-3 focus-visible:ring-ring/50"
                            >
                                <X className="size-3.5" strokeWidth={3} />
                            </button>
                        </span>
                    )}
                </div>
            )}

            {problem && (
                <p
                    role="alert"
                    className="mb-2 flex items-center gap-1.5 text-xs font-medium text-destructive-text"
                >
                    <AlertCircle className="size-3.5 flex-none" />
                    {problem}
                </p>
            )}

            <div className="flex items-end gap-1">
                <Tooltip>
                    <TooltipTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon-lg"
                            className="size-10 flex-none rounded-full text-muted-foreground"
                            onClick={() => picker.current?.click()}
                            aria-label={t('Add a photo')}
                        >
                            <ImageIcon className="size-5" />
                        </Button>
                    </TooltipTrigger>
                    <TooltipContent>
                        {t('Add a photo (one per message, :size MB)', {
                            size: megabytes,
                        })}
                    </TooltipContent>
                </Tooltip>
                <Tooltip>
                    <TooltipTrigger asChild>
                        <Button
                            variant="ghost"
                            size="icon-lg"
                            className="size-10 flex-none rounded-full text-muted-foreground"
                            onClick={onTemplate}
                            aria-label={t('Send a template')}
                        >
                            <LayoutTemplate className="size-5" />
                        </Button>
                    </TooltipTrigger>
                    <TooltipContent>{t('Send a template')}</TooltipContent>
                </Tooltip>

                <Textarea
                    ref={field}
                    value={body}
                    rows={1}
                    dir="auto"
                    maxLength={limits.length}
                    placeholder={t('Write to the customer…')}
                    aria-label={t('Write to the customer…')}
                    onChange={(event) => write(event.target.value)}
                    onPaste={(event) => {
                        const file = Array.from(event.clipboardData.files).find(
                            (item) => item.type.startsWith('image/'),
                        );

                        if (file) {
                            event.preventDefault();
                            addPhoto(file);
                        }
                    }}
                    onKeyDown={(event) => {
                        // On a phone Enter makes a new line: the button sends.
                        if (
                            event.key !== 'Enter' ||
                            event.shiftKey ||
                            event.nativeEvent.isComposing ||
                            window.matchMedia('(pointer: coarse)').matches
                        ) {
                            return;
                        }

                        event.preventDefault();
                        submit();
                    }}
                    className="ml-0.5 max-h-36 min-h-10 min-w-0 flex-1 resize-none rounded-[20px] bg-muted/50 px-4 py-2.5 focus-visible:bg-card"
                />

                <Button
                    size="icon-lg"
                    className="ml-0.5 size-10 flex-none rounded-full"
                    disabled={!ready}
                    onClick={submit}
                    aria-label={t('Send')}
                >
                    <Send className="size-[18px]" />
                </Button>
            </div>

            <p className="mt-1.5 px-1 text-xs text-muted-foreground">
                {t('You can write freely until :time.', { time: until })}
            </p>

            <input
                ref={picker}
                type="file"
                accept={PHOTO_TYPES.join(',')}
                hidden
                onChange={(event) => {
                    const file = event.target.files?.[0];

                    if (file) {
                        addPhoto(file);
                    }

                    // The same photo can be chosen again after removing it.
                    event.target.value = '';
                }}
            />
        </div>
    );
}
