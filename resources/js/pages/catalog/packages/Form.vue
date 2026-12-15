<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Plus, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatMoney } from '@/lib/format';
import { index, store, update } from '@/routes/catalog/packages';

type Option = { id: number; label: string; price: string };
type Item = {
    type: 'service' | 'product';
    id: number | null;
    quantity: number;
};

const props = defineProps<{
    package: {
        id: number;
        code: string;
        name: string;
        price: string;
        is_active: boolean;
        items: Item[];
    } | null;
    services: Option[];
    products: Option[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Packages', href: index() }] },
});

const title = props.package ? `Edit ${props.package.name}` : 'Add package';

const form = useForm({
    code: props.package?.code ?? '',
    name: props.package?.name ?? '',
    price: props.package?.price ?? '0.00',
    is_active: props.package?.is_active ?? true,
    items: (props.package?.items ?? [
        { type: 'service', id: null, quantity: 1 },
    ]) as Item[],
});

const optionsFor = (type: Item['type']) =>
    (type === 'service' ? props.services : props.products).map((o) => ({
        value: o.id,
        label: o.label,
    }));

/** Display only. The server stores the package price you enter. */
const regularPrice = computed(() =>
    form.items.reduce((sum, item) => {
        const list = item.type === 'service' ? props.services : props.products;
        const price = Number(list.find((o) => o.id === item.id)?.price ?? 0);

        return sum + price * Number(item.quantity || 0);
    }, 0),
);

function addItem(): void {
    form.items.push({ type: 'service', id: null, quantity: 1 });
}

function changeType(item: Item): void {
    item.id = null;
}

function submit(): void {
    if (props.package) {
        form.put(update.url(props.package.id), { preserveScroll: true });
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
            description="Included items are listed at the package price when sold."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Package details</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Code"
                    for="code"
                    :error="form.errors.code"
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
                    label="Package price"
                    for="price"
                    :error="form.errors.price"
                    :hint="`Items sold separately: ${formatMoney(regularPrice)}`"
                    required
                >
                    <Input
                        id="price"
                        v-model="form.price"
                        inputmode="decimal"
                    />
                </FormField>
                <label class="flex items-center gap-2 text-sm sm:mt-8">
                    <input
                        v-model="form.is_active"
                        type="checkbox"
                        class="size-4"
                    />
                    Active
                </label>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Included items</CardTitle
                ></CardHeader
            >
            <CardContent class="flex flex-col gap-3">
                <p v-if="form.errors.items" class="text-sm text-destructive">
                    {{ form.errors.items }}
                </p>
                <div
                    v-for="(item, i) in form.items"
                    :key="i"
                    class="grid items-start gap-2 sm:grid-cols-[8rem_1fr_6rem_auto]"
                >
                    <NativeSelect
                        v-model="item.type"
                        :aria-label="`Item ${i + 1} type`"
                        :options="[
                            { value: 'service', label: 'Service' },
                            { value: 'product', label: 'Product' },
                        ]"
                        @update:model-value="changeType(item)"
                    />
                    <div>
                        <NativeSelect
                            v-model="item.id"
                            placeholder="Select item"
                            :options="optionsFor(item.type)"
                        />
                        <p
                            v-if="
                                form.errors[
                                    `items.${i}.id` as keyof typeof form.errors
                                ]
                            "
                            class="mt-1 text-xs text-destructive"
                        >
                            {{
                                form.errors[
                                    `items.${i}.id` as keyof typeof form.errors
                                ]
                            }}
                        </p>
                    </div>
                    <Input
                        v-model="item.quantity"
                        type="number"
                        min="1"
                        :aria-label="`Item ${i + 1} quantity`"
                    />
                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        :disabled="form.items.length === 1"
                        :aria-label="`Remove item ${i + 1}`"
                        @click="form.items.splice(i, 1)"
                    >
                        <Trash2 class="text-destructive" />
                    </Button>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    class="w-fit"
                    @click="addItem"
                    ><Plus /> Add item</Button
                >
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                {{ package ? 'Save changes' : 'Create package' }}
            </Button>
            <Button variant="outline" as-child
                ><Link :href="index()">Cancel</Link></Button
            >
        </div>
    </form>
</template>
