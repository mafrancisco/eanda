<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import InputError from '@/components/InputError.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatMoney } from '@/lib/format';
import {
    refund as refundRoute,
    voidMethod as voidRoute,
} from '@/routes/transactions';

type Item = {
    id: number;
    description: string;
    quantity: number;
    returnable: number;
    line_total: string;
};

const props = defineProps<{
    transactionId: number;
    items: Item[];
    overpaid: string;
    canVoid: boolean;
    canRefund: boolean;
    selfVoid: boolean;
    selfRefund: boolean;
    drawerOpen: boolean;
}>();

const mode = ref<'void' | 'refund' | null>(null);

const voidForm = useForm({
    reason: '',
    stock_disposition: 'restock',
    authorizer: { username: '', password: '' },
});

const refundForm = useForm({
    reason: '',
    items: Object.fromEntries(
        props.items
            .filter((i) => i.returnable > 0)
            .map((i) => [
                i.id,
                { quantity: 0 as number | string, disposition: 'restock' },
            ]),
    ) as Record<number, { quantity: number | string; disposition: string }>,
    overpayment: '',
    authorizer: { username: '', password: '' },
});

const errors = (form: { errors: object }, key: string): string | undefined =>
    (form.errors as Record<string, string | undefined>)[key];

function sendVoid(): void {
    voidForm.post(voidRoute.url(props.transactionId), {
        preserveScroll: true,
        onSuccess: () => (mode.value = null),
        onFinish: () => (voidForm.authorizer.password = ''),
    });
}

function sendRefund(): void {
    refundForm
        .transform((data) => ({
            ...data,
            items: Object.fromEntries(
                Object.entries(data.items).filter(
                    ([, v]) => Number(v.quantity) > 0,
                ),
            ),
            overpayment: data.overpayment === '' ? null : data.overpayment,
        }))
        .post(refundRoute.url(props.transactionId), {
            preserveScroll: true,
            onSuccess: () => (mode.value = null),
            onFinish: () => (refundForm.authorizer.password = ''),
        });
}
</script>

