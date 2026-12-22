<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { Banknote, Plus, Search, Trash2, UserRound, X } from '@lucide/vue';
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import FormField from '@/components/app/FormField.vue';
import InputError from '@/components/InputError.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { postJson } from '@/lib/http';
import { formatDateTime, formatMoney } from '@/lib/format';
import {
    checkout,
    customers as customerSearch,
    hardware,
    quote as quoteRoute,
    search as productSearch,
} from '@/routes/pos';
import { open as openDrawer } from '@/routes/cash-drawer';

type Kind = 'product' | 'service' | 'package' | 'charge';
type Found = {
    type: Exclude<Kind, 'charge'>;
    id: number;
    name: string;
    code: string | null;
    price: string;
    on_hand: number | null;
    exact: boolean;
};
type Line = {
    key: number;
    type: Kind;
    id: number | null;
    name: string;
    code: string | null;
    catalog_price: string | null;
    unit_price: string;
    quantity: number | string;
    discount_mode: 'percent' | 'amount';
    discount_value: string;
    on_hand: number | null;
};
type PaymentRow = {
    key: number;
    payment_method_id: number;
    amount: string;
    tendered: string;
    reference_no: string;
};
type Quote = {
    lines: {
        gross: string;
        discount_amount: string;
        tax_amount: string;
        line_total: string;
    }[];
    subtotal: string;
    discount_total: string;
    tax_total: string;
    grand_total: string;
    discount_percent: string;
    needs_approval: boolean;
    needs_reason: boolean;
};
type Customer = {
    id: number;
    customer_code: string;
    full_name: string;
    phone: string;
};

const props = defineProps<{
    branch: { id: number; name: string } | null;
    drawer: { id: number; opened_at: string; opening_balance: string } | null;
    methods: {
        id: number;
        name: string;
        is_cash: boolean;
        requires_reference: boolean;
    }[];
    sales: {
        tax_label: string;
        tax_rate: string;
        tax_inclusive: boolean;
        discount_limit: string;
        walk_in_partial: boolean;
    };
    can: {
        discount: boolean;
        overrideLimit: boolean;
        overridePrice: boolean;
        acceptPayments: boolean;
        openDrawer: boolean;
        allowNegative: boolean;
    };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Point of sale', href: '#' }] },
});

let nextKey = 1;
const cart = ref<Line[]>([]);
const payments = ref<PaymentRow[]>([]);
const customer = ref<Customer | null>(null);
const orderDiscount = reactive({
    mode: 'percent' as 'percent' | 'amount',
    value: '',
});
const reason = ref('');
const authorizer = reactive({ username: '', password: '' });
const notes = ref('');
const allowNegative = ref(false);

const query = ref('');
const results = ref<Found[]>([]);
const searchBox = ref<InstanceType<typeof Input> | null>(null);

const processing = ref(false);
const errors = ref<Record<string, string>>({});
const quote = ref<Quote | null>(null);
const quoteError = ref<string | null>(null);
const quoting = ref(false);

const drawerForm = useForm({
    branch_id: props.branch?.id ?? null,
    opening_balance: '0.00',
});

const money = (v: string | number | undefined | null): string =>
    formatMoney(v ?? '0');

// Search ------------------------------------------------------------------
async function find(immediate = false): Promise<void> {
    const term = query.value.trim();

    if (term.length < 1) {
        results.value = [];

        return;
    }

    const response = await fetch(
        `${productSearch.url()}?${new URLSearchParams({ q: term })}`,
        {
            headers: { Accept: 'application/json' },
        },
    );
    const found: Found[] = response.ok ? (await response.json()).results : [];
    results.value = found;

    // A scanner types the code and presses Enter. An exact match goes straight into the cart.
    if (immediate && found.length > 0 && found[0].exact) {
        add(found[0]);
    }
}

const findSoon = useDebounceFn(() => find(), 250);
watch(query, () => findSoon());

