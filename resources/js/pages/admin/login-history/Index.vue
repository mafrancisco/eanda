<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime } from '@/lib/format';
import { index } from '@/routes/admin/login-history';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    user: string | null;
    username: string | null;
    status: string;
    ip_address: string | null;
    user_agent: string | null;
    created_at: string;
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Login History', href: index() }] },
});

const props = defineProps<{
    rows: Paginated<Row>;
    filters: Record<string, string | undefined>;
    statuses: string[];
}>();

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
    from: props.filters.from ?? null,
    to: props.filters.to ?? null,
});

const labels: Record<string, string> = {
    success: 'Signed in',
    failed: 'Wrong credentials',
    inactive: 'Inactive account',
    no_branch: 'No branch assigned',
    locked_out: 'Locked out',
    logout: 'Signed out',
};

const tone: Record<string, string> = {
    success:
        'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300',
    logout: 'bg-zinc-100 text-zinc-700 dark:bg-zinc-500/15 dark:text-zinc-300',
};

const columns = [
    { key: 'created_at', label: 'When' },
    { key: 'username', label: 'Username' },
    { key: 'status', label: 'Result' },
    { key: 'ip_address', label: 'IP address', hideOnMobile: true },
    { key: 'user_agent', label: 'Device', hideOnMobile: true },
];
</script>

<template>
    <Head title="Login History" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Login History"
            description="Every sign-in attempt, sign-out and lockout."
        />

        <div class="grid gap-2 sm:grid-cols-[1fr_12rem_10rem_10rem]">
            <div class="relative">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search username or IP"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                placeholder="All results"
                :options="
                    statuses.map((s) => ({ value: s, label: labels[s] ?? s }))
                "
            />
            <Input v-model="filters.from" type="date" aria-label="From date" />
            <Input v-model="filters.to" type="date" aria-label="To date" />
        </div>

        <DataTable :columns="columns" :rows="rows">
            <template #cell-created_at="{ row }">
                <span class="whitespace-nowrap">{{
                    formatDateTime(row.created_at)
                }}</span>
            </template>
            <template #cell-username="{ row }">
                <p class="font-medium">{{ row.username ?? '—' }}</p>
                <p v-if="row.user" class="text-xs text-muted-foreground">
                    {{ row.user }}
                </p>
            </template>
            <template #cell-status="{ row }">
                <span
                    class="rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="
                        tone[row.status] ??
                        'bg-red-100 text-red-800 dark:bg-red-500/15 dark:text-red-300'
                    "
                    >{{ labels[row.status] ?? row.status }}</span
                >
            </template>
            <template #cell-user_agent="{ row }">
                <span
                    class="line-clamp-1 max-w-xs text-xs text-muted-foreground"
                    :title="row.user_agent ?? ''"
                    >{{ row.user_agent ?? '—' }}</span
                >
            </template>
        </DataTable>
    </div>
</template>
