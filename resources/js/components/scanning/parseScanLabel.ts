/** Parse only equipment and kit links issued by this Kizai installation. */
export function parseScanLabel(value: string, origin: string) {
    try {
        const url = new URL(value, origin);
        const match =
            /^\/scan\/(equipment|kits)\/([0-9a-hjkmnp-tv-z]{26})\/?$/i.exec(
                url.pathname,
            );

        if (url.origin === origin && match) {
            const type =
                match[1].toLowerCase() === 'equipment' ? 'equipment' : 'kit';

            return { type, id: match[2].toLowerCase() } as const;
        }
    } catch {
        // A malformed label cannot identify a local asset.
    }

    return null;
}
