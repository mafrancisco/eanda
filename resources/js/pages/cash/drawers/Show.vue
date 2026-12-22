<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney } from '@/lib/format';
import { close, index, reconcile } from '@/routes/cash-drawers';
import { store as storeMovement } from '@/routes/cash-drawers/movements';
import { show as showTransaction } from '@/routes/transactions';

const props = defineProps<{
    drawer: {
        id: number;
        status: 'open' | 'closed' | 'reconciled';
        cashier: string;
        branch: string;
        business_date: string;
        opened_at: string;
        closed_at: string | null;
        opening_balance: string;
        counted_cash: string | null;
        expected_cash: string | null;
        variance: string | null;
        close_note: string | null;
        reconciled_by: string | null;
        reconciled_at: string | null;
        reconcile_note: string | null;
    };
    movements: {
        id: number;
        type: string;
        direction: 'in' | 'out';
        amount: string;
        reason: string | null;
        ref: string | null;
        transaction_id: number | null;
        by: string;
        at: string;
    }[];
    nonCash: { method: string; count: number; total: string }[];
    can: {
        move: boolean;
        close: boolean;
        reconcile: boolean;
        seeVariance: boolean;
    };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Cash drawers', href: index() }] },
});

const typeLabel: Record<string, string> = {
    opening: 'Opening cash',
    sale: 'Cash payment',
    cash_in: 'Cash in',
    cash_out: 'Cash out',
    expense: 'Expense',
    refund: 'Refund',
    supplier_payment: 'Supplier payment',
    adjustment: 'Adjustment',
};

const moveForm = useForm({ direction: 'in', amount: '', reason: '' });
const closeForm = useForm({ counted_cash: '', close_note: '' });
const reconcileForm = useForm({ reconcile_note: '' });
const closing = ref(false);

