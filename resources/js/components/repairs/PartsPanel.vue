<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Undo2 } from '@lucide/vue';
import { useDebounceFn } from '@vueuse/core';
import { ref, watch } from 'vue';
import FormField from '@/components/app/FormField.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatMoney } from '@/lib/format';
import { search as productSearch } from '@/routes/inventory/products';
import { returnMethod as returnPart, store } from '@/routes/repairs/parts';

type Part = {
    id: number;
    sku: string;
    name: string;
    quantity: number;
    unit_price: string;
    status: 'consumed' | 'reversed';
    reversal_reason: string | null;
    by: string;
};

type Found = {
    id: number;
    sku: string;
    name: string;
    on_hand: number | null;
    selling_price: string;
};

const props = defineProps<{
    jobId: number;
    branchId: number;
    parts: Part[];
    canRecord: boolean;
    canOverridePrice: boolean;
    canAllowNegative: boolean;
    isClaim: boolean;
}>();

const query = ref('');
const results = ref<Found[]>([]);
const chosen = ref<Found | null>(null);

const form = useForm({
    product_id: null as number | null,
    quantity: '1' as string | number,
    unit_price: '',
    allow_negative: false,
});

const find = useDebounceFn(async () => {
    if (chosen.value || query.value.trim().length < 2) {
        results.value = [];

        return;
    }

    const params = new URLSearchParams({
        q: query.value,
        branch_id: String(props.branchId),
    });
    const response = await fetch(`${productSearch.url()}?${params}`, {
        headers: { Accept: 'application/json' },
    });
    results.value = response.ok ? (await response.json()).products : [];
}, 300);

watch(query, find);

function choose(product: Found): void {
    chosen.value = product;
    form.product_id = product.id;
    form.unit_price = props.isClaim ? '0.00' : product.selling_price;
    query.value = `${product.name} (${product.sku})`;
    results.value = [];
}

function clear(): void {
    chosen.value = null;
    form.product_id = null;
    form.unit_price = '';
    query.value = '';
}

function submit(): void {
    form.post(store.url(props.jobId), {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            clear();
        },
    });
}

const returning = ref<number | null>(null);
const returnForm = useForm({ reason: '' });

function giveBack(part: Part): void {
    returnForm.post(returnPart.url({ repair: props.jobId, part: part.id }), {
        preserveScroll: true,
        onSuccess: () => {
            returning.value = null;
            returnForm.reset();
        },
    });
}

