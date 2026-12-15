<script setup lang="ts">
import { cloneJson } from '@/lib/utils';
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import OperatingHoursInput from '@/components/app/OperatingHoursInput.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, store, update } from '@/routes/admin/branches';
import type { OperatingHours } from '@/types';

type Branch = {
    id: number;
    code: string;
    name: string;
    address: string | null;
    phone: string | null;
    email: string | null;
    manager_id: number | null;
    operating_hours: OperatingHours | null;
    receipt_footer: string | null;
    is_active: boolean;
};

const props = defineProps<{
    branch: Branch | null;
    managers: { id: number; name: string }[];
    defaultHours: OperatingHours;
    canEditAll: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Branches', href: index() }],
    },
});

const title = props.branch ? `Edit ${props.branch.name}` : 'Add branch';

const form = useForm({
    code: props.branch?.code ?? '',
    name: props.branch?.name ?? '',
    address: props.branch?.address ?? '',
    phone: props.branch?.phone ?? '',
    email: props.branch?.email ?? '',
    manager_id: props.branch?.manager_id ?? null,
    operating_hours: cloneJson(
        props.branch?.operating_hours ?? props.defaultHours,
    ),
    receipt_footer: props.branch?.receipt_footer ?? '',
});

function submit(): void {
    if (props.branch) {
        form.put(update.url(props.branch.id), { preserveScroll: true });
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
            :description="
                canEditAll
                    ? 'Branch identity, contact details and opening hours.'
                    : 'You can update contact details, opening hours and the receipt footer of this branch.'
            "
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Branch details</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Branch code"
                    for="code"
                    :error="form.errors.code"
                    hint="2–10 letters or numbers. Used in document numbers, e.g. MNL."
                    required
                >
                    <Input
                        id="code"
                        v-model="form.code"
                        class="uppercase"
                        maxlength="10"
                        :disabled="!canEditAll"
                    />
                </FormField>
                <FormField
                    label="Branch name"
                    for="name"
                    :error="form.errors.name"
                    required
                >
                    <Input
                        id="name"
                        v-model="form.name"
                        :disabled="!canEditAll"
                    />
                </FormField>
                <FormField
                    label="Address"
                    for="address"
                    :error="form.errors.address"
                    class="sm:col-span-2"
                >
                    <Input id="address" v-model="form.address" />
                </FormField>
                <FormField
                    label="Contact number"
                    for="phone"
                    :error="form.errors.phone"
                >
                    <Input id="phone" v-model="form.phone" type="tel" />
                </FormField>
                <FormField label="Email" for="email" :error="form.errors.email">
                    <Input id="email" v-model="form.email" type="email" />
                </FormField>
                <FormField
                    label="Branch manager"
                    for="manager_id"
                    :error="form.errors.manager_id"
                    hint="Only active users with the Branch Manager role are listed. The manager is given access to this branch."
                    class="sm:col-span-2"
                >
                    <NativeSelect
                        id="manager_id"
                        v-model="form.manager_id"
                        placeholder="Not assigned"
                        :disabled="!canEditAll"
                        :options="
                            managers.map((m) => ({
                                value: m.id,
                                label: m.name,
                            }))
                        "
                    />
                </FormField>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Operating hours</CardTitle
                ></CardHeader
            >
            <CardContent>
                <OperatingHoursInput
                    v-model="form.operating_hours"
                    prefix="operating_hours"
                    :errors="form.errors"
                />
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Receipt</CardTitle></CardHeader
            >
            <CardContent>
                <FormField
                    label="Receipt footer for this branch"
                    for="receipt_footer"
                    :error="form.errors.receipt_footer"
                    hint="Leave empty to use the business-wide receipt footer."
                >
                    <textarea
                        id="receipt_footer"
                        v-model="form.receipt_footer"
                        rows="3"
                        maxlength="500"
                        class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    />
                </FormField>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                {{ branch ? 'Save changes' : 'Create branch' }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="index()">Cancel</Link>
            </Button>
        </div>
    </form>
</template>
