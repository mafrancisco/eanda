<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { computed, useAttrs } from 'vue';
import PageHeader from '@/components/app/PageHeader.vue';
import OverviewDashboard from '@/components/dashboard/OverviewDashboard.vue';
import RoleDashboards from '@/components/dashboard/RoleDashboards.vue';
import { dashboard } from '@/routes';

// The server picks the view. The rest of the props belong to that view's component and are passed straight through.
defineOptions({
    inheritAttrs: false,
    layout: { breadcrumbs: [{ title: 'Dashboard', href: dashboard() }] },
});

const props = defineProps<{
    view: 'overview' | 'cashier' | 'technician' | 'inventory' | 'basic';
    role?: string | null;
    branch?: { id: number; code: string; name: string } | null;
}>();

const attrs = useAttrs();
// The overview's own props arrive as attributes. Its component checks their shape.
const overviewProps = computed(
    () => attrs as unknown as InstanceType<typeof OverviewDashboard>['$props'],
);

const page = usePage();
const firstName = computed(() => page.props.auth.user.name.split(' ')[0] ?? '');
const greeting = computed(() => {
    const h = new Date().getHours();
    return h < 12 ? 'Good morning' : h < 18 ? 'Good afternoon' : 'Good evening';
});
const subtitle = computed(() =>
    props.view === 'overview'
        ? 'How the business is doing. Every figure comes from the records and opens the report behind it.'
        : `${props.role ?? 'Staff'}${props.branch ? ` · ${props.branch.name}` : ''}`,
);
</script>

<template>
    <Head title="Dashboard" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="`${greeting}, ${firstName}`"
            :description="subtitle"
        />
        <OverviewDashboard
            v-if="view === 'overview'"
            v-bind="overviewProps"
            :branch="branch ?? null"
        />
        <RoleDashboards v-else v-bind="$attrs" :view="view" />
    </div>
</template>