function add(item: Found): void {
    const existing = cart.value.find(
        (l) =>
            l.type === item.type &&
            l.id === item.id &&
            l.discount_value === '' &&
            l.unit_price === item.price,
    );

    if (existing) {
        existing.quantity = Number(existing.quantity) + 1;
    } else {
        cart.value.push({
            key: nextKey++,
            type: item.type,
            id: item.id,
            name: item.name,
            code: item.code,
            catalog_price: item.price,
            unit_price: item.price,
            quantity: 1,
            discount_mode: 'percent',
            discount_value: '',
            on_hand: item.on_hand,
        });
    }

    query.value = '';
    results.value = [];
    nextTick(() => document.getElementById('pos-search')?.focus());
}

function addCharge(): void {
    cart.value.push({
        key: nextKey++,
        type: 'charge',
        id: null,
        name: '',
        code: null,
        catalog_price: null,
        unit_price: '',
        quantity: 1,
        discount_mode: 'percent',
        discount_value: '',
        on_hand: null,
    });
}

function removeLine(key: number): void {
    cart.value = cart.value.filter((l) => l.key !== key);
}

// Customer ----------------------------------------------------------------
const customerQuery = ref('');
const customerResults = ref<Customer[]>([]);

const findCustomers = useDebounceFn(async () => {
    if (customerQuery.value.trim().length < 2) {
        customerResults.value = [];

        return;
    }

    const response = await fetch(
        `${customerSearch.url()}?${new URLSearchParams({ q: customerQuery.value })}`,
        {
            headers: { Accept: 'application/json' },
        },
    );
    customerResults.value = response.ok
        ? (await response.json()).customers
        : [];
}, 300);
watch(customerQuery, () => findCustomers());

function chooseCustomer(c: Customer): void {
    customer.value = c;
    customerQuery.value = '';
    customerResults.value = [];
}

// Quote -------------------------------------------------------------------
function itemsPayload() {
    return cart.value.map((l) => ({
        type: l.type,
        id: l.id,
        description: l.type === 'charge' ? l.name : undefined,
        quantity: Number(l.quantity) || 1,
        // Only a changed price is sent. Otherwise the server uses the catalog price.
        unit_price:
            l.type === 'charge' || l.unit_price !== l.catalog_price
                ? l.unit_price
                : undefined,
        discount:
            l.discount_value !== ''
                ? { mode: l.discount_mode, value: l.discount_value }
                : undefined,
    }));
}

const discountPayload = () =>
    orderDiscount.value !== ''
        ? { mode: orderDiscount.mode, value: orderDiscount.value }
        : undefined;

let controller: AbortController | null = null;

const refreshQuote = useDebounceFn(async () => {
    if (!props.branch) {
        return;
    }

    controller?.abort();
    controller = new AbortController();
    quoting.value = true;

    try {
        const result = await postJson<Quote>(
            quoteRoute.url(),
            {
                branch_id: props.branch.id,
                items: itemsPayload(),
                discount: discountPayload(),
            },
            controller.signal,
        );

        if (result.ok) {
            quote.value = result.data;
            quoteError.value = null;
        } else {
            quoteError.value = result.message;
        }
    } catch (e) {
        if ((e as Error).name !== 'AbortError') {
            quoteError.value =
                'Could not work out the total. Check your connection.';
        }
    } finally {
        quoting.value = false;
    }
}, 250);

watch(
    [cart, () => orderDiscount.mode, () => orderDiscount.value],
    () => refreshQuote(),
    { deep: true },
);

const grand = computed(() => quote.value?.grand_total ?? '0.00');
const paid = computed(
    () =>
        payments.value.reduce(
            (sum, p) => sum + Math.round((Number(p.amount) || 0) * 100),
            0,
        ) / 100,
);
const remaining = computed(
    () => Math.round((Number(grand.value) - paid.value) * 100) / 100,
);

// Payments ----------------------------------------------------------------
function addPayment(methodId: number): void {
    const method = props.methods.find((m) => m.id === methodId)!;
    const due = remaining.value > 0 ? remaining.value.toFixed(2) : '';

    payments.value.push({
        key: nextKey++,
        payment_method_id: methodId,
        amount: due,
        tendered: method.is_cash ? due : '',
        reference_no: '',
    });
}

