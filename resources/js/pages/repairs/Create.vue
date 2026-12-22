<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { computed, ref, watch } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { customers as customerSearch, index, store } from '@/routes/repairs';

type FoundDevice = { id: number; name: string; imei: string | null };
type Found = {
    id: number;
    customer_code: string;
    full_name: string;
    phone: string;
    devices: FoundDevice[];
};

const props = defineProps<{
    branches: { value: number; label: string }[];
    currentBranchId: number | null;
    technicians: { value: number; label: string; branch_ids: number[] }[];
    brands: { name: string; models: string[] }[];
    canAssign: boolean;
    canTakePayment: boolean;
    paymentMethods: {
        id: number;
        name: string;
        is_cash: boolean;
        requires_reference: boolean;
    }[];
    maxPhotos: number;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Repairs', href: index() }] },
});

const form = useForm({
    branch_id: props.currentBranchId as number | null,
    customer_mode: 'existing' as 'existing' | 'new',
    customer_id: null as number | null,
    new_customer_name: '',
    new_customer_phone: '',
    new_customer_email: '',
    confirm_duplicate: false,
    device_mode: 'new' as 'existing' | 'new',
    device_id: null as number | null,
    brand_text: '',
    model_text: '',
    imei: '',
    serial_number: '',
    color: '',
    reported_problem: '',
    device_condition: '',
    physical_damage: '',
    accessories_received: '',
    device_passcode: '',
    initial_diagnosis: '',
    estimated_cost: '0.00',
    down_payment: '',
    payment_method_id: (props.paymentMethods[0]?.id ?? null) as number | null,
    tendered: '',
    reference_no: '',
    estimated_completion_at: '',
    priority: 'normal',
    technician_id: null as number | null,
    photos: [] as File[],
});

// Customer search
const query = ref('');
const results = ref<Found[]>([]);
const selected = ref<Found | null>(null);
const searching = ref(false);

const search = useDebounceFn(async () => {
    if (query.value.trim().length < 2) {
        results.value = [];

        return;
    }

    searching.value = true;
    const response = await fetch(
        `${customerSearch.url()}?${new URLSearchParams({ q: query.value })}`,
        { headers: { Accept: 'application/json' } },
    );
    results.value = response.ok ? (await response.json()).customers : [];
    searching.value = false;
}, 300);

watch(query, search);

function choose(customer: Found): void {
    selected.value = customer;
    form.customer_id = customer.id;
    form.device_mode = customer.devices.length ? 'existing' : 'new';
    form.device_id = customer.devices[0]?.id ?? null;
    results.value = [];
    query.value = '';
}

function clearCustomer(): void {
    selected.value = null;
    form.customer_id = null;
    form.device_mode = 'new';
    form.device_id = null;
}

watch(
    () => form.customer_mode,
    (mode) => {
        if (mode === 'new') {
            clearCustomer();
        } else {
            form.confirm_duplicate = false;
        }
    },
);

const savedDevices = computed(() =>
    form.customer_mode === 'existing' ? (selected.value?.devices ?? []) : [],
);
const useSavedDevice = computed(
    () => form.device_mode === 'existing' && savedDevices.value.length > 0,
);

const modelSuggestions = computed(
    () =>
        props.brands.find(
            (b) =>
                b.name.toLowerCase() === form.brand_text.trim().toLowerCase(),
        )?.models ?? [],
);

const branchTechnicians = computed(() =>
    props.technicians
        .filter(
            (t) =>
                form.branch_id !== null &&
                t.branch_ids.includes(Number(form.branch_id)),
        )
        .map((t) => ({ value: t.value, label: t.label })),
);

watch(
    () => form.branch_id,
    () => {
        if (
            !branchTechnicians.value.some((t) => t.value === form.technician_id)
        ) {
            form.technician_id = null;
        }
    },
);

// Photos
const previews = computed(() =>
    form.photos.map((file) => URL.createObjectURL(file)),
);

function addPhotos(event: Event): void {
    const input = event.target as HTMLInputElement;
    form.photos = [...form.photos, ...Array.from(input.files ?? [])].slice(
        0,
        props.maxPhotos,
    );
    input.value = '';
}

function removePhoto(index: number): void {
    form.photos = form.photos.filter((_, i) => i !== index);
}

