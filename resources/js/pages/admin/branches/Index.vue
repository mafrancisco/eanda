<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Pencil, Plus, Power, Search } from '@lucide/vue';
import { ref } from 'vue';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { create, edit, index, status } from '@/routes/admin/branches';
import type { Paginated } from '@/types';

type BranchRow = {
    id: number;
    code: string;
    name: string;
    address: string | null;
    phone: string | null;
    manager: string | null;
    active_staff_count: number;
    is_active: boolean;
    can: { edit: boolean; manage: boolean };
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Branches', href: index() }] },
});

const props = defineProps<{
    branches: Paginated<BranchRow>;
    filters: { search?: string; status?: string };
    can: { create: boolean };
}>();

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    status: props.filters.status ?? null,
});

const columns = [
    { key: 'name', label: 'Branch' },
    { key: 'manager', label: 'Manager', hideOnMobile: true },
    { key: 'phone', label: 'Contact', hideOnMobile: true },
    { key: 'active_staff_count', label: 'Active staff', hideOnMobile: true },
    { key: 'status', label: 'Status' },
    { key: 'actions', label: '', class: 'text-right' },
];

const target = ref<BranchRow | null>(null);
const confirmOpen = ref(false);
const processing = ref(false);
const error = ref<string | undefined>();

function askToggle(branch: BranchRow): void {
    target.value = branch;
    error.value = undefined;
    confirmOpen.value = true;
}

function toggle(reason: string | null): void {
    if (!target.value) {
        return;
    }

    router.patch(
        status.url(target.value.id),
        { is_active: !target.value.is_active, reason },
        {
            preserveScroll: true,
            onStart: () => (processing.value = true),
            onFinish: () => (processing.value = false),
            onSuccess: () => (confirmOpen.value = false),
            onError: (errors) =>
                (error.value = errors.is_active ?? errors.reason),
        },
    );
}
</script>

<template>
    <Head title="Branches" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Branches"
            description="Locations of your business. Each branch keeps its own staff, stock and transactions."
        >
            <template #actions>
                <Button v-if="can.create" as-child>
                    <Link :href="create()"><Plus /> Add branch</Link>
                </Button>
            </template>
        </PageHeader>

        <div class="flex flex-col gap-2 sm:flex-row">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search name, code or address"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                class="sm:w-44"
                placeholder="All statuses"
                :options="[
                    { value: 'active', label: 'Active' },
                    { value: 'inactive', label: 'Inactive' },
                ]"
            />
        </div>

        <DataTable :columns="columns" :rows="branches">
            <template #cell-name="{ row }">
                <p class="font-medium">
                    {{ row.name }}
                    <span class="ml-1 text-xs text-muted-foreground">{{
                        row.code
                    }}</span>
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ row.address ?? 'No address' }}
                </p>
            </template>
            <template #cell-manager="{ row }">
                {{ row.manager ?? 'Not assigned' }}
            </template>
            <template #cell-status="{ row }">
                <StatusBadge :active="row.is_active" />
            </template>
            <template #cell-actions="{ row }">
                <div class="flex justify-end gap-1">
                    <Button
                        v-if="row.can.edit"
                        variant="ghost"
                        size="icon-sm"
                        as-child
                        :aria-label="`Edit ${row.name}`"
                    >
                        <Link :href="edit(row.id)"><Pencil /></Link>
                    </Button>
                    <Button
                        v-if="row.can.manage"
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="
                            row.is_active
                                ? `Deactivate ${row.name}`
                                : `Activate ${row.name}`
                        "
                        @click="askToggle(row)"
                    >
                        <Power
                            :class="
                                row.is_active
                                    ? 'text-destructive'
                                    : 'text-emerald-600'
                            "
                        />
                    </Button>
                </div>
            </template>
        </DataTable>
    </div>

    <ConfirmDialog
        v-model:open="confirmOpen"
        :title="
            target?.is_active
                ? `Deactivate ${target?.name}?`
                : `Activate ${target?.name}?`
        "
        :description="
            target?.is_active
                ? 'The branch disappears from branch pickers. Its records stay available in reports and history.'
                : 'The branch becomes available to its assigned staff again.'
        "
        :confirm-label="target?.is_active ? 'Deactivate' : 'Activate'"
        :destructive="target?.is_active"
        :require-reason="target?.is_active"
        :processing="processing"
        :error="error"
        @confirm="toggle"
    />
</template>