const method = (id: number) => props.methods.find((m) => m.id === id)!;
const change = (p: PaymentRow): string =>
    method(p.payment_method_id).is_cash && Number(p.tendered) > Number(p.amount)
        ? (Number(p.tendered) - Number(p.amount)).toFixed(2)
        : '0.00';

// Submit ------------------------------------------------------------------
const ready = computed(
    () =>
        props.branch !== null &&
        cart.value.length > 0 &&
        cart.value.every(
            (l) =>
                (l.type !== 'charge' || l.name.trim() !== '') &&
                Number(l.quantity) > 0,
        ) &&
        quote.value !== null &&
        !quoting.value &&
        quoteError.value === null &&
        remaining.value >= 0 &&
        (remaining.value === 0 ||
            customer.value !== null ||
            props.sales.walk_in_partial),
);

const blocker = computed(() => {
    if (cart.value.length === 0) return 'Add something to sell.';
    if (quoteError.value) return quoteError.value;
    if (remaining.value < 0)
        return 'The payments add up to more than the total.';
    if (
        remaining.value > 0 &&
        customer.value === null &&
        !props.sales.walk_in_partial
    )
        return 'Choose a customer to leave a balance, or take the full amount.';

    return null;
});

function complete(): void {
    processing.value = true;
    errors.value = {};

    router.post(
        checkout.url(),
        {
            branch_id: props.branch!.id,
            customer_id: customer.value?.id ?? null,
            items: itemsPayload(),
            discount: discountPayload(),
            reason: reason.value || null,
            authorizer: quote.value?.needs_approval ? { ...authorizer } : null,
            notes: notes.value || null,
            allow_negative: allowNegative.value,
            payments: payments.value
                .filter((p) => Number(p.amount) > 0)
                .map((p) => ({
                    payment_method_id: p.payment_method_id,
                    amount: p.amount,
                    tendered:
                        method(p.payment_method_id).is_cash && p.tendered !== ''
                            ? p.tendered
                            : null,
                    reference_no: p.reference_no || null,
                })),
        } as never,
        {
            preserveScroll: true,
            onError: (e) => (errors.value = e as Record<string, string>),
            onFinish: () => {
                processing.value = false;
                authorizer.password = '';
            },
        },
    );
}

onMounted(() => document.getElementById('pos-search')?.focus());
const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';
</script>