function submit(): void {
    form.post(store.url(), { preserveScroll: true, forceFormData: true });
}

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';
</script>

<template>
    <Head title="Receive device" />

    <form
        class="flex max-w-4xl flex-col gap-6 p-4 md:p-6"
        @submit.prevent="submit"
    >
        <PageHeader
            title="Receive device"
            description="Record the customer, the device and its condition. A job number is issued when you save."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Branch</CardTitle></CardHeader
            >
            <CardContent>
                <FormField
                    label="Receiving branch"
                    for="branch_id"
                    :error="form.errors.branch_id"
                    required
                >
                    <NativeSelect
                        id="branch_id"
                        v-model="form.branch_id"
                        placeholder="Select branch"
                        :options="branches"
                    />
                </FormField>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Customer</CardTitle></CardHeader
            >
            <CardContent class="flex flex-col gap-4">
                <div class="flex gap-4 text-sm">
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="form.customer_mode"
                            type="radio"
                            value="existing"
                        />
                        Existing customer</label
                    >
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="form.customer_mode"
                            type="radio"
                            value="new"
                        />
                        New customer</label
                    >
                </div>

                <template v-if="form.customer_mode === 'existing'">
                    <div
                        v-if="selected"
                        class="flex items-center justify-between rounded-md border p-3 text-sm"
                    >
                        <div>
                            <p class="font-medium">{{ selected.full_name }}</p>
                            <p class="text-muted-foreground">
                                {{ selected.customer_code }} ·
                                {{ selected.phone }}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="clearCustomer"
                            >Change</Button
                        >
                    </div>
                    <FormField
                        v-else
                        label="Find customer"
                        for="customer-search"
                        :error="form.errors.customer_id"
                        hint="Search by name, phone or customer code."
                    >
                        <div class="relative">
                            <Input
                                id="customer-search"
                                v-model="query"
                                autocomplete="off"
                            />
                            <ul
                                v-if="results.length"
                                class="absolute z-10 mt-1 w-full overflow-hidden rounded-md border bg-popover text-sm shadow-md"
                            >
                                <li v-for="c in results" :key="c.id">
                                    <button
                                        type="button"
                                        class="w-full px-3 py-2 text-left hover:bg-muted"
                                        @click="choose(c)"
                                    >
                                        <span class="font-medium">{{
                                            c.full_name
                                        }}</span>
                                        <span class="text-muted-foreground">
                                            · {{ c.phone }} ·
                                            {{ c.customer_code }}</span
                                        >
                                    </button>
                                </li>
                            </ul>
                            <p
                                v-else-if="
                                    query.trim().length >= 2 && !searching
                                "
                                class="mt-1 text-xs text-muted-foreground"
                            >
                                No match. Choose "New customer" to add one.
                            </p>
                        </div>
                    </FormField>
                </template>

                <div v-else class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Full name"
                        for="new_customer_name"
                        :error="form.errors.new_customer_name"
                        required
                    >
                        <Input
                            id="new_customer_name"
                            v-model="form.new_customer_name"
                        />
                    </FormField>
                    <FormField
                        label="Phone"
                        for="new_customer_phone"
                        :error="form.errors.new_customer_phone"
                        required
                    >
                        <Input
                            id="new_customer_phone"
                            v-model="form.new_customer_phone"
                            type="tel"
                        />
                    </FormField>
                    <FormField
                        label="Email"
                        for="new_customer_email"
                        :error="form.errors.new_customer_email"
                        class="sm:col-span-2"
                    >
                        <Input
                            id="new_customer_email"
                            v-model="form.new_customer_email"
                            type="email"
                        />
                    </FormField>
                    <div
                        v-if="form.errors.confirm_duplicate"
                        class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 sm:col-span-2 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                        role="alert"
                    >
                        <p>{{ form.errors.confirm_duplicate }}</p>
                        <label class="mt-2 flex items-center gap-2">
                            <input
                                v-model="form.confirm_duplicate"
                                type="checkbox"
                                class="size-4"
                            />
                            This is a different person. Save anyway.
                        </label>
                    </div>
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Device</CardTitle></CardHeader
            >
            <CardContent class="flex flex-col gap-4">
                <div v-if="savedDevices.length" class="flex gap-4 text-sm">
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="form.device_mode"
                            type="radio"
                            value="existing"
                        />
                        Saved device</label
                    >
                    <label class="flex items-center gap-2"
                        ><input
                            v-model="form.device_mode"
                            type="radio"
                            value="new"
                        />
                        Different device</label
                    >
                </div>

                <FormField
                    v-if="useSavedDevice"
                    label="Device"
                    for="device_id"
                    :error="form.errors.device_id"
                    required
                >
                    <NativeSelect
                        id="device_id"
                        v-model="form.device_id"
                        :options="
                            savedDevices.map((d) => ({
                                value: d.id,
                                label: d.imei
                                    ? `${d.name} (${d.imei})`
                                    : d.name,
                            }))
                        "
                    />
                </FormField>

                <div v-else class="grid gap-4 sm:grid-cols-2">
                    <FormField
                        label="Brand"
                        for="brand_text"
                        :error="form.errors.brand_text"
                        required
                    >
                        <Input
                            id="brand_text"
                            v-model="form.brand_text"
                            list="brand-list"
                            autocomplete="off"
                        />
                        <datalist id="brand-list">
                            <option
                                v-for="b in brands"
                                :key="b.name"
                                :value="b.name"
                            />
                        </datalist>
                    </FormField>
                    <FormField
                        label="Model"
                        for="model_text"
                        :error="form.errors.model_text"
                        required
                    >
                        <Input
                            id="model_text"
                            v-model="form.model_text"
                            list="model-list"
                            autocomplete="off"
                        />
                        <datalist id="model-list">
                            <option
                                v-for="m in modelSuggestions"
                                :key="m"
                                :value="m"
                            />
                        </datalist>
                    </FormField>
                    <FormField
                        label="IMEI"
                        for="imei"
                        :error="form.errors.imei"
                        hint="14 to 16 digits. Dial *#06# to show it."
                    >
                        <Input
                            id="imei"
                            v-model="form.imei"
                            inputmode="numeric"
                        />
                    </FormField>
                    <FormField
                        label="Serial number"
                        for="serial_number"
                        :error="form.errors.serial_number"
                    >
                        <Input
                            id="serial_number"
                            v-model="form.serial_number"
                        />
                    </FormField>
                    <FormField
                        label="Color"
                        for="color"
                        :error="form.errors.color"
                    >
                        <Input id="color" v-model="form.color" />
                    </FormField>
                </div>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Problem and condition</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Reported problem"
                    for="reported_problem"
                    :error="form.errors.reported_problem"
                    class="sm:col-span-2"
                    required
                >
                    <textarea
                        id="reported_problem"
                        v-model="form.reported_problem"
                        rows="3"
                        maxlength="2000"
                        :class="textarea"
                    />
                </FormField>
                <FormField
                    label="Device condition"
                    for="device_condition"
                    :error="form.errors.device_condition"
                >
                    <textarea
                        id="device_condition"
                        v-model="form.device_condition"
                        rows="2"
                        maxlength="2000"
                        :class="textarea"
                    />
                </FormField>
                <FormField
                    label="Physical damage"
                    for="physical_damage"
                    :error="form.errors.physical_damage"
                >
                    <textarea
                        id="physical_damage"
                        v-model="form.physical_damage"
                        rows="2"
                        maxlength="2000"
                        :class="textarea"
                    />
                </FormField>
                <FormField
                    label="Accessories received"
                    for="accessories_received"
                    :error="form.errors.accessories_received"
                    hint="For example charger, SIM tray, case."
                >
                    <Input
                        id="accessories_received"
                        v-model="form.accessories_received"
                    />
                </FormField>
                <FormField
                    label="Device passcode"
                    for="device_passcode"
                    :error="form.errors.device_passcode"
                    hint="Optional. Stored encrypted and cleared when the job is released or cancelled."
                >
                    <Input
                        id="device_passcode"
                        v-model="form.device_passcode"
                        type="password"
                        autocomplete="off"
                    />
                </FormField>
                <FormField
                    label="Initial diagnosis"
                    for="initial_diagnosis"
                    :error="form.errors.initial_diagnosis"
                    class="sm:col-span-2"
                >
                    <textarea
                        id="initial_diagnosis"
                        v-model="form.initial_diagnosis"
                        rows="2"
                        maxlength="2000"
                        :class="textarea"
                    />
                </FormField>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Estimate and handling</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Estimated cost"
                    for="estimated_cost"
                    :error="form.errors.estimated_cost"
                >
                    <Input
                        id="estimated_cost"
                        v-model="form.estimated_cost"
                        inputmode="decimal"
                    />
                </FormField>
                <FormField
                    v-if="canTakePayment"
                    label="Down payment"
                    for="down_payment"
                    :error="form.errors.down_payment"
                    hint="Optional. Money taken now counts toward the bill."
                >
                    <Input
                        id="down_payment"
                        v-model="form.down_payment"
                        inputmode="decimal"
                        placeholder="0.00"
                    />
                </FormField>
                <template
                    v-if="canTakePayment && Number(form.down_payment) > 0"
                >
                    <FormField
                        label="Paid by"
                        for="payment_method_id"
                        :error="form.errors.payment_method_id"
                    >
                        <NativeSelect
                            id="payment_method_id"
                            v-model="form.payment_method_id"
                            :options="
                                paymentMethods.map((m) => ({
                                    value: m.id,
                                    label: m.name,
                                }))
                            "
                        />
                    </FormField>
                    <FormField
                        v-if="
                            paymentMethods.find(
                                (m) => m.id === form.payment_method_id,
                            )?.is_cash
                        "
                        label="Cash handed over"
                        for="tendered"
                        :error="form.errors.tendered"
                    >
                        <Input
                            id="tendered"
                            v-model="form.tendered"
                            inputmode="decimal"
                        />
                    </FormField>
                    <FormField
                        v-else
                        label="Reference number"
                        for="reference_no"
                        :error="form.errors.reference_no"
                    >
                        <Input
                            id="reference_no"
                            v-model="form.reference_no"
                            maxlength="80"
                        />
                    </FormField>
                </template>
                <FormField
                    label="Estimated completion"
                    for="estimated_completion_at"
                    :error="form.errors.estimated_completion_at"
                >
                    <Input
                        id="estimated_completion_at"
                        v-model="form.estimated_completion_at"
                        type="date"
                    />
                </FormField>
                <FormField
                    label="Priority"
                    for="priority"
                    :error="form.errors.priority"
                >
                    <NativeSelect
                        id="priority"
                        v-model="form.priority"
                        :options="[
                            { value: 'normal', label: 'Normal' },
                            { value: 'urgent', label: 'Urgent' },
                        ]"
                    />
                </FormField>
                <FormField
                    v-if="canAssign"
                    label="Technician"
                    for="technician_id"
                    :error="form.errors.technician_id"
                    hint="Technicians assigned to the selected branch."
                >
                    <NativeSelect
                        id="technician_id"
                        v-model="form.technician_id"
                        placeholder="Assign later"
                        :options="branchTechnicians"
                    />
                </FormField>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Photos</CardTitle></CardHeader
            >
            <CardContent class="flex flex-col gap-3">
                <input
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    multiple
                    class="text-sm"
                    :disabled="form.photos.length >= maxPhotos"
                    @change="addPhotos"
                />
                <p class="text-xs text-muted-foreground">
                    Up to {{ maxPhotos }} photos, 5 MB each. Take photos of
                    existing damage.
                </p>
                <p
                    v-for="(message, key) in form.errors"
                    v-show="String(key).startsWith('photos')"
                    :key="key"
                    class="text-sm text-destructive"
                >
                    {{ message }}
                </p>
                <div
                    v-if="form.photos.length"
                    class="grid grid-cols-3 gap-3 sm:grid-cols-5"
                >
                    <div v-for="(src, i) in previews" :key="i" class="relative">
                        <img
                            :src="src"
                            :alt="`Photo ${i + 1}`"
                            class="aspect-square w-full rounded-md border object-cover"
                        />
                        <button
                            type="button"
                            class="absolute top-1 right-1 rounded-full bg-background/90 px-1.5 text-xs shadow"
                            :aria-label="`Remove photo ${i + 1}`"
                            @click="removePhoto(i)"
                        >
                            ✕
                        </button>
                    </div>
                </div>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                Receive device
            </Button>
            <Button variant="outline" as-child
                ><Link :href="index()">Cancel</Link></Button
            >
        </div>
    </form>
</template>
