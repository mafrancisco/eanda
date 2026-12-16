<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import ModelPicker from '@/components/app/ModelPicker.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, store, update } from '@/routes/catalog/products';

type Product = {
    id: number;
    sku: string;
    barcode: string | null;
    name: string;
    category_id: number;
    brand: string | null;
    supplier_id: number | null;
    description: string | null;
    cost_price: string | null;
    selling_price: string;
    reorder_level: number;
    unit: string;
    is_serialized: boolean;
    is_service_part: boolean;
    is_active: boolean;
    image_url: string | null;
    compatible_model_ids: number[];
};

const props = defineProps<{
    product: Product | null;
    suggestedSku: string | null;
    categories: { value: number; label: string }[];
    suppliers: { value: number; label: string }[];
    models: { id: number; label: string }[];
    canSetCost: boolean;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Products', href: index() }] },
});

const title = props.product ? `Edit ${props.product.name}` : 'Add product';

const form = useForm({
    sku: props.product?.sku ?? props.suggestedSku ?? '',
    barcode: props.product?.barcode ?? '',
    name: props.product?.name ?? '',
    category_id: props.product?.category_id ?? (null as number | null),
    brand: props.product?.brand ?? '',
    supplier_id: props.product?.supplier_id ?? (null as number | null),
    description: props.product?.description ?? '',
    cost_price: props.product?.cost_price ?? '0.00',
    selling_price: props.product?.selling_price ?? '0.00',
    reorder_level: props.product?.reorder_level ?? 0,
    unit: props.product?.unit ?? 'pc',
    is_serialized: props.product?.is_serialized ?? false,
    is_service_part: props.product?.is_service_part ?? false,
    is_active: props.product?.is_active ?? true,
    compatible_model_ids:
        props.product?.compatible_model_ids ?? ([] as number[]),
    image: null as File | null,
    remove_image: false,
});

const preview = ref<string | null>(props.product?.image_url ?? null);

function pick(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    form.image = file;
    form.remove_image = false;
    preview.value = file
        ? URL.createObjectURL(file)
        : (props.product?.image_url ?? null);
}

function removeImage(): void {
    form.image = null;
    form.remove_image = true;
    preview.value = null;
}

function submit(): void {
    const options = { preserveScroll: true, forceFormData: true };

    if (props.product) {
        form.post(update.url(props.product.id), options);
    } else {
        form.post(store.url(), options);
    }
}
</script>

<template>
    <Head :title="title" />

    <form
        class="flex max-w-4xl flex-col gap-6 p-4 md:p-6"
        @submit.prevent="submit"
    >
        <PageHeader
            :title="title"
            description="Catalog defaults. Actual cost comes from branch stock."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Product details</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Name"
                    for="name"
                    :error="form.errors.name"
                    class="sm:col-span-2"
                    required
                >
                    <Input id="name" v-model="form.name" />
                </FormField>
                <FormField
                    label="SKU"
                    for="sku"
                    :error="form.errors.sku"
                    hint="Unique code for this product."
                    required
                >
                    <Input id="sku" v-model="form.sku" class="uppercase" />
                </FormField>
                <FormField
                    label="Barcode"
                    for="barcode"
                    :error="form.errors.barcode"
                    hint="Optional. Scan to fill."
                >
                    <Input id="barcode" v-model="form.barcode" />
                </FormField>
                <FormField
                    label="Category"
                    for="category_id"
                    :error="form.errors.category_id"
                    required
                >
                    <NativeSelect
                        id="category_id"
                        v-model="form.category_id"
                        placeholder="Select category"
                        :options="categories"
                    />
                </FormField>
                <FormField label="Brand" for="brand" :error="form.errors.brand">
                    <Input id="brand" v-model="form.brand" />
                </FormField>
                <FormField
                    v-if="suppliers.length"
                    label="Usual supplier"
                    for="supplier_id"
                    :error="form.errors.supplier_id"
                >
                    <NativeSelect
                        id="supplier_id"
                        v-model="form.supplier_id"
                        placeholder="None"
                        :options="suppliers"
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
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Pricing and stock rules</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                <FormField
                    label="Selling price"
                    for="selling_price"
                    :error="form.errors.selling_price"
                    required
                >
                    <Input
                        id="selling_price"
                        v-model="form.selling_price"
                        inputmode="decimal"
                    />
                </FormField>
                <FormField
                    v-if="product === null || product.cost_price !== null"
                    label="Default cost price"
                    for="cost_price"
                    :error="form.errors.cost_price"
                    :hint="
                        canSetCost
                            ? undefined
                            : 'You can view but not change cost prices.'
                    "
                >
                    <Input
                        id="cost_price"
                        v-model="form.cost_price"
                        inputmode="decimal"
                        :disabled="!canSetCost"
                    />
                </FormField>
                <FormField
                    label="Reorder level"
                    for="reorder_level"
                    :error="form.errors.reorder_level"
                    required
                >
                    <Input
                        id="reorder_level"
                        v-model="form.reorder_level"
                        type="number"
                        min="0"
                    />
                </FormField>
                <FormField
                    label="Unit"
                    for="unit"
                    :error="form.errors.unit"
                    required
                >
                    <Input id="unit" v-model="form.unit" />
                </FormField>
                <div
                    class="flex flex-col gap-2 text-sm sm:col-span-2 lg:col-span-4"
                >
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="form.is_service_part"
                            type="checkbox"
                            class="size-4"
                        />
                        Can be used as a repair part</label
                    >
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="form.is_serialized"
                            type="checkbox"
                            class="size-4"
                        />
                        Tracked by serial number</label
                    >
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="form.is_active"
                            type="checkbox"
                            class="size-4"
                        />
                        Active (available for sale and repairs)</label
                    >
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Compatible device models</CardTitle
                ></CardHeader
            >
            <CardContent>
                <ModelPicker
                    v-model="form.compatible_model_ids"
                    :options="models"
                />
                <p
                    v-if="form.errors.compatible_model_ids"
                    class="mt-2 text-sm text-destructive"
                >
                    {{ form.errors.compatible_model_ids }}
                </p>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Image</CardTitle></CardHeader
            >
            <CardContent class="flex flex-col gap-3">
                <img
                    v-if="preview"
                    :src="preview"
                    alt="Product preview"
                    class="size-32 rounded-md border object-cover"
                />
                <input
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    class="text-sm"
                    @change="pick"
                />
                <Button
                    v-if="preview"
                    type="button"
                    variant="outline"
                    size="sm"
                    class="w-fit"
                    @click="removeImage"
                    >Remove image</Button
                >
                <p v-if="form.errors.image" class="text-sm text-destructive">
                    {{ form.errors.image }}
                </p>
                <p class="text-xs text-muted-foreground">
                    PNG, JPG or WebP, up to 2 MB.
                </p>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                {{ product ? 'Save changes' : 'Create product' }}
            </Button>
            <Button variant="outline" as-child
                ><Link :href="index()">Cancel</Link></Button
            >
        </div>
    </form>
</template>
