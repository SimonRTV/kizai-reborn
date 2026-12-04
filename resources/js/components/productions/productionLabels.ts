import type { ProductionPhase } from '@/types';

export const productionPhaseLabels: Record<ProductionPhase, string> = {
    upcoming: 'À venir',
    current: 'En cours',
    finished: 'Terminée',
    archived: 'Archivée',
};

const dayFormatter = new Intl.DateTimeFormat('fr-CH', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

/** Calendar dates (`Y-m-d`) carry no time: they are formatted as is, without a timezone shift. */
export function formatProductionDay(value: string): string {
    return dayFormatter.format(new Date(`${value.slice(0, 10)}T00:00:00Z`));
}

/** « 12 déc. 2026 » for a single day, « 12 déc. 2026 – 14 déc. 2026 » otherwise. */
export function formatProductionDays(startsOn: string, endsOn: string): string {
    return startsOn.slice(0, 10) === endsOn.slice(0, 10)
        ? formatProductionDay(startsOn)
        : `${formatProductionDay(startsOn)} – ${formatProductionDay(endsOn)}`;
}

/** « MATCH-12 · Match de samedi », or the name alone without a code. */
export function productionLabel(production: {
    code: string | null;
    name: string;
}): string {
    return production.code
        ? `${production.code} · ${production.name}`
        : production.name;
}
