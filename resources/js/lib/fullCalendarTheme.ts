import type { CalendarOptions } from '@fullcalendar/vue3';
import { cn } from '@/lib/utils';

const eventToneClasses: Record<string, string> = {
    draft: 'border-border bg-muted text-muted-foreground',
    requested:
        'border-kizai-mustard/50 bg-kizai-pale-mustard/55 text-kizai-charcoal dark:border-kizai-mustard/50 dark:bg-kizai-mustard/25 dark:text-kizai-pale-mustard',
    approved:
        'border-kizai-mustard bg-kizai-mustard text-kizai-charcoal dark:border-kizai-pale-mustard/70 dark:bg-kizai-mustard/70 dark:text-kizai-charcoal',
    checked_out:
        'border-kizai-jade bg-kizai-jade text-white dark:border-kizai-soft-jade/70 dark:bg-kizai-jade dark:text-white',
    return_pending:
        'border-kizai-terracotta bg-kizai-terracotta text-white dark:border-kizai-terracotta dark:bg-kizai-terracotta/85 dark:text-white',
    completed:
        'border-kizai-soft-jade bg-kizai-soft-jade/65 text-kizai-deep-jade dark:border-kizai-soft-jade/50 dark:bg-kizai-soft-jade/20 dark:text-kizai-soft-jade',
    rejected:
        'border-kizai-terracotta/35 bg-kizai-terracotta/10 text-kizai-terracotta line-through dark:bg-kizai-terracotta/15',
    cancelled:
        'border-border bg-muted/80 text-muted-foreground line-through dark:bg-muted/70',
};

function eventTone(status: unknown): string {
    return eventToneClasses[String(status)] ?? eventToneClasses.draft;
}

/** Border, background and text classes of a reservation status, shared by the calendars and the planning. */
export function reservationStatusTone(status: string): string {
    return eventTone(status);
}

/*
 * FullCalendar's skeleton.css forces the inline-end, top and bottom borders of grid cells to 0 (and the
 * inline-start border of the first column): cells only draw their inline-start (left) border, rows their
 * bottom border (except the last one), and the header/body separator is the header divider.
 */
