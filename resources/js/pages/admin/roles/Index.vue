<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Lock, Pencil, Plus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import DataTable from '@/components/app/DataTable.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { create, destroy, edit, index } from '@/routes/admin/roles';

type RoleRow = {
    id: number;
    name: string;
    users_count: number;
    permissions_count: number;
    is_system: boolean;
};

defineOptions({
    layout: { breadcrumbs: [{ title: 'Roles & Permissions', href: index() }] },
});

defineProps<{ roles: RoleRow[] }>();

const columns = [
    { key: 'name', label: 'Role' },
    { key: 'users_count', label: 'Users' },
    { key: 'permissions_count', label: 'Permissions', hideOnMobile: true },
    { key: 'actions', label: '', class: 'text-right' },
];

const target = ref<RoleRow | null>(null);
const confirmOpen = ref(false);
const processing = ref(false);
const error = ref<string | undefined>();

function askDelete(role: RoleRow): void {
    target.value = role;
    error.value = undefined;
    confirmOpen.value = true;
}

function remove(): void {
    if (!target.value) {
        return;
    }

    router.delete(destroy.url(target.value.id), {
        preserveScroll: true,
        onStart: () => (processing.value = true),
        onFinish: () => (processing.value = false),
        onSuccess: () => (confirmOpen.value = false),
        onError: (errors) => (error.value = errors.role),
    });
}
</script>

<template>
    <Head title="Roles & Permissions" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Roles & Permissions"
            description="What each role can do. Branch access is set per employee."
        >
            <template #actions>
                <Button as-child>
                    <Link :href="create()"><Plus /> Add role</Link>
                </Button>
            </template>
        </PageHeader>

        <DataTable :columns="columns" :rows="roles">
            <template #cell-name="{ row }">
                <span class="font-medium">{{ row.name }}</span>
                <span
                    v-if="row.is_system"
                    class="ml-2 inline-flex items-center gap-1 rounded bg-muted px-1.5 py-0.5 text-xs text-muted-foreground"
                    ><Lock class="size-3" /> System</span
                >
            </template>
            <template #cell-actions="{ row }">
                <div class="flex justify-end gap-1">
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        as-child
                        :aria-label="`Edit ${row.name}`"
                    >
                        <Link :href="edit(row.id)"><Pencil /></Link>
                    </Button>
                    <Button
                        v-if="!row.is_system"
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="`Delete ${row.name}`"
                        @click="askDelete(row)"
                    >
                        <Trash2 class="text-destructive" />
                    </Button>
                </div>
            </template>
        </DataTable>
    </div>

    <ConfirmDialog
        v-model:open="confirmOpen"
        :title="`Delete the ${target?.name} role?`"
        description="Only roles without users can be deleted."
        confirm-label="Delete"
        destructive
        :processing="processing"
        :error="error"
        @confirm="remove"
    />
</template>