function move(): void {
    moveForm.post(storeMovement.url(props.drawer.id), {
        preserveScroll: true,
        onSuccess: () => moveForm.reset(),
    });
}
function closeDrawer(): void {
    closeForm.post(close.url(props.drawer.id), {
        preserveScroll: true,
        onSuccess: () => (closing.value = false),
    });
}
function reconcileDrawer(): void {
    reconcileForm.post(reconcile.url(props.drawer.id), {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head :title="`Drawer ${drawer.business_date}`" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="`${drawer.cashier}'s drawer`"
            :description="`${drawer.branch} · ${drawer.business_date} · ${drawer.status === 'open' ? 'Open' : drawer.status === 'closed' ? 'Closed, waiting for reconciliation' : 'Reconciled'}`"
        />

        <Alert
            v-if="($page.props.errors as Record<string, string>).drawer"
            variant="destructive"
        >
            <AlertDescription>{{
                ($page.props.errors as Record<string, string>).drawer
            }}</AlertDescription>
        </Alert>

        <Card>
            <CardContent class="grid gap-4 p-4 text-sm sm:grid-cols-4">
                <div>
                    <p class="text-xs text-muted-foreground">Opened</p>
                    <p>{{ formatDateTime(drawer.opened_at) }}</p>
                    <p class="text-muted-foreground">
                        with {{ formatMoney(drawer.opening_balance) }}
                    </p>
                </div>
                <div v-if="drawer.closed_at">
                    <p class="text-xs text-muted-foreground">Closed</p>
                    <p>{{ formatDateTime(drawer.closed_at) }}</p>
                </div>
                <div v-if="drawer.expected_cash !== null">
                    <p class="text-xs text-muted-foreground">
                        {{
                            drawer.status === 'open'
                                ? 'Should be in the drawer now'
                                : 'Expected'
                        }}
                    </p>
                    <p class="text-lg font-semibold">
                        {{ formatMoney(drawer.expected_cash) }}
                    </p>
                </div>
                <div v-if="drawer.counted_cash !== null">
                    <p class="text-xs text-muted-foreground">Counted</p>
                    <p class="text-lg font-semibold">
                        {{ formatMoney(drawer.counted_cash) }}
                    </p>
                </div>
                <div v-if="drawer.variance !== null">
                    <p class="text-xs text-muted-foreground">Variance</p>
                    <p
                        class="text-lg font-semibold"
                        :class="
                            Number(drawer.variance) === 0 ? '' : 'text-red-600'
                        "
                    >
                        {{ formatMoney(drawer.variance) }}
                    </p>
                </div>
                <div v-if="drawer.close_note" class="sm:col-span-4">
                    <p class="text-xs text-muted-foreground">Closing note</p>
                    <p>{{ drawer.close_note }}</p>
                </div>
                <div v-if="drawer.reconciled_by" class="sm:col-span-4">
                    <p class="text-xs text-muted-foreground">
                        Reconciled by {{ drawer.reconciled_by }} ·
                        {{ formatDateTime(drawer.reconciled_at) }}
                    </p>
                    <p v-if="drawer.reconcile_note">
                        {{ drawer.reconcile_note }}
                    </p>
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Cash movements</CardTitle
                ></CardHeader
            >
            <CardContent class="p-0">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-4 py-2 font-medium">When</th>
                            <th class="px-4 py-2 font-medium">What</th>
                            <th class="px-4 py-2 text-right font-medium">
                                Amount
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="m in movements" :key="m.id">
                            <td
                                class="px-4 py-2 whitespace-nowrap text-muted-foreground"
                            >
                                {{ formatDateTime(m.at) }}
                            </td>
                            <td class="px-4 py-2">
                                {{ typeLabel[m.type] ?? m.type }}
                                <template v-if="m.ref">
                                    ·
                                    <Link
                                        v-if="m.transaction_id"
                                        :href="
                                            showTransaction(m.transaction_id)
                                        "
                                        class="hover:underline"
                                        >{{ m.ref }}</Link
                                    ><template v-else>{{
                                        m.ref
                                    }}</template></template
                                >
                                <p
                                    v-if="m.reason"
                                    class="text-xs text-muted-foreground"
                                >
                                    {{ m.reason }} · {{ m.by }}
                                </p>
                            </td>
                            <td
                                class="px-4 py-2 text-right font-medium"
                                :class="
                                    m.direction === 'out' ? 'text-red-600' : ''
                                "
                            >
                                {{ m.direction === 'out' ? '−' : '+' }}
                                {{ formatMoney(m.amount) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </CardContent>
        </Card>

        <Card v-if="nonCash.length">
            <CardHeader
                ><CardTitle class="text-base"
                    >Not in the drawer</CardTitle
                ></CardHeader
            >
            <CardContent class="divide-y text-sm">
                <div
                    v-for="r in nonCash"
                    :key="r.method"
                    class="flex justify-between py-2"
                >
                    <span
                        >{{ r.method }} · {{ r.count }} payment{{
                            r.count === 1 ? '' : 's'
                        }}</span
                    ><span class="font-medium">{{ formatMoney(r.total) }}</span>
                </div>
            </CardContent>
        </Card>

        <Card v-if="can.move">
            <CardHeader
                ><CardTitle class="text-base"
                    >Put cash in or take it out</CardTitle
                ></CardHeader
            >
            <CardContent>
                <form
                    class="grid max-w-2xl gap-4 sm:grid-cols-3"
                    @submit.prevent="move"
                >
                    <FormField
                        label="What"
                        for="move_direction"
                        :error="moveForm.errors.direction"
                        ><NativeSelect
                            id="move_direction"
                            v-model="moveForm.direction"
                            :options="[
                                { value: 'in', label: 'Cash in' },
                                { value: 'out', label: 'Cash out' },
                            ]"
                    /></FormField>
                    <FormField
                        label="Amount"
                        for="move_amount"
                        :error="moveForm.errors.amount"
                        required
                        ><Input
                            id="move_amount"
                            v-model="moveForm.amount"
                            inputmode="decimal"
                    /></FormField>
                    <FormField
                        label="Reason"
                        for="move_reason"
                        :error="moveForm.errors.reason"
                        required
                        ><Input
                            id="move_reason"
                            v-model="moveForm.reason"
                            maxlength="500"
                    /></FormField>
                    <div class="sm:col-span-3">
                        <Button
                            type="submit"
                            :disabled="
                                moveForm.processing ||
                                !moveForm.amount ||
                                !moveForm.reason
                            "
                            ><Spinner v-if="moveForm.processing" />
                            Record</Button
                        >
                    </div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="can.close">
            <CardHeader
                ><CardTitle class="text-base"
                    >Close the drawer</CardTitle
                ></CardHeader
            >
            <CardContent>
                <Button
                    v-if="!closing"
                    variant="outline"
                    @click="closing = true"
                    >Count and close…</Button
                >
                <form
                    v-else
                    class="grid max-w-2xl gap-4 sm:grid-cols-2"
                    @submit.prevent="closeDrawer"
                >
                    <FormField
                        label="Cash counted in the drawer"
                        for="counted_cash"
                        :error="closeForm.errors.counted_cash"
                        required
                        ><Input
                            id="counted_cash"
                            v-model="closeForm.counted_cash"
                            inputmode="decimal"
                    /></FormField>
                    <FormField
                        label="Note"
                        for="close_note"
                        :error="closeForm.errors.close_note"
                        hint="Needed when the count is off by more than the tolerance."
                        ><Input
                            id="close_note"
                            v-model="closeForm.close_note"
                            maxlength="500"
                    /></FormField>
                    <div class="flex gap-2 sm:col-span-2">
                        <Button
                            type="submit"
                            :disabled="
                                closeForm.processing ||
                                closeForm.counted_cash === ''
                            "
                            ><Spinner v-if="closeForm.processing" /> Close
                            drawer</Button
                        >
                        <Button
                            type="button"
                            variant="outline"
                            @click="closing = false"
                            >Cancel</Button
                        >
                    </div>
                </form>
            </CardContent>
        </Card>

        <Card v-if="can.reconcile">
            <CardHeader
                ><CardTitle class="text-base">Reconcile</CardTitle></CardHeader
            >
            <CardContent>
                <form
                    class="grid max-w-2xl gap-4"
                    @submit.prevent="reconcileDrawer"
                >
                    <FormField
                        label="Note"
                        for="reconcile_note"
                        :error="reconcileForm.errors.reconcile_note"
                        hint="Needed when the drawer has a variance."
                        ><Input
                            id="reconcile_note"
                            v-model="reconcileForm.reconcile_note"
                            maxlength="500"
                    /></FormField>
                    <div>
                        <Button
                            type="submit"
                            :disabled="reconcileForm.processing"
                            ><Spinner v-if="reconcileForm.processing" /> Mark as
                            reconciled</Button
                        >
                    </div>
                    <p
                        v-if="
                            (reconcileForm.errors as Record<string, string>)
                                .drawer
                        "
                        class="text-sm text-red-600"
                    >
                        {{
                            (reconcileForm.errors as Record<string, string>)
                                .drawer
                        }}
                    </p>
                </form>
            </CardContent>
        </Card>
    </div>
</template>
