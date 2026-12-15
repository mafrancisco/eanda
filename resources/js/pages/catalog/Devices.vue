<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import ConfirmDialog from '@/components/app/ConfirmDialog.vue';
import EmptyState from '@/components/app/EmptyState.vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import {
    destroy as destroyBrand,
    store as storeBrand,
} from '@/routes/catalog/devices/brands';
import {
    destroy as destroyModel,
    store as storeModel,
} from '@/routes/catalog/devices/models';

type Brand = {
    id: number;
    name: string;
    models: { id: number; name: string }[];
};

const props = defineProps<{ brands: Brand[]; can: { manage: boolean } }>();

defineOptions({ layout: { breadcrumbs: [{ title: 'Catalog', href: '#' }] } });

const brandForm = useForm({ name: '' });
const modelForm = useForm({ brand_id: null as number | null, name: '' });

function addBrand(): void {
    brandForm.post(storeBrand.url(), {
        preserveScroll: true,
        onSuccess: () => brandForm.reset(),
    });
}

function addModel(): void {
    modelForm.post(storeModel.url(), {
        preserveScroll: true,
        onSuccess: () => modelForm.reset('name'),
    });
}

const target = ref<{
    kind: 'brand' | 'model';
    id: number;
    name: string;
} | null>(null);
const confirmOpen = ref(false);
const error = ref<string | undefined>();

function ask(kind: 'brand' | 'model', id: number, name: string): void {
    target.value = { kind, id, name };
    error.value = undefined;
    confirmOpen.value = true;
}

function remove(): void {
    if (!target.value) {
        return;
    }

    const url =
        target.value.kind === 'brand'
            ? destroyBrand.url(target.value.id)
            : destroyModel.url(target.value.id);

    router.delete(url, {
        preserveScroll: true,
        onSuccess: () => (confirmOpen.value = false),
        onError: (errors) => (error.value = errors.delete),
    });
}

const brandOptions = () =>
    props.brands.map((b) => ({ value: b.id, label: b.name }));
</script>

<template>
    <Head title="Device models" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Device brands and models"
            description="Used to record customer devices and to mark which models a part fits."
        />

        <div v-if="can.manage" class="grid gap-4 lg:grid-cols-2">
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Add brand</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <form
                        class="grid items-start gap-4 sm:grid-cols-[1fr_auto]"
                        @submit.prevent="addBrand"
                    >
                        <FormField
                            label="Brand name"
                            for="brand-name"
                            :error="brandForm.errors.name"
                            required
                        >
                            <Input id="brand-name" v-model="brandForm.name" />
                        </FormField>
                        <Button
                            type="submit"
                            class="sm:mt-[1.65rem]"
                            :disabled="brandForm.processing"
                            ><Plus /> Add</Button
                        >
                    </form>
                </CardContent>
            </Card>
            <Card>
                <CardHeader
                    ><CardTitle class="text-base"
                        >Add model</CardTitle
                    ></CardHeader
                >
                <CardContent>
                    <form
                        class="grid items-start gap-4 sm:grid-cols-[1fr_1fr_auto]"
                        @submit.prevent="addModel"
                    >
                        <FormField
                            label="Brand"
                            for="model-brand"
                            :error="modelForm.errors.brand_id"
                            required
                        >
                            <NativeSelect
                                id="model-brand"
                                v-model="modelForm.brand_id"
                                placeholder="Select brand"
                                :options="brandOptions()"
                            />
                        </FormField>
                        <FormField
                            label="Model name"
                            for="model-name"
                            :error="modelForm.errors.name"
                            required
                        >
                            <Input id="model-name" v-model="modelForm.name" />
                        </FormField>
                        <Button
                            type="submit"
                            class="sm:mt-[1.65rem]"
                            :disabled="modelForm.processing"
                            ><Plus /> Add</Button
                        >
                    </form>
                </CardContent>
            </Card>
        </div>

        <EmptyState
            v-if="brands.length === 0"
            title="No brands yet"
            description="Add a brand, then its models."
        />

        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <Card v-for="brand in brands" :key="brand.id">
                <CardHeader class="flex-row items-center justify-between">
                    <CardTitle class="text-base">{{ brand.name }}</CardTitle>
                    <Button
                        v-if="can.manage"
                        variant="ghost"
                        size="icon-sm"
                        :aria-label="`Delete brand ${brand.name}`"
                        @click="ask('brand', brand.id, brand.name)"
                        ><Trash2 class="text-destructive"
                    /></Button>
                </CardHeader>
                <CardContent>
                    <p
                        v-if="brand.models.length === 0"
                        class="text-sm text-muted-foreground"
                    >
                        No models yet.
                    </p>
                    <ul class="divide-y text-sm">
                        <li
                            v-for="model in brand.models"
                            :key="model.id"
                            class="flex items-center justify-between py-1.5"
                        >
                            {{ model.name }}
                            <Button
                                v-if="can.manage"
                                variant="ghost"
                                size="icon-sm"
                                :aria-label="`Delete model ${model.name}`"
                                @click="ask('model', model.id, model.name)"
                                ><Trash2 class="size-3.5 text-destructive"
                            /></Button>
                        </li>
                    </ul>
                </CardContent>
            </Card>
        </div>
    </div>

    <ConfirmDialog
        v-model:open="confirmOpen"
        :title="`Delete ${target?.name}?`"
        description="This cannot be undone. Items in use cannot be deleted."
        confirm-label="Delete"
        destructive
        :error="error"
        @confirm="remove"
    />
</template>
