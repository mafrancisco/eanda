import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/** UI-only permission checks. The server is the authority on access. */
export function usePermissions() {
    const page = usePage();
    const permissions = computed(
        () => new Set(page.props.auth?.user?.permissions ?? []),
    );

    /** A list means "any of these". */
    const can = (permission?: string | string[]): boolean =>
        !permission ||
        (Array.isArray(permission)
            ? permission.some((p) => permissions.value.has(p))
            : permissions.value.has(permission));

    return { can };
}
