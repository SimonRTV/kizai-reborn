import type { LucideIcon } from '@lucide/vue';
import {
    Boxes,
    CalendarDays,
    ChartGantt,
    Clapperboard,
    ClipboardCheck,
    LayoutGrid,
    PackageSearch,
    QrCode,
    ScrollText,
    Settings,
    Tags,
    TriangleAlert,
    Truck,
    Wrench,
} from '@lucide/vue';

/**
 * Maps the icon keys of server-built material navigation items
 * (`navigation.material[].icon`) to lucide components.
 */
export const materialNavigationIcons: Record<string, LucideIcon> = {
    'qr-code': QrCode,
    'calendar-days': CalendarDays,
    'chart-gantt': ChartGantt,
    clapperboard: Clapperboard,
    'package-search': PackageSearch,
    boxes: Boxes,
    truck: Truck,
    'clipboard-check': ClipboardCheck,
    'triangle-alert': TriangleAlert,
    wrench: Wrench,
    'scroll-text': ScrollText,
    tags: Tags,
    settings: Settings,
};

export function materialNavigationIcon(key: string): LucideIcon {
    return materialNavigationIcons[key] ?? LayoutGrid;
}
