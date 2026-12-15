<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ChevronDown, ChevronRight, Search } from '@lucide/vue';
import { ref } from 'vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime } from '@/lib/format';
import { index } from '@/routes/admin/audit';
import type { Paginated } from '@/types';

type LogRow = {
    id: number;
    event: string;
    subject: string | null;
    user: string | null;
    branch: string | null;
    old_values: Record<string, unknown> | null;
    new_values: Record<string, unknown> | null;
    reason: string | null;
    ip_address: string | null;
    created_at: string;
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Audit Trail', href: index() }] },
});

const props = defineProps<{
    logs: Paginated<LogRow>;
    filters: Record<string, string | number | undefined>;
    events: string[];
    users: { id: number; name: string }[];
    branches: { id: number; name: string }[];
}>();

const { filters } = useFilters(index.url(), {
    search: (props.filters.search as string) ?? null,
    event: (props.filters.event as string) ?? null,
    user_id: props.filters.user_id ? Number(props.filters.user_id) : null,
    branch_id: props.filters.branch_id ? Number(props.filters.branch_id) : null,
    from: (props.filters.from as string) ?? null,
    to: (props.filters.to as string) ?? null,
});

const columns = [
    { key: 'expand', label: '', class: 'w-8' },
    { key: 'created_at', label: 'When' },
    { key: 'event', label: 'Event' },
    { key: 'user', label: 'By', hideOnMobile: true },
    { key: 'branch', label: 'Branch', hideOnMobile: true },
    { key: 'subject', label: 'Record', hideOnMobile: true },
];

const expanded = ref(new Set<number>());

function toggle(id: number): void {
    const next = new Set(expanded.value);

    if (next.has(id)) {
        next.delete(id);
    } else {
        next.add(id);
    }

    expanded.value = next;
}

function keys(row: LogRow): string[] {
    return [
        ...new Set([
            ...Object.keys(row.old_values ?? {}),
            ...Object.keys(row.new_values ?? {}),
        ]),
    ];
}

function show(value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return typeof value === 'object' ? JSON.stringify(value) : String(value);
}
</script>

<template>
    <Head title="Audit Trail" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Audit Trail"
            description="A tamper-evident record of changes. Entries cannot be edited or deleted."
        />

        <div class="grid gap-2 sm:grid-cols-3 lg:grid-cols-6">
            <div class="relative sm:col-span-3 lg:col-span-2">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search event or reason"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.event"
                placeholder="All events"
                :options="events.map((e) => ({ value: e, label: e }))"
            />
            <NativeSelect
                v-model="filters.user_id"
                placeholder="All users"
                :options="users.map((u) => ({ value: u.id, label: u.name }))"
            />
            <Input v-model="filters.from" type="date" aria-label="From date" />
            <Input v-model="filters.to" type="date" aria-label="To date" />
            <NativeSelect
                v-if="branches.length > 1"
                v-model="filters.branch_id"
                placeholder="All branches"
                :options="branches.map((b) => ({ value: b.id, label: b.name }))"
            />
        </div>

        <DataTable :columns="columns" :rows="logs">
            <template #cell-expand="{ row }">
                <button
                    type="button"
                    class="text-muted-foreground"
                    :aria-label="
                        expanded.has(row.id) ? 'Hide details' : 'Show details'
                    "
                    @click="toggle(row.id)"
                >
                    <ChevronDown v-if="expanded.has(row.id)" class="size-4" />
                    <ChevronRight v-else class="size-4" />
                </button>
            </template>
            <template #cell-created_at="{ row }">
                <span class="whitespace-nowrap">{{
                    formatDateTime(row.created_at)
                }}</span>
            </template>
            <template #cell-event="{ row }">
                <code class="text-xs">{{ row.event }}</code>
                <p v-if="row.reason" class="mt-1 text-xs text-muted-foreground">
                    Reason: {{ row.reason }}
                </p>
                <div
                    v-if="expanded.has(row.id)"
                    class="mt-3 overflow-x-auto rounded-md border text-xs"
                >
                    <table v-if="keys(row).length" class="w-full">
                        <thead class="bg-muted/50 text-left">
                            <tr>
                                <th class="px-2 py-1">Field</th>
                                <th class="px-2 py-1">Before</th>
                                <th class="px-2 py-1">After</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="key in keys(row)" :key="key">
                                <td class="px-2 py-1 font-medium">{{ key }}</td>
                                <td
                                    class="px-2 py-1 break-all text-muted-foreground"
                                >
                                    {{ show(row.old_values?.[key]) }}
                                </td>
                                <td class="px-2 py-1 break-all">
                                    {{ show(row.new_values?.[key]) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-else class="p-2 text-muted-foreground">
                        No field changes recorded.
                    </p>
                    <p class="border-t px-2 py-1 text-muted-foreground">
                        IP {{ row.ip_address ?? 'n/a' }} ·
                        {{ row.subject ?? 'No record' }}
                    </p>
                </div>
            </template>
            <template #cell-user="{ row }">{{ row.user ?? 'System' }}</template>
        </DataTable>
    </div>
</template>
