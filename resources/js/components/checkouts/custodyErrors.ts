/**
 * First validation error of a custody form line (`items.{id}.{field}` or `items.{id}.photos.{n}`).
 */
export function custodyItemError(
    errors: Record<string, string | undefined>,
    itemId: number | string,
    fields: string[],
): string | undefined {
    for (const field of fields) {
        const key = `items.${itemId}.${field}`;

        if (errors[key]) {
            return errors[key];
        }

        const nested = Object.entries(errors).find(
            ([candidate, message]) =>
                message && candidate.startsWith(`${key}.`),
        );

        if (nested) {
            return nested[1];
        }
    }

    return undefined;
}