export const kizaiFullCalendarTheme: CalendarOptions = {
    className: 'font-sans text-foreground',
    viewClass:
        'overflow-hidden rounded-xl border border-border bg-card shadow-sm',
    tableClass: 'w-full border-separate border-spacing-0',
    tableHeaderClass: 'bg-muted/55',
    tableBodyClass: 'bg-card',
    dayHeaderDividerClass: 'border-t border-border',
    dayHeaderClass: 'border-l border-border text-muted-foreground',
    dayHeaderInnerClass:
        'flex items-center justify-center px-2 py-3 text-[11px] font-semibold tracking-[0.12em] uppercase',
    dayRowClass: 'border-b border-border',
    dayCellClass: (info) =>
        cn(
            'border-border hover:bg-accent/25 border-l transition-colors',
            info.isOther && 'bg-muted/30 text-muted-foreground/65',
            info.isToday && 'bg-kizai-soft-jade/15 dark:bg-kizai-soft-jade/10',
        ),
    dayCellInnerClass: 'min-h-32 p-1.5',
    dayCellTopClass: 'mb-1 flex justify-end',
    dayCellTopInnerClass: (info) =>
        cn(
            'flex size-7 items-center justify-center rounded-md text-xs font-semibold tabular-nums transition-colors',
            info.isToday
                ? 'bg-primary text-primary-foreground shadow-sm'
                : 'text-foreground group-hover:bg-accent group-hover:text-accent-foreground',
            info.isOther && !info.isToday && 'text-muted-foreground/60',
        ),
    eventClass: (info) =>
        cn(
            'focus-visible:ring-ring cursor-pointer border transition-[filter,transform,box-shadow] outline-none hover:brightness-[0.97] focus-visible:ring-2 focus-visible:ring-offset-1 active:scale-[0.99]',
            eventTone(info.event.extendedProps.status),
        ),
    rowEventClass: 'mx-1 my-0.5 min-w-0 overflow-hidden rounded-md shadow-xs',
    rowEventInnerClass:
        'flex min-w-0 items-center gap-1.5 overflow-hidden px-2 py-1.5',
    blockEventClass: 'overflow-hidden rounded-md shadow-xs',
    blockEventInnerClass:
        'flex min-w-0 items-center gap-1.5 overflow-hidden px-2 py-1.5',
    eventTimeClass:
        'shrink-0 text-[10px] font-semibold tabular-nums opacity-75',
    eventTitleClass: 'min-w-0 truncate text-[11px] font-semibold',
    rowMoreLinkClass:
        'mx-1 my-0.5 cursor-pointer rounded-md border border-border bg-muted/70 text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
    rowMoreLinkInnerClass: 'block px-2 py-1 text-[11px] font-semibold',
    columnMoreLinkClass:
        'mx-1 my-0.5 cursor-pointer rounded-md border border-border bg-muted/70 text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
    columnMoreLinkInnerClass: 'block px-2 py-1 text-[11px] font-semibold',
    popoverClass:
        'overflow-hidden rounded-xl border border-border bg-popover p-2 text-popover-foreground shadow-xl',
    popoverCloseClass:
        'flex size-8 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
    listDaysClass: 'grid gap-4 bg-background p-3 sm:p-4',
    listDayClass: 'grid gap-2',
    listDayHeaderClass:
        'sticky top-0 z-10 rounded-lg border border-border bg-muted/90 backdrop-blur-sm',
    listDayHeaderInnerClass:
        'flex items-center justify-between gap-3 px-3 py-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase',
    listDayBodyClass: 'grid gap-2',
    listItemEventClass: (info) =>
        cn(
            'focus-visible:ring-ring cursor-pointer overflow-hidden rounded-xl border shadow-xs transition-[filter,transform,box-shadow] hover:brightness-[0.98] focus-visible:ring-2 focus-visible:outline-none active:scale-[0.995]',
            eventTone(info.event.extendedProps.status),
        ),
    listItemEventInnerClass: 'block min-w-0 px-3 py-3 sm:px-4',
    noEventsClass:
        'rounded-xl border border-dashed border-border bg-card p-12 text-center',
    noEventsInnerClass: 'text-sm text-muted-foreground',
    highlightClass: 'bg-kizai-soft-jade/25 dark:bg-kizai-soft-jade/15',
    navLinkClass:
        'rounded-md outline-none focus-visible:ring-2 focus-visible:ring-ring',
};

/**
 * Class options of the week (time grid) view, added to the shared theme's classes (never replacing them).
 */
export const kizaiTimeGridTheme: CalendarOptions = {
    dayCellInnerClass: 'min-h-10! p-1!',
    allDayHeaderInnerClass:
        'text-muted-foreground px-2 py-2 text-[11px] font-semibold',
    allDayDividerClass: 'border-border border-t',
    slotHeaderClass: 'border-border border-t',
    slotHeaderInnerClass:
        'text-muted-foreground px-2 py-1 text-[11px] font-medium tabular-nums',
    slotLaneClass: 'border-border h-10 border-t',
    dayLaneClass: (info) =>
        info.isToday
            ? 'border-border bg-kizai-soft-jade/15 dark:bg-kizai-soft-jade/10 border-l'
            : 'border-border border-l',
    dayLaneInnerClass: 'px-0.5',
    columnEventClass: 'mx-px',
    // Top-aligns the stacked time and title of a column event (the shared theme centres row events).
    blockEventInnerClass: 'items-start! px-1.5! py-1!',
    nowIndicatorLineClass: 'border-kizai-terracotta border-t-2',
    nowIndicatorHeaderClass: 'bg-kizai-terracotta size-2 rounded-full',
};
