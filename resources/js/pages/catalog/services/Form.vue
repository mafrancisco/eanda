<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, store, update } from '@/routes/catalog/services';

type Service = {
    id: number;
    code: string;
    name: string;
    category_id: number | null;
    description: string | null;
    standard_price: string;
    estimated_minutes: number | null;
    default_technician_id: number | null;
    warranty_days: number | null;
    is_active: boolean;
};

const props = defineProps<{
    service: Service | null;
    categories: { value: number; label: string }[];
    technicians: { value: number; label: string }[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Services', href: index() }] },
});

const title = props.service ? `Edit ${props.service.name}` : 'Add service';

const form = useForm({
    code: props.service?.code ?? '',
    name: props.service?.name ?? '',
    category_id: props.service?.category_id ?? (null as number | null),
    description: props.service?.description ?? '',
    standard_price: props.service?.standard_price ?? '0.00',
    estimated_minutes:
        props.service?.estimated_minutes ?? (null as number | null),
    default_technician_id:
        props.service?.default_technician_id ?? (null as number | null),
    warranty_days: props.service?.warranty_days ?? (null as number | null),
    is_active: props.service?.is_active ?? true,
});

function submit(): void {
    if (props.service) {
        form.put(update.url(props.service.id), { preserveScroll: true });
    } else {
        form.post(store.url(), { preserveScroll: true });
    }
}
</script>

<template>
    <Head :title="title" />

    <form
        class="flex max-w-3xl flex-col gap-6 p-4 md:p-6"
        @submit.prevent="submit"
    >
        <PageHeader
            :title="title"
            description="Used for repair labor lines and POS service lines."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Service details</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Code"
                    for="code"
                    :error="form.errors.code"
                    hint="Unique, for example SCR-REPL."
                    required
                >
                    <Input id="code" v-model="form.code" class="uppercase" />
                </FormField>
                <FormField
                    label="Name"
                    for="name"
                    :error="form.errors.name"
                    required
                >
                    <Input id="name" v-model="form.name" />
                </FormField>
                <FormField
                    label="Category"
                    for="category_id"
                    :error="form.errors.category_id"
                >
                    <NativeSelect
                        id="category_id"
                        v-model="form.category_id"
                        placeholder="No category"
                        :options="categories"
                    />
                </FormField>
                <FormField
                    label="Standard price"
                    for="standard_price"
                    :error="form.errors.standard_price"
                    required
                >
                    <Input
                        id="standard_price"
                        v-model="form.standard_price"
                        inputmode="decimal"
                    />
                </FormField>
                <FormField
                    label="Estimated minutes"
                    for="estimated_minutes"
                    :error="form.errors.estimated_minutes"
                >
                    <Input
                        id="estimated_minutes"
                        v-model="form.estimated_minutes"
                        type="number"
                        min="1"
                    />
                </FormField>
                <FormField
                    label="Warranty days"
                    for="warranty_days"
                    :error="form.errors.warranty_days"
                    hint="Leave empty to use the business default."
                >
                    <Input
                        id="warranty_days"
                        v-model="form.warranty_days"
                        type="number"
                        min="0"
                    />
                </FormField>
                <FormField
                    label="Default technician"
                    for="default_technician_id"
                    :error="form.errors.default_technician_id"
                    class="sm:col-span-2"
                >
                    <NativeSelect
                        id="default_technician_id"
                        v-model="form.default_technician_id"
                        placeholder="Not assigned"
                        :options="technicians"
                    />
                </FormField>
                <FormField
                    label="Description"
                    for="description"
                    :error="form.errors.description"
                    class="sm:col-span-2"
                >
                    <textarea
                        id="description"
                        v-model="form.description"
                        rows="3"
                        maxlength="2000"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    />
                </FormField>
                <label class="flex items-center gap-2 text-sm sm:col-span-2">
                    <input
                        v-model="form.is_active"
                        type="checkbox"
                        class="size-4"
                    />
                    Active (can be added to new repairs and sales)
                </label>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                {{ service ? 'Save changes' : 'Create service' }}
            </Button>
            <Button variant="outline" as-child
                ><Link :href="index()">Cancel</Link></Button
            >
        </div>
    </form>
</template>