<template>
    <Head title="Point of sale" />

    <div class="flex flex-col gap-4 p-4 md:p-6">
        <PageHeader
            title="Point of sale"
            :description="
                branch
                    ? `Selling for ${branch.name}.`
                    : 'Choose a branch first.'
            "
        >
            <template #actions>
                <Button variant="ghost" size="sm" as-child>
                    <Link :href="hardware()">Hardware check</Link>
                </Button>
                <span
                    v-if="drawer"
                    class="inline-flex items-center gap-2 rounded-full bg-emerald-100 px-3 py-1 text-xs font-medium text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-300"
                >
                    <Banknote class="size-3.5" /> Drawer open since
                    {{ formatDateTime(drawer.opened_at) }}
                </span>
            </template>
        </PageHeader>

        <Alert v-if="!branch" variant="destructive">
            <AlertDescription>
                Sales are rung up in one branch at a time. Pick a branch in the
                branch switcher at the top, then come back.
            </AlertDescription>
        </Alert>

        <template v-else>
            <Card v-if="!drawer && can.openDrawer">
                <CardContent
                    class="flex flex-col gap-3 p-4 sm:flex-row sm:items-end"
                >
                    <p class="text-sm text-muted-foreground sm:max-w-sm">
                        You have no open drawer. Open one to take cash. Card and
                        e-wallet payments do not need it.
                    </p>
                    <form
                        class="flex items-end gap-2"
                        @submit.prevent="
                            drawerForm.post(openDrawer.url(), {
                                preserveScroll: true,
                            })
                        "
                    >
                        <FormField
                            label="Cash in the drawer now"
                            for="opening_balance"
                            :error="drawerForm.errors.opening_balance"
                        >
                            <Input
                                id="opening_balance"
                                v-model="drawerForm.opening_balance"
                                inputmode="decimal"
                                class="w-40"
                            />
                        </FormField>
                        <Button type="submit" :disabled="drawerForm.processing">
                            <Spinner v-if="drawerForm.processing" /> Open drawer
                        </Button>
                    </form>
                </CardContent>
            </Card>
            <Alert v-else-if="!drawer">
                <AlertDescription
                    >You have no open drawer, so cash payments will be
                    refused.</AlertDescription
                >
            </Alert>

            <div class="grid gap-4 lg:grid-cols-[1fr_24rem]">
                <!-- Left: search and cart -->
                <div class="flex min-w-0 flex-col gap-4">
                    <div class="relative">
                        <Search
                            class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            id="pos-search"
                            ref="searchBox"
                            v-model="query"
                            class="h-11 pl-9 text-base"
                            placeholder="Scan a barcode, or search by name, SKU or code"
                            autocomplete="off"
                            @keydown.enter.prevent="find(true)"
                        />
                        <ul
                            v-if="results.length"
                            class="absolute z-20 mt-1 max-h-96 w-full overflow-auto rounded-md border bg-popover shadow-md"
                        >
                            <li v-for="r in results" :key="`${r.type}-${r.id}`">
                                <button
                                    type="button"
                                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-muted"
                                    @click="add(r)"
                                >
                                    <span>
                                        <span class="font-medium">{{
                                            r.name
                                        }}</span>
                                        <span
                                            class="block text-xs text-muted-foreground"
                                        >
                                            {{ r.code }} · {{ r.type }}
                                            <template v-if="r.on_hand !== null">
                                                · {{ r.on_hand }} on
                                                hand</template
                                            >
                                        </span>
                                    </span>
                                    <span class="font-medium">{{
                                        money(r.price)
                                    }}</span>
                                </button>
                            </li>
                        </ul>
                    </div>

                    <Card>
                        <CardHeader
                            class="flex-row items-center justify-between"
                        >
                            <CardTitle class="text-base">Cart</CardTitle>
                            <Button
                                variant="outline"
                                size="sm"
                                @click="addCharge"
                                ><Plus /> Other charge</Button
                            >
                        </CardHeader>
                        <CardContent class="p-0">
                            <p
                                v-if="!cart.length"
                                class="p-6 text-center text-sm text-muted-foreground"
                            >
                                Nothing in the cart yet. Scan or search to add
                                items.
                            </p>
                            <div v-else class="overflow-x-auto">
                                <table class="w-full text-sm">
                                    <thead
                                        class="bg-muted/50 text-left text-muted-foreground"
                                    >
                                        <tr>
                                            <th class="px-3 py-2 font-medium">
                                                Item
                                            </th>
                                            <th
                                                class="w-24 px-3 py-2 font-medium"
                                            >
                                                Qty
                                            </th>
                                            <th
                                                class="w-32 px-3 py-2 font-medium"
                                            >
                                                Price
                                            </th>
                                            <th
                                                v-if="can.discount"
                                                class="w-40 px-3 py-2 font-medium"
                                            >
                                                Discount
                                            </th>
                                            <th
                                                class="w-28 px-3 py-2 text-right font-medium"
                                            >
                                                Total
                                            </th>
                                            <th class="w-10" />
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y">
                                        <tr
                                            v-for="(line, i) in cart"
                                            :key="line.key"
                                            class="align-top"
                                        >
                                            <td class="px-3 py-2">
                                                <Input
                                                    v-if="
                                                        line.type === 'charge'
                                                    "
                                                    v-model="line.name"
                                                    placeholder="Describe the charge"
                                                    maxlength="255"
                                                />
                                                <template v-else>
                                                    <p class="font-medium">
                                                        {{ line.name }}
                                                    </p>
                                                    <p
                                                        class="text-xs text-muted-foreground"
                                                    >
                                                        {{ line.code }}
                                                        <template
                                                            v-if="
                                                                line.on_hand !==
                                                                    null &&
                                                                Number(
                                                                    line.quantity,
                                                                ) > line.on_hand
                                                            "
                                                        >
                                                            ·
                                                            <span
                                                                class="text-red-600"
                                                                >only
                                                                {{
                                                                    line.on_hand
                                                                }}
                                                                on hand</span
                                                            >
                                                        </template>
                                                    </p>
                                                </template>
                                                <InputError
                                                    :message="
                                                        errors[
                                                            `items.${i}.id`
                                                        ] ??
                                                        errors[
                                                            `items.${i}.description`
                                                        ]
                                                    "
                                                />
                                            </td>
                                            <td class="px-3 py-2">
                                                <Input
                                                    v-model="line.quantity"
                                                    type="number"
                                                    min="1"
                                                    step="1"
                                                    :aria-label="`Quantity of ${line.name}`"
                                                />
                                            </td>
                                            <td class="px-3 py-2">
                                                <Input
                                                    v-model="line.unit_price"
                                                    inputmode="decimal"
                                                    :disabled="
                                                        line.type !==
                                                            'charge' &&
                                                        !can.overridePrice
                                                    "
                                                    :aria-label="`Price of ${line.name}`"
                                                />
                                                <InputError
                                                    :message="
                                                        errors[
                                                            `items.${i}.unit_price`
                                                        ]
                                                    "
                                                />
                                            </td>
                                            <td
                                                v-if="can.discount"
                                                class="px-3 py-2"
                                            >
                                                <div class="flex gap-1">
                                                    <Input
                                                        v-model="
                                                            line.discount_value
                                                        "
                                                        inputmode="decimal"
                                                        class="w-20"
                                                        placeholder="0"
                                                        :aria-label="`Discount on ${line.name}`"
                                                    />
                                                    <NativeSelect
                                                        v-model="
                                                            line.discount_mode
                                                        "
                                                        class="w-16"
                                                        :options="[
                                                            {
                                                                value: 'percent',
                                                                label: '%',
                                                            },
                                                            {
                                                                value: 'amount',
                                                                label: '₱',
                                                            },
                                                        ]"
                                                    />
                                                </div>
                                                <InputError
                                                    :message="
                                                        errors[
                                                            `items.${i}.discount`
                                                        ]
                                                    "
                                                />
                                            </td>
                                            <td
                                                class="px-3 py-2 text-right font-medium"
                                            >
                                                {{
                                                    quote?.lines[i]
                                                        ? money(
                                                              quote.lines[i]
                                                                  .line_total,
                                                          )
                                                        : '—'
                                                }}
                                            </td>
                                            <td class="px-2 py-2">
                                                <Button
                                                    variant="ghost"
                                                    size="icon-sm"
                                                    :aria-label="`Remove ${line.name}`"
                                                    @click="
                                                        removeLine(line.key)
                                                    "
                                                >
                                                    <Trash2
                                                        class="text-destructive"
                                                    />
                                                </Button>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                            <InputError
                                class="px-3 pb-2"
                                :message="errors.items"
                            />
                        </CardContent>
                    </Card>
                </div>

                <!-- Right: customer, totals, payment -->
                <div class="flex flex-col gap-4">
                    <Card>
                        <CardContent class="flex flex-col gap-2 p-4">
                            <p
                                class="text-xs font-medium text-muted-foreground"
                            >
                                Customer
                            </p>
                            <div
                                v-if="customer"
                                class="flex items-center justify-between rounded-md border px-3 py-2 text-sm"
                            >
                                <span class="flex items-center gap-2"
                                    ><UserRound class="size-4" />
                                    {{ customer.full_name }}
                                    <span
                                        class="text-xs text-muted-foreground"
                                        >{{ customer.phone }}</span
                                    ></span
                                >
                                <Button
                                    variant="ghost"
                                    size="icon-sm"
                                    aria-label="Remove customer"
                                    @click="customer = null"
                                    ><X
                                /></Button>
                            </div>
                            <div v-else class="relative">
                                <Input
                                    v-model="customerQuery"
                                    placeholder="Walk-in. Search to attach a customer"
                                    autocomplete="off"
                                />
                                <ul
                                    v-if="customerResults.length"
                                    class="absolute z-20 mt-1 w-full overflow-hidden rounded-md border bg-popover shadow-md"
                                >
                                    <li
                                        v-for="c in customerResults"
                                        :key="c.id"
                                    >
                                        <button
                                            type="button"
                                            class="flex w-full justify-between px-3 py-2 text-left text-sm hover:bg-muted"
                                            @click="chooseCustomer(c)"
                                        >
                                            <span class="font-medium">{{
                                                c.full_name
                                            }}</span>
                                            <span
                                                class="text-xs text-muted-foreground"
                                                >{{ c.customer_code }} ·
                                                {{ c.phone }}</span
                                            >
                                        </button>
                                    </li>
                                </ul>
                            </div>
                            <InputError :message="errors.customer_id" />
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent class="flex flex-col gap-3 p-4 text-sm">
                            <dl class="grid gap-1">
                                <div class="flex justify-between">
                                    <dt class="text-muted-foreground">
                                        Subtotal
                                    </dt>
                                    <dd>{{ money(quote?.subtotal) }}</dd>
                                </div>
                                <div
                                    v-if="
                                        quote &&
                                        Number(quote.discount_total) > 0
                                    "
                                    class="flex justify-between"
                                >
                                    <dt class="text-muted-foreground">
                                        Discount
                                    </dt>
                                    <dd>− {{ money(quote.discount_total) }}</dd>
                                </div>
                                <div
                                    v-if="quote && Number(sales.tax_rate) > 0"
                                    class="flex justify-between"
                                >
                                    <dt class="text-muted-foreground">
                                        {{ sales.tax_label }}
                                        {{
                                            sales.tax_inclusive
                                                ? '(included)'
                                                : ''
                                        }}
                                    </dt>
                                    <dd>{{ money(quote.tax_total) }}</dd>
                                </div>
                                <div
                                    class="flex justify-between border-t pt-2 text-lg font-semibold"
                                >
                                    <dt>Total</dt>
                                    <dd>{{ money(grand) }}</dd>
                                </div>
                            </dl>

                            <div
                                v-if="can.discount"
                                class="flex items-end gap-2"
                            >
                                <FormField
                                    label="Discount on the whole sale"
                                    for="order_discount"
                                    class="flex-1"
                                    :error="
                                        errors['discount.value'] ??
                                        errors.discount
                                    "
                                >
                                    <Input
                                        id="order_discount"
                                        v-model="orderDiscount.value"
                                        inputmode="decimal"
                                        placeholder="0"
                                    />
                                </FormField>
                                <NativeSelect
                                    v-model="orderDiscount.mode"
                                    class="w-20"
                                    :options="[
                                        { value: 'percent', label: '%' },
                                        { value: 'amount', label: '₱' },
                                    ]"
                                />
                            </div>

                            <div
                                v-if="quote?.needs_approval"
                                class="grid gap-2 rounded-md border border-amber-300 bg-amber-50 p-3 dark:border-amber-500/40 dark:bg-amber-500/10"
                            >
                                <p class="text-xs font-medium">
                                    This discount is
                                    {{ quote.discount_percent }}%, over your
                                    {{ sales.discount_limit }}% limit. A manager
                                    must approve it.
                                </p>
                                <Input
                                    v-model="authorizer.username"
                                    placeholder="Manager username"
                                    autocomplete="off"
                                    aria-label="Manager username"
                                />
                                <Input
                                    v-model="authorizer.password"
                                    type="password"
                                    placeholder="Manager password"
                                    autocomplete="off"
                                    aria-label="Manager password"
                                />
                                <InputError :message="errors.authorizer" />
                            </div>
                            <FormField
                                v-if="quote?.needs_reason"
                                label="Reason for the discount or changed price"
                                for="reason"
                                :error="errors.reason"
                                required
                            >
                                <Input
                                    id="reason"
                                    v-model="reason"
                                    maxlength="255"
                                />
                            </FormField>
                        </CardContent>
                    </Card>

                    <Card v-if="can.acceptPayments">
                        <CardHeader
                            ><CardTitle class="text-base"
                                >Payment</CardTitle
                            ></CardHeader
                        >
                        <CardContent class="flex flex-col gap-3 text-sm">
                            <div class="flex flex-wrap gap-2">
                                <Button
                                    v-for="m in methods"
                                    :key="m.id"
                                    variant="outline"
                                    size="sm"
                                    :disabled="cart.length === 0"
                                    @click="addPayment(m.id)"
                                >
                                    <Plus /> {{ m.name }}
                                </Button>
                            </div>

                            <div
                                v-for="(p, i) in payments"
                                :key="p.key"
                                class="grid gap-2 rounded-md border p-3"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="font-medium">{{
                                        method(p.payment_method_id).name
                                    }}</span>
                                    <Button
                                        variant="ghost"
                                        size="icon-sm"
                                        :aria-label="`Remove ${method(p.payment_method_id).name} payment`"
                                        @click="
                                            payments = payments.filter(
                                                (x) => x.key !== p.key,
                                            )
                                        "
                                        ><X
                                    /></Button>
                                </div>
                                <div class="grid grid-cols-2 gap-2">
                                    <FormField
                                        label="Amount"
                                        :for="`pay-amount-${p.key}`"
                                    >
                                        <Input
                                            :id="`pay-amount-${p.key}`"
                                            v-model="p.amount"
                                            inputmode="decimal"
                                        />
                                    </FormField>
                                    <FormField
                                        v-if="
                                            method(p.payment_method_id).is_cash
                                        "
                                        label="Cash handed over"
                                        :for="`pay-tendered-${p.key}`"
                                    >
                                        <Input
                                            :id="`pay-tendered-${p.key}`"
                                            v-model="p.tendered"
                                            inputmode="decimal"
                                        />
                                    </FormField>
                                    <FormField
                                        v-else
                                        :label="
                                            method(p.payment_method_id)
                                                .requires_reference
                                                ? 'Reference number'
                                                : 'Reference (optional)'
                                        "
                                        :for="`pay-ref-${p.key}`"
                                    >
                                        <Input
                                            :id="`pay-ref-${p.key}`"
                                            v-model="p.reference_no"
                                            maxlength="80"
                                        />
                                    </FormField>
                                </div>
                                <p
                                    v-if="Number(change(p)) > 0"
                                    class="text-base font-semibold"
                                >
                                    Change: {{ money(change(p)) }}
                                </p>
                                <InputError
                                    :message="
                                        errors[`payments.${i}.amount`] ??
                                        errors[
                                            `payments.${i}.payment_method_id`
                                        ]
                                    "
                                />
                            </div>
                            <InputError :message="errors.payments" />

                            <dl class="grid gap-1">
                                <div class="flex justify-between">
                                    <dt class="text-muted-foreground">Paid</dt>
                                    <dd>{{ money(paid) }}</dd>
                                </div>
                                <div
                                    class="flex justify-between font-medium"
                                    :class="remaining < 0 ? 'text-red-600' : ''"
                                >
                                    <dt>
                                        {{
                                            remaining < 0
                                                ? 'Too much'
                                                : 'Still to pay'
                                        }}
                                    </dt>
                                    <dd>{{ money(Math.abs(remaining)) }}</dd>
                                </div>
                            </dl>
                        </CardContent>
                    </Card>

                    <FormField
                        label="Notes"
                        for="pos_notes"
                        :error="errors.notes"
                    >
                        <textarea
                            id="pos_notes"
                            v-model="notes"
                            rows="2"
                            maxlength="1000"
                            :class="textarea"
                        />
                    </FormField>
                    <label
                        v-if="can.allowNegative"
                        class="flex items-center gap-2 text-sm"
                    >
                        <input v-model="allowNegative" type="checkbox" /> Allow
                        stock to go below zero for this sale
                    </label>

                    <Alert v-if="errors.branch_id" variant="destructive"
                        ><AlertDescription>{{
                            errors.branch_id
                        }}</AlertDescription></Alert
                    >
                    <p
                        v-if="blocker && cart.length"
                        class="text-xs text-muted-foreground"
                    >
                        {{ blocker }}
                    </p>
                    <Button
                        size="lg"
                        :disabled="!ready || processing"
                        @click="complete"
                    >
                        <Spinner v-if="processing" /> Complete sale ·
                        {{ money(grand) }}
                    </Button>
                </div>
            </div>
        </template>
    </div>
</template>
