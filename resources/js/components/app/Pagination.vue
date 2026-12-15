<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import type { PaginationLink } from '@/types';

defineProps<{
    links: PaginationLink[];
    from: number | null;
    to: number | null;
    total: number;
}>();

function label(raw: string): string {
    return raw
        .replace('&laquo; Previous', '‹ Prev')
        .replace('Next &raquo;', 'Next ›');
}
</script>

<template>
    <div
        class="flex flex-col items-center justify-between gap-3 border-t px-4 py-3 text-sm sm:flex-row"
    >
        <p class="text-muted-foreground">
            <template v-if="total > 0">
                Showing {{ from }}–{{ to }} of {{ total }}
            </template>
        </p>
        <nav v-if="links.length > 3" class="flex flex-wrap gap-1">
            <template v-for="(link, i) in links" :key="i">
                <Link
                    v-if="link.url"
                    :href="link.url"
                    preserve-scroll
                    preserve-state
                    class="rounded-md border px-2.5 py-1 hover:bg-accent"
                    :class="{
                        'border-primary bg-primary text-primary-foreground hover:bg-primary':
                            link.active,
                    }"
                    >{{ label(link.label) }}</Link
                >
                <span
                    v-else
                    class="rounded-md border px-2.5 py-1 text-muted-foreground opacity-50"
                    >{{ label(link.label) }}</span
                >
            </template>
        </nav>
    </div>
</template>
