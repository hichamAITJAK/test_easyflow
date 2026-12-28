import { useLayoutEffect, useRef } from 'react';
import type { RefObject } from 'react';

/**
 * Makes a chat fill what is left of the screen between the shell's
 * header and, on a phone, the menu bar at the bottom. Neither is the
 * same for everyone (a sidebar for the admin, a top menu for agents,
 * other shells for platform staff), so both are measured, not assumed.
 * Put the ref it returns on the chat's frame.
 */
export function useFillHeight(): RefObject<HTMLDivElement | null> {
    const frame = useRef<HTMLDivElement>(null);

    useLayoutEffect(() => {
        const element = frame.current;

        if (!element) {
            return;
        }

        const fit = () => {
            const top = Math.max(
                0,
                Math.round(
                    element.getBoundingClientRect().top + window.scrollY,
                ),
            );

            const bar = document.querySelector('[data-bottom-bar]');
            const bottom = bar
                ? Math.round(bar.getBoundingClientRect().height)
                : 0;
            // The layout keeps room under every page for that bar; this
            // page ends exactly at it, so give the room back.
            const reserved = element.parentElement
                ? parseFloat(
                      getComputedStyle(element.parentElement).paddingBottom,
                  ) || 0
                : 0;

            element.style.height = `calc(100dvh - ${top + bottom}px)`;
            element.style.marginBottom = reserved ? `-${reserved}px` : '';
        };

        fit();
        window.addEventListener('resize', fit);

        return () => window.removeEventListener('resize', fit);
    }, []);

    return frame;
}