const errors = (key: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[key];
</script>

<template>
    <Card>
        <CardHeader
            ><CardTitle class="text-base">Parts used</CardTitle></CardHeader
        >
        <CardContent class="flex flex-col gap-6">
            <table v-if="parts.length" class="w-full text-sm">
                <thead class="text-left text-muted-foreground">
                    <tr>
                        <th class="py-2 font-medium">Part</th>
                        <th class="py-2 text-right font-medium">Qty</th>
                        <th class="py-2 text-right font-medium">Price each</th>
                        <th v-if="canRecord" class="w-24" />
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <template v-for="p in parts" :key="p.id">
                        <tr
                            :class="{
                                'text-muted-foreground':
                                    p.status === 'reversed',
                            }"
                        >
                            <td class="py-2">
                                <span
                                    :class="{
                                        'line-through': p.status === 'reversed',
                                    }"
                                    >{{ p.name }}</span
                                >
                                <p class="text-xs text-muted-foreground">
                                    {{ p.sku }} · {{ p.by }}
                                    <template v-if="p.status === 'reversed'">
                                        · Returned to stock:
                                        {{ p.reversal_reason }}
                                    </template>
                                </p>
                            </td>
                            <td class="py-2 text-right">{{ p.quantity }}</td>
                            <td class="py-2 text-right">
                                {{ formatMoney(p.unit_price) }}
                            </td>
                            <td v-if="canRecord" class="py-2 text-right">
                                <Button
                                    v-if="
                                        p.status === 'consumed' &&
                                        returning !== p.id
                                    "
                                    variant="ghost"
                                    size="sm"
                                    @click="returning = p.id"
                                >
                                    <Undo2 /> Return
                                </Button>
                            </td>
                        </tr>
                        <tr v-if="returning === p.id">
                            <td colspan="4" class="pb-3">
                                <form
                                    class="flex max-w-xl flex-col gap-2 sm:flex-row sm:items-start"
                                    @submit.prevent="giveBack(p)"
                                >
                                    <div class="flex-1">
                                        <Input
                                            v-model="returnForm.reason"
                                            maxlength="500"
                                            placeholder="Why is it going back to stock?"
                                            aria-label="Reason for returning the part"
                                        />
                                        <InputError
                                            :message="returnForm.errors.reason"
                                        />
                                        <InputError
                                            :message="
                                                (
                                                    returnForm.errors as Record<
                                                        string,
                                                        string | undefined
                                                    >
                                                ).part
                                            "
                                        />
                                    </div>
                                    <Button
                                        type="submit"
                                        :disabled="
                                            returnForm.processing ||
                                            !returnForm.reason
                                        "
                                    >
                                        <Spinner v-if="returnForm.processing" />
                                        Return to stock
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        @click="returning = null"
                                        >Cancel</Button
                                    >
                                </form>
                            </td>
                        </tr>
                    </template>
                </tbody>
            </table>
            <p v-else class="text-sm text-muted-foreground">
                No parts used yet.
            </p>

            <form
                v-if="canRecord"
                class="grid max-w-2xl gap-4 sm:grid-cols-3"
                @submit.prevent="submit"
            >
                <div class="relative sm:col-span-3">
                    <FormField
                        label="Add a part"
                        for="part_search"
                        :error="form.errors.product_id"
                        hint="Search by name, SKU or barcode. The part is taken from this branch's stock."
                    >
                        <div class="flex gap-2">
                            <Input
                                id="part_search"
                                v-model="query"
                                autocomplete="off"
                                :readonly="!!chosen"
                            />
                            <Button
                                v-if="chosen"
                                type="button"
                                variant="outline"
                                @click="clear"
                                >Change</Button
                            >
                        </div>
                    </FormField>
                    <ul
                        v-if="results.length"
                        class="absolute z-10 mt-1 w-full overflow-hidden rounded-md border bg-popover shadow-md"
                    >
                        <li v-for="r in results" :key="r.id">
                            <button
                                type="button"
                                class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-muted"
                                @click="choose(r)"
                            >
                                <span>
                                    <span class="font-medium">{{
                                        r.name
                                    }}</span>
                                    <span
                                        class="block text-xs text-muted-foreground"
                                        >{{ r.sku }}</span
                                    >
                                </span>
                                <span class="text-xs text-muted-foreground">
                                    <template v-if="r.on_hand !== null"
                                        >{{ r.on_hand }} on hand · </template
                                    >{{ formatMoney(r.selling_price) }}
                                </span>
                            </button>
                        </li>
                    </ul>
                </div>
                <FormField
                    label="Quantity"
                    for="part_quantity"
                    :error="form.errors.quantity"
                    required
                >
                    <Input
                        id="part_quantity"
                        v-model="form.quantity"
                        type="number"
                        min="1"
                        step="1"
                    />
                </FormField>
                <FormField
                    label="Price each"
                    for="part_price"
                    :error="errors('unit_price')"
                    :hint="
                        isClaim
                            ? 'Warranty claim, so there is no charge.'
                            : !canOverridePrice
                              ? 'Catalog price. You cannot change it.'
                              : undefined
                    "
                >
                    <Input
                        id="part_price"
                        v-model="form.unit_price"
                        inputmode="decimal"
                        :disabled="isClaim || !canOverridePrice"
                    />
                </FormField>
                <div class="flex items-end">
                    <Button
                        type="submit"
                        :disabled="form.processing || !chosen"
                    >
                        <Spinner v-if="form.processing" />
                        Use part
                    </Button>
                </div>
                <label
                    v-if="canAllowNegative"
                    class="flex items-center gap-2 text-sm sm:col-span-3"
                >
                    <input v-model="form.allow_negative" type="checkbox" />
                    Allow this even if the shelf count goes below zero
                </label>
                <Alert
                    v-if="form.errors.quantity"
                    variant="destructive"
                    class="sm:col-span-3"
                >
                    <AlertDescription>{{
                        form.errors.quantity
                    }}</AlertDescription>
                </Alert>
            </form>
        </CardContent>
    </Card>
</template>
