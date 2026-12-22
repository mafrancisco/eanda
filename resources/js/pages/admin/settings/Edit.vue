<script setup lang="ts">
import { cloneJson } from '@/lib/utils';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import OperatingHoursInput from '@/components/app/OperatingHoursInput.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { edit, update } from '@/routes/admin/settings';
import type { OperatingHours } from '@/types';

type Group = 'business' | 'receipt' | 'sales' | 'purchasing' | 'operations';

const props = defineProps<{
    group: Group;
    values: Record<string, any>;
    timezones: string[];
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Settings', href: edit('business') }],
    },
});

const tabs: { key: Group; label: string; description: string }[] = [
    {
        key: 'business',
        label: 'Business profile',
        description:
            'Name, logo, contact and registration details shown on documents.',
    },
    {
        key: 'receipt',
        label: 'Receipts',
        description:
            'Header, footer, terms and paper size for printed receipts.',
    },
    {
        key: 'sales',
        label: 'Tax & discounts',
        description: 'Default tax and the discount limit for cashiers.',
    },
    {
        key: 'purchasing',
        label: 'Purchasing',
        description: 'When purchase orders need a manager to approve them.',
    },
    {
        key: 'operations',
        label: 'Hours & warranty',
        description:
            'Default opening hours for new branches and the default repair warranty.',
    },
];
const active = computed(() => tabs.find((t) => t.key === props.group)!);

const v = props.values;
const form = useForm<Record<string, any>>(
    props.group === 'business'
        ? {
              name: v.name ?? '',
              legal_name: v.legal_name ?? '',
              address: v.address ?? '',
              phone: v.phone ?? '',
              email: v.email ?? '',
              website: v.website ?? '',
              currency: v.currency ?? 'PHP',
              timezone: v.timezone ?? 'Asia/Manila',
              registration_info: { ...v.registration_info },
              logo: null as File | null,
              remove_logo: false,
              icon: null as File | null,
              remove_icon: false,
          }
        : props.group === 'operations'
          ? {
                operating_hours: cloneJson(v.operating_hours) as OperatingHours,
                default_warranty_days: v.default_warranty_days,
                warranty_reminder_days: v.warranty_reminder_days ?? 7,
                warranty_coverage: v.warranty_coverage ?? '',
                warranty_conditions: v.warranty_conditions ?? '',
            }
          : { ...v },
);

const logoPreview = ref<string | null>(v.logo_url ?? null);
const iconPreview = ref<string | null>(v.icon_url ?? null);

function pickLogo(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    form.logo = file;
    form.remove_logo = false;
    logoPreview.value = file ? URL.createObjectURL(file) : (v.logo_url ?? null);
}

function removeLogo(): void {
    form.logo = null;
    form.remove_logo = true;
    logoPreview.value = null;
}

function pickIcon(event: Event): void {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    form.icon = file;
    form.remove_icon = false;
    iconPreview.value = file ? URL.createObjectURL(file) : (v.icon_url ?? null);
}

function removeIcon(): void {
    form.icon = null;
    form.remove_icon = true;
    iconPreview.value = null;
}

const textarea =
    'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50';

function submit(): void {
    form.post(update.url(props.group), {
        preserveScroll: true,
        forceFormData: props.group === 'business',
        onSuccess: () => {
            form.logo = null;
            form.icon = null;
        },
    });
}
</script>

