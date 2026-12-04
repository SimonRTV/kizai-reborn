import type { InertiaLinkProps } from '@inertiajs/vue3';
import type { LucideIcon } from '@lucide/vue';

export type BreadcrumbItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
};

export type NavItem = {
    title: string;
    href: NonNullable<InertiaLinkProps['href']>;
    icon?: LucideIcon;
    isExternal?: boolean;
    isActive?: boolean;
};

/**
 * A station-scoped navigation item built on the server by
 * `BuildMaterialNavigation`. `icon` is a key of `materialNavigationIcons`.
 */
export type MaterialNavItem = {
    key: string;
    title: string;
    href: string;
    icon: string;
    group: 'workspace' | 'administration';
};

export type SidebarFooterLink = {
    title: string;
    url: string;
};

export type FrontendNavigationChild = {
    label: string;
    url: string;
    description: string;
};

export type FrontendNavigationItem = {
    type: 'link' | 'group';
    label: string;
    url: string | null;
    children: FrontendNavigationChild[];
};

export type FrontendNavigationDestination = {
    label: string;
    url: string;
};

export type FrontendNavigationDestinations = {
    home: FrontendNavigationDestination;
    sections: FrontendNavigationDestination[];
    pages: FrontendNavigationDestination[];
};
