<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { ref, watch } from 'vue';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { duplicates, index, show, store, update } from '@/routes/customers';

type Customer = {
    id: number;
    customer_code: string;
    full_name: string;
    phone: string;
    email: string | null;
    address: string | null;
    notes: string | null;
};

type Match = {
    id: number;
    customer_code: string;
    full_name: string;
    phone: string;
};

const props = defineProps<{ customer: Customer | null }>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Customers', href: index() }] },
});

const title = props.customer
    ? `Edit ${props.customer.full_name}`
    : 'Add customer';

const form = useForm({
    full_name: props.customer?.full_name ?? '',
    phone: props.customer?.phone ?? '',
    email: props.customer?.email ?? '',
    address: props.customer?.address ?? '',
    notes: props.customer?.notes ?? '',
    confirm_duplicate: false,
});

const matches = ref<Match[]>([]);

const lookup = useDebounceFn(async () => {
    if (form.phone.replace(/\D/g, '').length < 7) {
        matches.value = [];

        return;
    }

    const query = new URLSearchParams({ phone: form.phone });
    if (props.customer) {
        query.set('ignore', String(props.customer.id));
    }

    const response = await fetch(`${duplicates.url()}?${query}`, {
        headers: { Accept: 'application/json' },
    });
    matches.value = response.ok ? (await response.json()).duplicates : [];
}, 400);

watch(() => form.phone, lookup, { immediate: !!props.customer });
watch(matches, (value) => {
    if (value.length === 0) {
        form.confirm_duplicate = false;
    }
});

function submit(): void {
    if (props.customer) {
        form.put(update.url(props.customer.id), { preserveScroll: true });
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
            description="Contact details used for repair updates and receipts."
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Customer details</CardTitle>
            </CardHeader>
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Full name"
                    for="full_name"
                    :error="form.errors.full_name"
                    class="sm:col-span-2"
                    required
                >
                    <Input id="full_name" v-model="form.full_name" />
                </FormField>
                <FormField
                    label="Phone"
                    for="phone"
                    :error="form.errors.phone"
                    required
                >
                    <Input id="phone" v-model="form.phone" type="tel" />
                </FormField>
                <FormField label="Email" for="email" :error="form.errors.email">
                    <Input id="email" v-model="form.email" type="email" />
                </FormField>

                <div
                    v-if="matches.length > 0 || form.errors.confirm_duplicate"
                    class="rounded-md border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900 sm:col-span-2 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200"
                    role="alert"
                >
                    <p class="font-medium">
                        A customer with this phone number already exists.
                    </p>
                    <ul class="mt-1 list-disc pl-5">
                        <li v-for="m in matches" :key="m.id">
                            <Link
                                :href="show(m.id)"
                                class="underline"
                                target="_blank"
                                >{{ m.full_name }}</Link
                            >
                            ({{ m.customer_code }}, {{ m.phone }})
                        </li>
                    </ul>
                    <label class="mt-2 flex items-center gap-2">
                        <input
                            v-model="form.confirm_duplicate"
                            type="checkbox"
                            class="size-4"
                        />
                        This is a different person. Save anyway.
                    </label>
                </div>

                <FormField
                    label="Address"
                    for="address"
                    :error="form.errors.address"
                    class="sm:col-span-2"
                >
                    <Input id="address" v-model="form.address" />
                </FormField>
                <FormField
                    label="Notes"
                    for="notes"
                    :error="form.errors.notes"
                    class="sm:col-span-2"
                >
                    <textarea
                        id="notes"
                        v-model="form.notes"
                        rows="3"
                        maxlength="2000"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    />
                </FormField>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                {{ customer ? 'Save changes' : 'Register customer' }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="customer ? show(customer.id) : index()"
                    >Cancel</Link
                >
            </Button>
        </div>
    </form>
</template>
