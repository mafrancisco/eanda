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
    isActive?: boolean;
    /** Shown only when the user has this permission, or any one of a list (UI only; the server enforces access). */
    permission?: string | string[];
    /** Path prefix that marks the item active (defaults to href). */
    activePrefix?: string;
};

export type NavGroup = {
    title: string;
    items: NavItem[];
};
