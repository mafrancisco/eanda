<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, store, update } from '@/routes/suppliers';

type Supplier = {
    id: number;
    code: string;
    name: string;
    contact_person: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    payment_terms: string | null;
    notes: string | null;
    is_active: boolean;
};

const props = defineProps<{
    supplier: Supplier | null;
    suggestedCode: string | null;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Suppliers', href: index() }] },
});

const form = useForm({
    code: props.supplier?.code ?? props.suggestedCode ?? '',
    name: props.supplier?.name ?? '',
    contact_person: props.supplier?.contact_person ?? '',
    phone: props.supplier?.phone ?? '',
    email: props.supplier?.email ?? '',
    address: props.supplier?.address ?? '',
    payment_terms: props.supplier?.payment_terms ?? '',
    notes: props.supplier?.notes ?? '',
    is_active: props.supplier?.is_active ?? true,
});

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function submit(): void {
    if (props.supplier) {
        form.put(update.url(props.supplier.id));
    } else {
        form.post(store.url());
    }
}
</script>

<template>
    <Head :title="supplier ? `Edit ${supplier.name}` : 'Add supplier'" />

    <form class="flex flex-col gap-6 p-4 md:p-6" @submit.prevent="submit">
        <PageHeader
            :title="supplier ? `Edit ${supplier.name}` : 'Add supplier'"
            description="Supplier details are shared by every branch."
        />

        <Card>
            <CardContent class="grid max-w-3xl gap-4 p-4 sm:grid-cols-2">
                <FormField
                    label="Name"
                    for="name"
                    :error="form.errors.name"
                    required
                >
                    <Input id="name" v-model="form.name" maxlength="255" />
                </FormField>
                <FormField
                    label="Code"
                    for="code"
                    :error="form.errors.code"
                    hint="Short and unique, for example SUP-001."
                    required
                >
                    <Input id="code" v-model="form.code" maxlength="30" />
                </FormField>
                <FormField
                    label="Contact person"
                    for="contact_person"
                    :error="form.errors.contact_person"
                >
                    <Input
                        id="contact_person"
                        v-model="form.contact_person"
                        maxlength="255"
                    />
                </FormField>
                <FormField label="Phone" for="phone" :error="form.errors.phone">
                    <Input id="phone" v-model="form.phone" maxlength="50" />
                </FormField>
                <FormField label="Email" for="email" :error="form.errors.email">
                    <Input
                        id="email"
                        v-model="form.email"
                        type="email"
                        maxlength="255"
                    />
                </FormField>
                <FormField
                    label="Payment terms"
                    for="payment_terms"
                    :error="form.errors.payment_terms"
                    hint="For example: 30 days, cash on delivery."
                >
                    <Input
                        id="payment_terms"
                        v-model="form.payment_terms"
                        maxlength="100"
                    />
                </FormField>
                <FormField
                    label="Address"
                    for="address"
                    :error="form.errors.address"
                    class="sm:col-span-2"
                >
                    <Input
                        id="address"
                        v-model="form.address"
                        maxlength="500"
                    />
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
                        :class="textarea"
                    />
                </FormField>
                <label class="flex items-center gap-2 text-sm sm:col-span-2">
                    <input v-model="form.is_active" type="checkbox" />
                    Active. Inactive suppliers cannot be chosen on new
                    documents.
                </label>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                {{ supplier ? 'Save changes' : 'Add supplier' }}
            </Button>
            <Button
                type="button"
                variant="outline"
                @click="router.visit(index())"
                >Cancel</Button
            >
        </div>
    </form>
</template>
