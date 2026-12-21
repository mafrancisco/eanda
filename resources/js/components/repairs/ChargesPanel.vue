<script setup lang="ts">
import { router, useForm } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { computed, watch } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatMoney } from '@/lib/format';
import { destroy, store } from '@/routes/repairs/charges';

type Charge = {
    id: number;
    kind: string;
    description: string;
    amount: string;
};

const props = defineProps<{
    jobId: number;
    charges: Charge[];
    totals: {
        estimate: string;
        approved_estimate: string | null;
        charges: string;
        parts: string;
        down_payment: string;
        balance: string;
    };
    services: { id: number; label: string; price: string }[];
    canRecord: boolean;
    canCustom: boolean;
    canOverridePrice: boolean;
}>();

const form = useForm({
    kind: 'labor' as 'labor' | 'additional',
    service_id: null as number | null,
    description: '',
    amount: '',
});

const service = computed(() =>
    props.services.find((s) => s.id === form.service_id),
);

watch(
    () => form.service_id,
    () => {
        form.amount = service.value?.price ?? '';
    },
);
watch(
    () => form.kind,
    (kind) => {
        if (kind === 'additional') {
            form.service_id = null;
        }
    },
);

const kindOptions = computed(() => [
    { value: 'labor', label: 'Labor / service' },
    ...(props.canCustom
        ? [{ value: 'additional', label: 'Additional charge' }]
        : []),
]);

function submit(): void {
    form.post(store.url(props.jobId), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function remove(charge: Charge): void {
    router.delete(destroy.url({ repair: props.jobId, charge: charge.id }), {
        preserveScroll: true,
    });
}
</script>

<template>
    <Card>
        <CardHeader
            ><CardTitle class="text-base">Charges</CardTitle></CardHeader
        >
        <CardContent class="flex flex-col gap-6">
            <table v-if="charges.length" class="w-full text-sm">
                <thead class="text-left text-muted-foreground">
                    <tr>
                        <th class="py-2 font-medium">Description</th>
                        <th class="py-2 font-medium">Type</th>
                        <th class="py-2 text-right font-medium">Amount</th>
                        <th v-if="canRecord" class="w-10" />
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="c in charges" :key="c.id">
                        <td class="py-2">{{ c.description }}</td>
                        <td class="py-2 text-muted-foreground">
                            {{
                                c.kind === 'additional' ? 'Additional' : 'Labor'
                            }}
                        </td>
                        <td class="py-2 text-right">
                            {{ formatMoney(c.amount) }}
                        </td>
                        <td v-if="canRecord" class="py-2 text-right">
                            <Button
                                variant="ghost"
                                size="icon-sm"
                                :aria-label="`Remove ${c.description}`"
                                @click="remove(c)"
                                ><Trash2 class="text-destructive"
                            /></Button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="text-sm text-muted-foreground">
                No charges recorded. The balance is based on the estimate.
            </p>

            <dl class="grid max-w-md gap-1 text-sm">
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">Estimate</dt>
                    <dd>{{ formatMoney(totals.estimate) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">Charges recorded</dt>
                    <dd>{{ formatMoney(totals.charges) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">Parts used</dt>
                    <dd>{{ formatMoney(totals.parts) }}</dd>
                </div>
                <div class="flex justify-between">
                    <dt class="text-muted-foreground">Down payment</dt>
                    <dd>− {{ formatMoney(totals.down_payment) }}</dd>
                </div>
                <div class="flex justify-between border-t pt-1 font-medium">
                    <dt>Balance</dt>
                    <dd>{{ formatMoney(totals.balance) }}</dd>
                </div>
            </dl>

            <form
                v-if="canRecord"
                class="grid max-w-2xl gap-4 sm:grid-cols-2"
                @submit.prevent="submit"
            >
                <FormField
                    label="Type"
                    for="kind"
                    :error="form.errors.kind"
                    required
                >
                    <NativeSelect
                        id="kind"
                        v-model="form.kind"
                        :options="kindOptions"
                    />
                </FormField>
                <FormField
                    v-if="form.kind === 'labor'"
                    label="Service"
                    for="service_id"
                    :error="form.errors.service_id"
                >
                    <NativeSelect
                        id="service_id"
                        v-model="form.service_id"
                        :placeholder="
                            canCustom ? 'Custom (no service)' : 'Select service'
                        "
                        :options="
                            services.map((s) => ({
                                value: s.id,
                                label: s.label,
                            }))
                        "
                    />
                </FormField>
                <FormField
                    v-if="!service"
                    label="Description"
                    for="description"
                    :error="form.errors.description"
                    class="sm:col-span-2"
                    required
                >
                    <Input id="description" v-model="form.description" />
                </FormField>
                <FormField
                    label="Amount"
                    for="amount"
                    :error="form.errors.amount"
                    :hint="
                        service && !canOverridePrice
                            ? 'Catalog price. You cannot change it.'
                            : undefined
                    "
                    required
                >
                    <Input
                        id="amount"
                        v-model="form.amount"
                        inputmode="decimal"
                        :disabled="!!service && !canOverridePrice"
                    />
                </FormField>
                <div class="flex items-end">
                    <Button type="submit" :disabled="form.processing">
                        <Spinner v-if="form.processing" />
                        Add charge
                    </Button>
                </div>
            </form>
        </CardContent>
    </Card>
</template>
