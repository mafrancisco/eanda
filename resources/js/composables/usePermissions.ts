import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/** UI-only permission checks. The server is the authority on access. */
export function usePermissions() {
    const page = usePage();
    const permissions = computed(
        () => new Set(page.props.auth?.user?.permissions ?? []),
    );

    const can = (permission?: string): boolean =>
        !permission || permissions.value.has(permission);

    return { can };
}
