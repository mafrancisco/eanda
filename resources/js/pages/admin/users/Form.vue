<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import FormField from '@/components/app/FormField.vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, store, update } from '@/routes/admin/users';
import type { BranchOption } from '@/types';

type EditableUser = {
    id: number;
    name: string;
    username: string;
    email: string | null;
    phone: string | null;
    role: string | null;
    branch_ids: number[];
    primary_branch_id: number | null;
    is_active: boolean;
    is_self: boolean;
};

const props = defineProps<{
    user: EditableUser | null;
    roles: string[];
    branches: BranchOption[];
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Users & Staff', href: index() }] },
});

const title = props.user ? `Edit ${props.user.name}` : 'Add employee';

const form = useForm({
    name: props.user?.name ?? '',
    username: props.user?.username ?? '',
    email: props.user?.email ?? '',
    phone: props.user?.phone ?? '',
    role: props.user?.role ?? null,
    branch_ids: [...(props.user?.branch_ids ?? [])] as number[],
    primary_branch_id: props.user?.primary_branch_id ?? null,
});

const selectedBranches = computed(() =>
    props.branches.filter((b) => form.branch_ids.includes(b.id)),
);

// Keep the primary branch valid while assignments change.
watch(
    () => [...form.branch_ids],
    (ids) => {
        if (!form.primary_branch_id || !ids.includes(form.primary_branch_id)) {
            form.primary_branch_id = ids[0] ?? null;
        }
    },
);

function toggleBranch(id: number, checked: boolean): void {
    form.branch_ids = checked
        ? [...form.branch_ids, id]
        : form.branch_ids.filter((b) => b !== id);
}

function submit(): void {
    if (props.user) {
        form.put(update.url(props.user.id), { preserveScroll: true });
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
                user
                    ? 'Changes to role and branches take effect on the employee’s next page load.'
                    : 'A temporary password is generated after saving. The employee sets their own password at first sign-in.'
            "
        />

        <Card>
            <CardHeader
                ><CardTitle class="text-base">Account</CardTitle></CardHeader
            >
            <CardContent class="grid gap-4 sm:grid-cols-2">
                <FormField
                    label="Full name"
                    for="name"
                    :error="form.errors.name"
                    required
                >
                    <Input id="name" v-model="form.name" autocomplete="off" />
                </FormField>
                <FormField
                    label="Username"
                    for="username"
                    :error="form.errors.username"
                    hint="Lowercase letters, numbers, dots, dashes or underscores."
                    required
                >
                    <Input
                        id="username"
                        v-model="form.username"
                        autocomplete="off"
                        autocapitalize="none"
                    />
                </FormField>
                <FormField
                    label="Email (optional)"
                    for="email"
                    :error="form.errors.email"
                >
                    <Input id="email" v-model="form.email" type="email" />
                </FormField>
                <FormField
                    label="Mobile number (optional)"
                    for="phone"
                    :error="form.errors.phone"
                >
                    <Input id="phone" v-model="form.phone" type="tel" />
                </FormField>
            </CardContent>
        </Card>

        <Card>
            <CardHeader
                ><CardTitle class="text-base"
                    >Role and branches</CardTitle
                ></CardHeader
            >
            <CardContent class="grid gap-4">
                <FormField
                    label="Role"
                    for="role"
                    :error="form.errors.role"
                    :hint="
                        user?.is_self
                            ? 'You cannot change your own role.'
                            : undefined
                    "
                    required
                >
                    <NativeSelect
                        id="role"
                        v-model="form.role"
                        placeholder="Select a role"
                        :disabled="user?.is_self"
                        :options="
                            (user?.is_self && user.role
                                ? [user.role]
                                : roles
                            ).map((r) => ({ value: r, label: r }))
                        "
                    />
                </FormField>

                <div class="grid gap-2">
                    <p class="text-sm font-medium">
                        Assigned branches
                        <span class="text-destructive">*</span>
                    </p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label
                            v-for="branch in branches"
                            :key="branch.id"
                            class="flex items-center gap-3 rounded-lg border px-3 py-2 text-sm"
                        >
                            <input
                                type="checkbox"
                                class="size-4 accent-primary"
                                :checked="form.branch_ids.includes(branch.id)"
                                @change="
                                    toggleBranch(
                                        branch.id,
                                        ($event.target as HTMLInputElement)
                                            .checked,
                                    )
                                "
                            />
                            <span class="flex-1">{{ branch.name }}</span>
                            <span class="text-xs text-muted-foreground">{{
                                branch.code
                            }}</span>
                        </label>
                    </div>
                    <InputError
                        :message="
                            form.errors.branch_ids ??
                            Object.entries(form.errors).find(([k]) =>
                                k.startsWith('branch_ids.'),
                            )?.[1]
                        "
                    />
                </div>

                <FormField
                    label="Primary branch"
                    for="primary_branch_id"
                    :error="form.errors.primary_branch_id"
                    hint="The branch selected when the employee signs in."
                    required
                >
                    <NativeSelect
                        id="primary_branch_id"
                        v-model="form.primary_branch_id"
                        placeholder="Select assigned branches first"
                        :options="
                            selectedBranches.map((b) => ({
                                value: b.id,
                                label: b.name,
                            }))
                        "
                    />
                </FormField>
            </CardContent>
        </Card>

        <div class="flex gap-2">
            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                {{ user ? 'Save changes' : 'Create account' }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="index()">Cancel</Link>
            </Button>
        </div>
    </form>
</template>
