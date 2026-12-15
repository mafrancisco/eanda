import { router } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { reactive, watch } from 'vue';

/**
 * Keeps list filters in the query string. Changes reload the page props
 * from the server (filtering always happens server-side).
 */
export function useFilters<T extends Record<string, unknown>>(
    url: string,
    initial: T,
) {
    const filters = reactive({ ...initial }) as T;

    const apply = useDebounceFn(() => {
        const query = Object.fromEntries(
            Object.entries(filters).filter(
                ([, v]) => v !== null && v !== undefined && v !== '',
            ),
        ) as Record<string, string | number>;
        router.get(url, query, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }, 300);

    watch(() => ({ ...filters }), apply, { deep: true });

    function reset(): void {
        Object.keys(filters).forEach((key) => {
            (filters as Record<string, unknown>)[key] = null;
        });
    }

    return { filters, reset };
}
