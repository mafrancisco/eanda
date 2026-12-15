<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { KeyRound, Pencil, Plus, Power, Search } from '@lucide/vue';
import { ref } from 'vue';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DataTable from '@/components/app/DataTable.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';
import { formatDateTime } from '@/lib/format';
import {
    create,
    edit,
    index,
    resetPassword,
    status,
} from '@/routes/admin/users';
import type { BranchOption, Paginated } from '@/types';

type UserRow = {
    id: number;
    name: string;
    username: string;
    email: string | null;
    phone: string | null;
    role: string | null;
    branches: BranchOption[];
    is_active: boolean;
    last_login_at: string | null;
    can: { edit: boolean; administer: boolean };
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Users & Staff', href: index() }] },
});

const props = defineProps<{
    users: Paginated<UserRow>;
    filters: {
        search?: string;
        branch_id?: number;
        role?: string;
        status?: string;
    };
    branches: BranchOption[];
    roles: string[];
    can: { create: boolean };
}>();

const { filters } = useFilters(index.url(), {
    search: props.filters.search ?? null,
    branch_id: props.filters.branch_id ? Number(props.filters.branch_id) : null,
    role: props.filters.role ?? null,
    status: props.filters.status ?? null,
});

const columns = [
    { key: 'name', label: 'Employee' },
    { key: 'role', label: 'Role' },
    { key: 'branches', label: 'Branches', hideOnMobile: true },
    { key: 'last_login_at', label: 'Last sign-in', hideOnMobile: true },
    { key: 'status', label: 'Status' },
    { key: 'actions', label: '', class: 'text-right' },
];

type Action = 'toggle' | 'reset';
const target = ref<UserRow | null>(null);
const action = ref<Action>('toggle');
const confirmOpen = ref(false);
const processing = ref(false);
const error = ref<string | undefined>();

function ask(user: UserRow, kind: Action): void {
    target.value = user;
    action.value = kind;
    error.value = undefined;
    confirmOpen.value = true;
}

function run(reason: string | null): void {
    if (!target.value) {
        return;
    }

    const options = {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
        onSuccess: () => (confirmOpen.value = false),
        onError: (errors: Record<string, string>) =>
            (error.value = Object.values(errors)[0]),
    };

    if (action.value === 'reset') {
        router.post(resetPassword.url(target.value.id), {}, options);
    } else {
        router.patch(
            status.url(target.value.id),
            { is_active: !target.value.is_active, reason },
            options,
        );
    }
}
</script>

<template>
    <Head title="Users & Staff" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Users & Staff"
            description="Employee accounts, roles and branch assignments."
        >
            <template #actions>
                <Button v-if="can.create" as-child>
                    <Link :href="create()"><Plus /> Add employee</Link>
                </Button>
            </template>
        </PageHeader>

        <div class="grid gap-2 sm:grid-cols-[1fr_12rem_12rem_10rem]">
            <div class="relative">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    placeholder="Search name, username, email or phone"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.branch_id"
                placeholder="All branches"
                :options="branches.map((b) => ({ value: b.id, label: b.name }))"
            />
            <NativeSelect
                v-model="filters.role"
                placeholder="All roles"
                :options="roles.map((r) => ({ value: r, label: r }))"
            />
            <NativeSelect
                v-model="filters.status"
                placeholder="All statuses"
                :options="[
                    { value: 'active', label: 'Active' },
                    { value: 'inactive', label: 'Inactive' },
                ]"
            />
        </div>

        <DataTable :columns="columns" :rows="users">
            <template #cell-name="{ row }">
                <p class="font-medium">{{ row.name }}</p>
                <p class="text-xs text-muted-foreground">
                    {{ row.username }}
                    <template v-if="row.phone"> · {{ row.phone }}</template>
                </p>
            </template>
            <template #cell-branches="{ row }">
                <div class="flex flex-wrap gap-1">
                    <span
                        v-for="branch in row.branches"
                        :key="branch.id"
                        class="rounded bg-muted px-1.5 py-0.5 text-xs"
                        :title="branch.name"
                        >{{ branch.code }}</span
                    >
                </div>
            </template>
            <template #cell-last_login_at="{ row }">
                <span class="text-muted-foreground">{{
                    row.last_login_at
                        ? formatDateTime(row.last_login_at)
                        : 'Never'
                }}</span>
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
                    <template v-if="row.can.administer">
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="`Reset password of ${row.name}`"
                            @click="ask(row, 'reset')"
                        >
                            <KeyRound />
                        </Button>
                        <Button
                            variant="ghost"
                            size="icon-sm"
                            :aria-label="
                                row.is_active
                                    ? `Deactivate ${row.name}`
                                    : `Activate ${row.name}`
                            "
                            @click="ask(row, 'toggle')"
                        >
                            <Power
                                :class="
                                    row.is_active
                                        ? 'text-destructive'
                                        : 'text-emerald-600'
                                "
                            />
                        </Button>
                    </template>
                </div>
            </template>
        </DataTable>
    </div>

    <ConfirmDialog
        v-model:open="confirmOpen"
        :title="
            action === 'reset'
                ? `Reset the password of ${target?.name}?`
                : target?.is_active
                  ? `Deactivate ${target?.name}?`
                  : `Activate ${target?.name}?`
        "
        :description="
            action === 'reset'
                ? 'A new temporary password is generated and the employee is signed out everywhere. They must change it at next sign-in.'
                : target?.is_active
                  ? 'The employee is signed out immediately and cannot sign in until reactivated.'
                  : 'The employee can sign in again.'
        "
        :confirm-label="
            action === 'reset'
                ? 'Reset password'
                : target?.is_active
                  ? 'Deactivate'
                  : 'Activate'
        "
        :destructive="action === 'toggle' && target?.is_active"
        :require-reason="action === 'toggle' && target?.is_active"
        :processing="processing"
        :error="error"
        @confirm="run"
    />
</template>