<template>
    <Card v-if="canVoid || canRefund">
        <CardHeader
            ><CardTitle class="text-base">Void or refund</CardTitle></CardHeader
        >
        <CardContent class="flex flex-col gap-4">
            <div v-if="mode === null" class="flex flex-wrap gap-2">
                <Button
                    v-if="canRefund"
                    variant="outline"
                    @click="mode = 'refund'"
                    >Refund…</Button
                >
                <Button
                    v-if="canVoid"
                    variant="outline"
                    class="text-destructive"
                    @click="mode = 'void'"
                    >Void this transaction…</Button
                >
            </div>

            <!-- Void -->
            <form
                v-if="mode === 'void'"
                class="grid max-w-2xl gap-4"
                @submit.prevent="sendVoid"
            >
                <Alert variant="destructive">
                    <AlertDescription>
                        Voiding cancels the whole sale. The money is handed
                        back, and the goods go back on the shelf or are written
                        off. Nothing is deleted.
                    </AlertDescription>
                </Alert>
                <FormField
                    label="Why is it voided?"
                    for="void_reason"
                    :error="voidForm.errors.reason"
                    required
                >
                    <Input
                        id="void_reason"
                        v-model="voidForm.reason"
                        maxlength="500"
                    />
                </FormField>
                <FormField
                    label="The goods are"
                    for="void_stock"
                    :error="voidForm.errors.stock_disposition"
                >
                    <NativeSelect
                        id="void_stock"
                        v-model="voidForm.stock_disposition"
                        :options="[
                            {
                                value: 'restock',
                                label: 'Good. Put them back on the shelf',
                            },
                            {
                                value: 'damage',
                                label: 'Damaged. Write them off',
                            },
                        ]"
                    />
                </FormField>
                <div class="grid gap-2 rounded-md border p-3">
                    <p class="text-sm font-medium">
                        {{
                            selfVoid
                                ? 'Confirm with your password'
                                : 'A manager must approve'
                        }}
                    </p>
                    <Input
                        v-if="!selfVoid"
                        v-model="voidForm.authorizer.username"
                        placeholder="Manager username"
                        autocomplete="off"
                        aria-label="Manager username"
                    />
                    <Input
                        v-model="voidForm.authorizer.password"
                        type="password"
                        :placeholder="
                            selfVoid ? 'Your password' : 'Manager password'
                        "
                        autocomplete="off"
                        aria-label="Approval password"
                    />
                    <InputError :message="errors(voidForm, 'authorization')" />
                    <InputError :message="errors(voidForm, 'drawer')" />
                    <p v-if="!drawerOpen" class="text-xs text-muted-foreground">
                        Cash payments are handed back from your open drawer.
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button
                        type="submit"
                        variant="destructive"
                        :disabled="
                            voidForm.processing ||
                            !voidForm.reason ||
                            !voidForm.authorizer.password
                        "
                    >
                        <Spinner v-if="voidForm.processing" /> Void transaction
                    </Button>
                    <Button type="button" variant="outline" @click="mode = null"
                        >Cancel</Button
                    >
                </div>
            </form>

            <!-- Refund -->
            <form
                v-if="mode === 'refund'"
                class="grid max-w-3xl gap-4"
                @submit.prevent="sendRefund"
            >
                <div
                    v-if="items.some((i) => i.returnable > 0)"
                    class="grid gap-2"
                >
                    <p class="text-sm font-medium">What is coming back</p>
                    <div
                        v-for="item in items.filter((i) => i.returnable > 0)"
                        :key="item.id"
                        class="grid grid-cols-[1fr_6rem_11rem] items-center gap-2 text-sm"
                    >
                        <span
                            >{{ item.description }}
                            <span class="text-xs text-muted-foreground"
                                >({{ item.returnable }} of
                                {{ item.quantity }} left)</span
                            ></span
                        >
                        <Input
                            v-model="refundForm.items[item.id].quantity"
                            type="number"
                            min="0"
                            :max="item.returnable"
                            :aria-label="`Quantity of ${item.description} returned`"
                        />
                        <NativeSelect
                            v-model="refundForm.items[item.id].disposition"
                            :options="[
                                { value: 'restock', label: 'Good, restock' },
                                {
                                    value: 'damage',
                                    label: 'Damaged, write off',
                                },
                            ]"
                        />
                        <InputError
                            class="col-span-3"
                            :message="errors(refundForm, `items.${item.id}`)"
                        />
                    </div>
                </div>
                <FormField
                    v-if="Number(overpaid) > 0"
                    label="Or hand back money paid beyond the total"
                    for="overpayment"
                    :error="refundForm.errors.overpayment"
                    :hint="`Up to ${formatMoney(overpaid)}`"
                >
                    <Input
                        id="overpayment"
                        v-model="refundForm.overpayment"
                        inputmode="decimal"
                    />
                </FormField>
                <InputError :message="refundForm.errors.items" />
                <FormField
                    label="Why is it refunded?"
                    for="refund_reason"
                    :error="refundForm.errors.reason"
                    required
                >
                    <Input
                        id="refund_reason"
                        v-model="refundForm.reason"
                        maxlength="500"
                    />
                </FormField>
                <div class="grid gap-2 rounded-md border p-3">
                    <p class="text-sm font-medium">
                        {{
                            selfRefund
                                ? 'Confirm with your password'
                                : 'A manager must approve'
                        }}
                    </p>
                    <Input
                        v-if="!selfRefund"
                        v-model="refundForm.authorizer.username"
                        placeholder="Manager username"
                        autocomplete="off"
                        aria-label="Manager username"
                    />
                    <Input
                        v-model="refundForm.authorizer.password"
                        type="password"
                        :placeholder="
                            selfRefund ? 'Your password' : 'Manager password'
                        "
                        autocomplete="off"
                        aria-label="Approval password"
                    />
                    <InputError
                        :message="errors(refundForm, 'authorization')"
                    />
                    <InputError :message="errors(refundForm, 'drawer')" />
                </div>
                <div class="flex gap-2">
                    <Button
                        type="submit"
                        :disabled="
                            refundForm.processing ||
                            !refundForm.reason ||
                            !refundForm.authorizer.password
                        "
                    >
                        <Spinner v-if="refundForm.processing" /> Refund
                    </Button>
                    <Button type="button" variant="outline" @click="mode = null"
                        >Cancel</Button
                    >
                </div>
            </form>
        </CardContent>
    </Card>
</template>
