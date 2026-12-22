<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Boxes, ChevronRight, Landmark, Wrench } from '@lucide/vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { index, show } from '@/routes/reports';

defineProps<{
    groups: Record<
        string,
        { key: string; title: string; description: string }[]
    >;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Reports', href: index() }] },
});

const meta: Record<string, { title: string; icon: typeof Landmark }> = {
    financial: { title: 'Financial', icon: Landmark },
    repairs: { title: 'Repairs', icon: Wrench },
    inventory: { title: 'Inventory', icon: Boxes },
};
</script>

<template>
    <Head title="Reports" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Reports"
            description="Every report can be filtered, printed and exported. Figures come straight from the records, the same ones the dashboard uses."
        />

        <section
            v-for="(reports, group) in groups"
            :key="group"
            class="flex flex-col gap-3"
        >
            <h2
                class="flex items-center gap-2 text-sm font-semibold tracking-wide text-muted-foreground uppercase"
            >
                <component :is="meta[group]?.icon" class="size-4" />
                {{ meta[group]?.title ?? group }}
            </h2>
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                <Link
                    v-for="r in reports"
                    :key="r.key"
                    :href="show(r.key)"
                    class="group flex items-start justify-between gap-3 rounded-xl border bg-card p-4 transition-colors hover:border-foreground/20 hover:bg-muted/40"
                >
                    <span>
                        <span class="block font-medium">{{ r.title }}</span>
                        <span
                            class="mt-1 block text-sm text-muted-foreground"
                            >{{ r.description }}</span
                        >
                    </span>
                    <ChevronRight
                        class="mt-1 size-4 shrink-0 text-muted-foreground transition-transform group-hover:translate-x-0.5"
                    />
                </Link>
            </div>
        </section>
    </div>
</template>
