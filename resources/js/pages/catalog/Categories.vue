<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Check, Pencil, Plus, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import DataTable from '@/components/app/DataTable.vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import * as productCategories from '@/routes/catalog/product-categories';
import * as serviceCategories from '@/routes/catalog/service-categories';

type Item = {
    id: number;
    name: string;
    parent_id: number | null;
    parent_name: string | null;
    is_active: boolean;
    usage_count: number;
};

const props = defineProps<{
    kind: 'product' | 'service';
    title: string;
    description: string;
    items: Item[];
    can: { manage: boolean };
}>();

defineOptions({ layout: { breadcrumbs: [{ title: 'Catalog', href: '#' }] } });

const routes = computed(() =>
    props.kind === 'product' ? productCategories : serviceCategories,
);
const hasParent = computed(() => props.kind === 'product');
const parents = computed(() =>
    props.items
        .filter((i) => i.parent_id === null)
        .map((i) => ({ value: i.id, label: i.name })),
);

const columns = computed(() => [
    { key: 'name', label: 'Category' },
    ...(hasParent.value ? [{ key: 'parent_name', label: 'Parent' }] : []),
    {
        key: 'usage_count',
        label: props.kind === 'product' ? 'Products' : 'Services',
    },
    { key: 'status', label: 'Status' },
    { key: 'actions', label: '', class: 'text-right' },
]);

const addForm = useForm({
    name: '',
    parent_id: null as number | null,
    is_active: true,
});

function add(): void {
    addForm.post(routes.value.store.url(), {
        preserveScroll: true,
        onSuccess: () => addForm.reset(),
    });
}

const editingId = ref<number | null>(null);
const editForm = useForm({
    name: '',
    parent_id: null as number | null,
    is_active: true,
});

function startEdit(item: Item): void {
    editingId.value = item.id;
    editForm.clearErrors();
    editForm.name = item.name;
    editForm.parent_id = item.parent_id;
    editForm.is_active = item.is_active;
}

function saveEdit(): void {
    if (editingId.value === null) {
        return;
    }

    editForm.put(routes.value.update.url(editingId.value), {
        preserveScroll: true,
        onSuccess: () => (editingId.value = null),
    });
}

function toggle(item: Item): void {
    router.put(
        routes.value.update.url(item.id),
        {
            name: item.name,
            parent_id: item.parent_id,
            is_active: !item.is_active,
        },
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head :title="title" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader :title="title" :description="description" />

        <Card v-if="can.manage">
            <CardHeader
                ><CardTitle class="text-base"
                    >Add category</CardTitle
                ></CardHeader
            >
            <CardContent>
                <form
                    class="grid items-start gap-4 sm:grid-cols-[1fr_1fr_auto]"
                    @submit.prevent="add"
                >
                    <FormField
                        label="Name"
                        for="new-name"
                        :error="addForm.errors.name"
                        required
                    >
                        <Input id="new-name" v-model="addForm.name" />
                    </FormField>
                    <FormField
                        v-if="hasParent"
                        label="Parent category"
                        for="new-parent"
                        :error="addForm.errors.parent_id"
                    >
                        <NativeSelect
                            id="new-parent"
                            v-model="addForm.parent_id"
                            placeholder="None (top level)"
                            :options="parents"
                        />
                    </FormField>
                    <div v-else />
                    <Button
                        type="submit"
                        class="sm:mt-[1.65rem]"
                        :disabled="addForm.processing"
                    >
                        <Spinner v-if="addForm.processing" /><Plus v-else />
                        Add
                    </Button>
                </form>
            </CardContent>
        </Card>

        <DataTable
            :columns="columns"
            :rows="items"
            empty-title="No categories yet"
            empty-description="Add the first category above."
        >
            <template #cell-name="{ row }">
                <div v-if="editingId === row.id" class="space-y-1">
                    <Input v-model="editForm.name" />
                    <p
                        v-if="editForm.errors.name"
                        class="text-xs text-destructive"
                    >
                        {{ editForm.errors.name }}
                    </p>
                </div>
                <span v-else class="font-medium">{{ row.name }}</span>
            </template>
            <template #cell-parent_name="{ row }">
                <div v-if="editingId === row.id" class="space-y-1">
                    <NativeSelect
                        v-model="editForm.parent_id"
                        placeholder="None (top level)"
                        :options="parents.filter((p) => p.value !== row.id)"
                    />
                    <p
                        v-if="editForm.errors.parent_id"
                        class="text-xs text-destructive"
                    >
                        {{ editForm.errors.parent_id }}
                    </p>
                </div>
                <span v-else>{{ row.parent_name ?? '—' }}</span>
            </template>
            <template #cell-status="{ row }">
                <StatusBadge :active="row.is_active" />
            </template>
            <template #cell-actions="{ row }">
                <div v-if="can.manage" class="flex justify-end gap-1">
                    <template v-if="editingId === row.id">
                        <Button
                            size="icon-sm"
                            variant="ghost"
                            aria-label="Save"
                            :disabled="editForm.processing"
                            @click="saveEdit"
                            ><Check
                        /></Button>
                        <Button
                            size="icon-sm"
                            variant="ghost"
                            aria-label="Cancel"
                            @click="editingId = null"
                            ><X
                        /></Button>
                    </template>
                    <template v-else>
                        <Button
                            size="icon-sm"
                            variant="ghost"
                            :aria-label="`Rename ${row.name}`"
                            @click="startEdit(row)"
                            ><Pencil
                        /></Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            @click="toggle(row)"
                            >{{
                                row.is_active ? 'Deactivate' : 'Activate'
                            }}</Button
                        >
                    </template>
                </div>
            </template>
        </DataTable>
    </div>
</template>
