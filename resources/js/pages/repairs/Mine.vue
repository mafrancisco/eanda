<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import EmptyState from '@/components/app/EmptyState.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import RepairStatusBadge from '@/components/app/RepairStatusBadge.vue';
import { formatDate } from '@/lib/format';
import { index, mine, show } from '@/routes/repairs';

type Job = {
    id: number;
    tracking_number: string;
    customer: string;
    device: string;
    priority: string;
    estimated_completion_at: string | null;
    is_overdue: boolean;
};

defineProps<{
    columns: {
        status: { code: string; label: string; color: string };
        jobs: Job[];
    }[];
    total: number;
    overdue: number;
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Repairs', href: index() },
            { title: 'My jobs', href: mine() },
        ],
    },
});
</script>

<template>
    <Head title="My jobs" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="My jobs"
            :description="`${total} open ${total === 1 ? 'job' : 'jobs'} assigned to you${overdue ? `, ${overdue} overdue` : ''}.`"
        />

        <EmptyState
            v-if="total === 0"
            title="Nothing assigned to you"
            description="Jobs assigned to you appear here, grouped by status."
        />

        <div v-else class="flex gap-4 overflow-x-auto pb-2">
            <section
                v-for="column in columns"
                :key="column.status.code"
                class="flex w-72 shrink-0 flex-col gap-3 rounded-xl border bg-muted/30 p-3"
                :aria-label="column.status.label"
            >
                <header class="flex items-center justify-between">
                    <RepairStatusBadge :status="column.status" />
                    <span class="text-xs text-muted-foreground">{{
                        column.jobs.length
                    }}</span>
                </header>

                <p
                    v-if="column.jobs.length === 0"
                    class="py-4 text-center text-xs text-muted-foreground"
                >
                    None
                </p>

                <Link
                    v-for="job in column.jobs"
                    :key="job.id"
                    :href="show(job.id)"
                    class="rounded-lg border bg-card p-3 text-sm shadow-xs hover:border-primary/50"
                    :class="job.is_overdue ? 'border-destructive/60' : ''"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-medium">{{
                            job.tracking_number
                        }}</span>
                        <span
                            v-if="job.priority === 'urgent'"
                            class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800 dark:bg-red-500/15 dark:text-red-300"
                            >Urgent</span
                        >
                    </div>
                    <p class="mt-1">{{ job.customer }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ job.device }}
                    </p>
                    <p
                        class="mt-2 text-xs"
                        :class="
                            job.is_overdue
                                ? 'font-medium text-destructive'
                                : 'text-muted-foreground'
                        "
                    >
                        Due {{ formatDate(job.estimated_completion_at) }}
                        <span v-if="job.is_overdue">· Overdue</span>
                    </p>
                </Link>
            </section>
        </div>
    </div>
</template>