<template>
    <Head :title="`Settings · ${active.label}`" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Settings"
            description="Business-wide configuration. Changes apply to new documents; past documents keep the details they were issued with."
        />

        <div class="flex flex-col gap-6 lg:flex-row">
            <nav
                class="flex gap-1 overflow-x-auto lg:w-52 lg:flex-col"
                aria-label="Settings sections"
            >
                <Link
                    v-for="tab in tabs"
                    :key="tab.key"
                    :href="edit(tab.key)"
                    class="rounded-md px-3 py-2 text-sm whitespace-nowrap hover:bg-accent"
                    :class="{ 'bg-muted font-medium': tab.key === group }"
                    >{{ tab.label }}</Link
                >
            </nav>

            <form
                class="flex max-w-3xl flex-1 flex-col gap-6"
                @submit.prevent="submit"
            >
                <Card>
                    <CardHeader>
                        <CardTitle class="text-base">{{
                            active.label
                        }}</CardTitle>
                        <p class="text-sm text-muted-foreground">
                            {{ active.description }}
                        </p>
                    </CardHeader>

                    <CardContent
                        v-if="group === 'business'"
                        class="grid gap-4 sm:grid-cols-2"
                    >
                        <div class="flex items-center gap-4 sm:col-span-2">
                            <div
                                class="flex size-20 items-center justify-center overflow-hidden rounded-lg border bg-white"
                            >
                                <img
                                    v-if="logoPreview"
                                    :src="logoPreview"
                                    alt="Logo preview"
                                    class="size-full object-contain"
                                />
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                    >No logo</span
                                >
                            </div>
                            <div class="grid gap-2">
                                <Input
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    aria-label="Business logo"
                                    @change="pickLogo"
                                />
                                <p class="text-xs text-muted-foreground">
                                    PNG, JPG or WebP, up to 2 MB. Shown on
                                    receipts and reports.
                                </p>
                                <Button
                                    v-if="logoPreview"
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="w-fit"
                                    @click="removeLogo"
                                    >Remove logo</Button
                                >
                                <p
                                    v-if="form.errors.logo"
                                    class="text-sm text-destructive"
                                >
                                    {{ form.errors.logo }}
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center gap-4 sm:col-span-2">
                            <div
                                class="flex size-20 items-center justify-center overflow-hidden rounded-2xl border bg-white"
                            >
                                <img
                                    v-if="iconPreview"
                                    :src="iconPreview"
                                    alt="Icon preview"
                                    class="size-full object-contain"
                                />
                                <span
                                    v-else
                                    class="px-1 text-center text-xs text-muted-foreground"
                                    >Uses the logo</span
                                >
                            </div>
                            <div class="grid gap-2">
                                <Input
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp"
                                    aria-label="Icon"
                                    @change="pickIcon"
                                />
                                <p class="text-xs text-muted-foreground">
                                    Optional. A square picture, at least 128 px,
                                    for the browser tab and phone home screens.
                                    Without one, the logo is used.
                                </p>
                                <Button
                                    v-if="iconPreview"
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    class="w-fit"
                                    @click="removeIcon"
                                    >Remove icon</Button
                                >
                                <p
                                    v-if="form.errors.icon"
                                    class="text-sm text-destructive"
                                >
                                    {{ form.errors.icon }}
                                </p>
                            </div>
                        </div>
                        <FormField
                            label="Business / store name"
                            for="name"
                            :error="form.errors.name"
                            required
                        >
                            <Input id="name" v-model="form.name" />
                        </FormField>
                        <FormField
                            label="Registered business name"
                            for="legal_name"
                            :error="form.errors.legal_name"
                        >
                            <Input id="legal_name" v-model="form.legal_name" />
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
                        <FormField
                            label="Email"
                            for="email"
                            :error="form.errors.email"
                        >
                            <Input
                                id="email"
                                v-model="form.email"
                                type="email"
                            />
                        </FormField>
                        <FormField
                            label="Website"
                            for="website"
                            :error="form.errors.website"
                        >
                            <Input
                                id="website"
                                v-model="form.website"
                                type="url"
                                placeholder="https://"
                            />
                        </FormField>
                        <FormField
                            label="TIN"
                            for="tin"
                            :error="form.errors['registration_info.tin']"
                        >
                            <Input
                                id="tin"
                                v-model="form.registration_info.tin"
                            />
                        </FormField>
                        <FormField
                            label="Business permit no."
                            for="permit"
                            :error="
                                form.errors['registration_info.business_permit']
                            "
                        >
                            <Input
                                id="permit"
                                v-model="form.registration_info.business_permit"
                            />
                        </FormField>
                        <FormField
                            label="DTI / SEC registration"
                            for="dti"
                            :error="form.errors['registration_info.dti_sec']"
                        >
                            <Input
                                id="dti"
                                v-model="form.registration_info.dti_sec"
                            />
                        </FormField>
                        <FormField
                            label="Currency"
                            for="currency"
                            :error="form.errors.currency"
                            hint="ISO code, e.g. PHP."
                            required
                        >
                            <Input
                                id="currency"
                                v-model="form.currency"
                                maxlength="3"
                                class="uppercase"
                            />
                        </FormField>
                        <FormField
                            label="Time zone"
                            for="timezone"
                            :error="form.errors.timezone"
                            required
                        >
                            <NativeSelect
                                id="timezone"
                                v-model="form.timezone"
                                :options="
                                    timezones.map((t) => ({
                                        value: t,
                                        label: t,
                                    }))
                                "
                            />
                        </FormField>
                    </CardContent>

                    <CardContent
                        v-else-if="group === 'receipt'"
                        class="grid gap-4"
                    >
                        <FormField
                            label="Header text"
                            for="header"
                            :error="form.errors.header"
                            hint="Printed under the business name."
                        >
                            <textarea
                                id="header"
                                v-model="form.header"
                                rows="2"
                                maxlength="500"
                                :class="textarea"
                            />
                        </FormField>
                        <FormField
                            label="Footer text"
                            for="footer"
                            :error="form.errors.footer"
                            hint="Branches can override this in branch settings."
                        >
                            <textarea
                                id="footer"
                                v-model="form.footer"
                                rows="2"
                                maxlength="500"
                                :class="textarea"
                            />
                        </FormField>
                        <FormField
                            label="Terms and conditions"
                            for="terms"
                            :error="form.errors.terms"
                        >
                            <textarea
                                id="terms"
                                v-model="form.terms"
                                rows="4"
                                maxlength="2000"
                                :class="textarea"
                            />
                        </FormField>
                        <FormField
                            label="Paper size"
                            for="paper_size"
                            :error="form.errors.paper_size"
                        >
                            <NativeSelect
                                id="paper_size"
                                v-model="form.paper_size"
                                :options="[
                                    { value: '58mm', label: '58 mm thermal' },
                                    { value: '80mm', label: '80 mm thermal' },
                                    { value: 'a4', label: 'A4 / Letter' },
                                ]"
                            />
                        </FormField>
                        <label class="flex items-center gap-3 text-sm">
                            <input
                                v-model="form.show_logo"
                                type="checkbox"
                                class="size-4 accent-primary"
                            />
                            Print the logo
                        </label>
                        <label class="flex items-center gap-3 text-sm">
                            <input
                                v-model="form.show_registration"
                                type="checkbox"
                                class="size-4 accent-primary"
                            />
                            Print TIN and registration numbers
                        </label>
                    </CardContent>

                    <CardContent
                        v-else-if="group === 'sales'"
                        class="grid gap-4 sm:grid-cols-2"
                    >
                        <FormField
                            label="Tax label"
                            for="tax_label"
                            :error="form.errors.tax_label"
                            required
                        >
                            <Input
                                id="tax_label"
                                v-model="form.tax_label"
                                maxlength="20"
                            />
                        </FormField>
                        <FormField
                            label="Tax rate (%)"
                            for="tax_rate"
                            :error="form.errors.tax_rate"
                            hint="Use 0 if the business is not VAT-registered."
                            required
                        >
                            <Input
                                id="tax_rate"
                                v-model="form.tax_rate"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                            />
                        </FormField>
                        <label
                            class="flex items-center gap-3 text-sm sm:col-span-2"
                        >
                            <input
                                v-model="form.prices_tax_inclusive"
                                type="checkbox"
                                class="size-4 accent-primary"
                            />
                            Selling prices already include tax
                        </label>
                        <FormField
                            label="Cashier discount limit (%)"
                            for="cashier_max_discount_percent"
                            :error="form.errors.cashier_max_discount_percent"
                            hint="Larger discounts need a manager's approval at the point of sale."
                            required
                        >
                            <Input
                                id="cashier_max_discount_percent"
                                v-model="form.cashier_max_discount_percent"
                                type="number"
                                min="0"
                                max="100"
                                step="0.01"
                            />
                        </FormField>
                        <label
                            class="flex items-center gap-3 text-sm sm:col-span-2"
                        >
                            <input
                                v-model="form.allow_walk_in_partial_payment"
                                type="checkbox"
                                class="size-4 accent-primary"
                            />
                            Allow partial payment for walk-in sales without a
                            customer record
                        </label>
                        <FormField
                            label="Cash drawer tolerance"
                            for="drawer_variance_tolerance"
                            :error="form.errors.drawer_variance_tolerance"
                            hint="A drawer count off by more than this needs a note before it can be closed."
                            required
                        >
                            <Input
                                id="drawer_variance_tolerance"
                                v-model="form.drawer_variance_tolerance"
                                type="number"
                                min="0"
                                step="0.01"
                            />
                        </FormField>
                        <FormField
                            label="Cashier expense limit"
                            for="cashier_expense_limit"
                            :error="form.errors.cashier_expense_limit"
                            hint="Larger expenses need someone who can approve expenses."
                            required
                        >
                            <Input
                                id="cashier_expense_limit"
                                v-model="form.cashier_expense_limit"
                                type="number"
                                min="0"
                                step="0.01"
                            />
                        </FormField>
                        <FormField
                            label="Remind about drawers after (hours)"
                            for="drawer_unreconciled_hours"
                            :error="form.errors.drawer_unreconciled_hours"
                            hint="Managers are told when a closed drawer has waited this long to be reconciled."
                            required
                        >
                            <Input
                                id="drawer_unreconciled_hours"
                                v-model="form.drawer_unreconciled_hours"
                                type="number"
                                min="1"
                                step="1"
                            />
                        </FormField>
                        <FormField
                            label="Active customer window (days)"
                            for="active_customer_days"
                            :error="form.errors.active_customer_days"
                            hint="The dashboard counts a customer as active when they had a transaction in this many days."
                            required
                        >
                            <Input
                                id="active_customer_days"
                                v-model="form.active_customer_days"
                                type="number"
                                min="1"
                                step="1"
                            />
                        </FormField>
                    </CardContent>

                    <CardContent
                        v-else-if="group === 'purchasing'"
                        class="grid max-w-md gap-4"
                    >
                        <FormField
                            label="Approval needed above"
                            for="approval_threshold"
                            :error="form.errors.approval_threshold"
                            hint="Purchase orders with a total above this need a manager or the owner to approve them before they are ordered. Use 0 to approve every order."
                            required
                        >
                            <Input
                                id="approval_threshold"
                                v-model="form.approval_threshold"
                                type="number"
                                min="0"
                                step="0.01"
                            />
                        </FormField>
                    </CardContent>

                    <CardContent v-else class="grid gap-4">
                        <FormField
                            label="Default repair warranty (days)"
                            for="default_warranty_days"
                            :error="form.errors.default_warranty_days"
                            hint="Used when a service has no warranty period of its own."
                            required
                        >
                            <Input
                                id="default_warranty_days"
                                v-model="form.default_warranty_days"
                                type="number"
                                min="0"
                                max="3650"
                                class="w-40"
                            />
                        </FormField>
                        <FormField
                            label="Warranty reminder (days before it ends)"
                            for="warranty_reminder_days"
                            :error="form.errors.warranty_reminder_days"
                            hint="Everyone in the branch gets one reminder per warranty. Use 0 to turn it off."
                            required
                        >
                            <Input
                                id="warranty_reminder_days"
                                v-model="form.warranty_reminder_days"
                                type="number"
                                min="0"
                                max="365"
                                class="w-40"
                            />
                        </FormField>
                        <FormField
                            label="Warranty coverage text"
                            for="warranty_coverage"
                            :error="form.errors.warranty_coverage"
                            hint="Printed on every new repair warranty."
                        >
                            <textarea
                                id="warranty_coverage"
                                v-model="form.warranty_coverage"
                                rows="2"
                                maxlength="1000"
                                class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </FormField>
                        <FormField
                            label="Warranty conditions text"
                            for="warranty_conditions"
                            :error="form.errors.warranty_conditions"
                            hint="For example what voids the warranty."
                        >
                            <textarea
                                id="warranty_conditions"
                                v-model="form.warranty_conditions"
                                rows="3"
                                maxlength="1000"
                                class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                            />
                        </FormField>
                        <div class="grid gap-2">
                            <p class="text-sm font-medium">
                                Business operating hours
                            </p>
                            <p class="text-xs text-muted-foreground">
                                New branches start with these hours.
                            </p>
                            <OperatingHoursInput
                                v-model="form.operating_hours"
                                prefix="operating_hours"
                                :errors="form.errors"
                            />
                        </div>
                    </CardContent>
                </Card>

                <div>
                    <Button type="submit" :disabled="form.processing">
                        <Spinner v-if="form.processing" />
                        Save settings
                    </Button>
                </div>
            </form>
        </div>
    </div>
</template>
