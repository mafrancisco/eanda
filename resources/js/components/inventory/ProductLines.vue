<script setup lang="ts">
import { Search, Trash2 } from '@lucide/vue';
import { useDebounceFn } from '@vueuse/core';
import { ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { search as productSearch } from '@/routes/inventory/products';

export type Line = {
    product_id: number;
    sku: string;
    name: string;
    unit: string;
    on_hand: number | null;
    quantity: number | string;
    unit_cost: string;
};

type Found = {
    id: number;
    sku: string;
    name: string;
    unit: string;
    on_hand: number | null;
    avg_cost: string | null;
    cost_price: string | null;
};

const props = defineProps<{
    branchId: number | null;
    /** Show a unit cost column. */
    cost?: boolean;
    costLabel?: string;
    costHint?: string;
    quantityLabel?: string;
    quantityHint?: string;
    errors: Record<string, string | undefined>;
}>();

const lines = defineModel<Line[]>({ required: true });

const query = ref('');
const results = ref<Found[]>([]);
const searching = ref(false);

const find = useDebounceFn(async () => {
    if (query.value.trim().length < 2) {
        results.value = [];

        return;
    }

    searching.value = true;
    const params = new URLSearchParams({ q: query.value });

    if (props.branchId) {
        params.set('branch_id', String(props.branchId));
    }

    const response = await fetch(`${productSearch.url()}?${params}`, {
        headers: { Accept: 'application/json' },
    });
    results.value = response.ok ? (await response.json()).products : [];
    searching.value = false;
}, 300);

watch(query, find);
watch(
    () => props.branchId,
    () => {
        // On-hand figures belong to a branch, so they are stale after a switch.
        lines.value = lines.value.map((l) => ({ ...l, on_hand: null }));
    },
);

function add(product: Found): void {
    if (!lines.value.some((l) => l.product_id === product.id)) {
        lines.value = [
            ...lines.value,
            {
                product_id: product.id,
                sku: product.sku,
                name: product.name,
                unit: product.unit,
                on_hand: product.on_hand,
                quantity: '',
                unit_cost: product.avg_cost ?? product.cost_price ?? '',
            },
        ];
    }

    query.value = '';
    results.value = [];
}

function remove(index: number): void {
    lines.value = lines.value.filter((_, i) => i !== index);
}
</script>

<template>
    <div class="space-y-3">
        <div class="relative">
            <Search
                class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
            />
            <Input
                v-model="query"
                class="pl-9"
                placeholder="Search a product by name, SKU or barcode to add it"
                autocomplete="off"
            />
            <ul
                v-if="results.length"
                class="absolute z-10 mt-1 w-full overflow-hidden rounded-md border bg-popover shadow-md"
            >
                <li v-for="p in results" :key="p.id">
                    <button
                        type="button"
                        class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-muted"
                        @click="add(p)"
                    >
                        <span>
                            <span class="font-medium">{{ p.name }}</span>
                            <span class="block text-xs text-muted-foreground">{{
                                p.sku
                            }}</span>
                        </span>
                        <span
                            v-if="p.on_hand !== null"
                            class="text-xs text-muted-foreground"
                            >{{ p.on_hand }} on hand</span
                        >
                    </button>
                </li>
            </ul>
            <p
                v-else-if="
                    query.trim().length >= 2 &&
                    !searching &&
                    results.length === 0
                "
                class="mt-1 text-xs text-muted-foreground"
            >
                No active product matches.
            </p>
        </div>

        <InputError :message="errors.items" />

        <div
            v-if="lines.length"
            class="overflow-x-auto rounded-xl border bg-card"
        >
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th class="px-4 py-2 font-medium">Product</th>
                        <th class="px-4 py-2 font-medium">
                            {{ quantityLabel ?? 'Quantity' }}
                        </th>
                        <th v-if="cost" class="px-4 py-2 font-medium">
                            {{ costLabel ?? 'Unit cost' }}
                        </th>
                        <th class="w-10 px-2 py-2" />
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="(line, i) in lines" :key="line.product_id">
                        <td class="px-4 py-2 align-top">
                            <p class="font-medium">{{ line.name }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ line.sku }}
                                <template v-if="line.on_hand !== null">
                                    · {{ line.on_hand }} on hand</template
                                >
                            </p>
                        </td>
                        <td class="w-40 px-4 py-2 align-top">
                            <Input
                                v-model="line.quantity"
                                type="number"
                                inputmode="numeric"
                                step="1"
                                :aria-label="`Quantity of ${line.name}`"
                            />
                            <InputError
                                :message="errors[`items.${i}.quantity`]"
                            />
                        </td>
                        <td v-if="cost" class="w-44 px-4 py-2 align-top">
                            <Input
                                v-model="line.unit_cost"
                                inputmode="decimal"
                                :aria-label="`Unit cost of ${line.name}`"
                            />
                            <InputError
                                :message="errors[`items.${i}.unit_cost`]"
                            />
                        </td>
                        <td class="px-2 py-2 align-top">
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                :aria-label="`Remove ${line.name}`"
                                @click="remove(i)"
                            >
                                <Trash2 class="text-destructive" />
                            </Button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p v-else class="text-sm text-muted-foreground">
            No products added yet.
        </p>
        <p v-if="quantityHint" class="text-xs text-muted-foreground">
            {{ quantityHint }}
        </p>
        <p v-if="costHint && cost" class="text-xs text-muted-foreground">
            {{ costHint }}
        </p>
    </div>
</template>
