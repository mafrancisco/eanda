<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import FormField from '@/components/app/FormField.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { index, store, update } from '@/routes/admin/roles';

type EditableRole = {
    id: number;
    name: string;
    permissions: string[];
    is_system: boolean;
    is_locked: boolean;
};

const props = defineProps<{
    role: EditableRole | null;
    catalog: Record<string, Record<string, string>>;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Roles & Permissions', href: index() }] },
});

const title = props.role ? `Edit ${props.role.name}` : 'Add role';

const form = useForm({
    name: props.role?.name ?? '',
    permissions: [...(props.role?.permissions ?? [])] as string[],
});

function toggle(permission: string, checked: boolean): void {
    form.permissions = checked
        ? [...form.permissions, permission]
        : form.permissions.filter((p) => p !== permission);
}

function submit(): void {
    if (props.role) {
        form.put(update.url(props.role.id), { preserveScroll: true });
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
                role?.is_locked
                    ? 'The Super Administrator role always has every permission.'
                    : 'Permissions apply within the branches assigned to each employee.'
            "
        />

        <Card>
            <CardContent class="pt-6">
                <FormField
                    label="Role name"
                    for="name"
                    :error="form.errors.name"
                    required
                >
                    <Input
                        id="name"
                        v-model="form.name"
                        :disabled="role?.is_system"
                    />
                </FormField>
            </CardContent>
        </Card>

        <Card v-for="(permissions, group) in catalog" :key="group">
            <CardHeader
                ><CardTitle class="text-base">{{
                    group
                }}</CardTitle></CardHeader
            >
            <CardContent class="grid gap-2">
                <label
                    v-for="(label, permission) in permissions"
                    :key="permission"
                    class="flex items-start gap-3 rounded-lg border px-3 py-2 text-sm"
                >
                    <input
                        type="checkbox"
                        class="mt-0.5 size-4 accent-primary"
                        :disabled="role?.is_locked"
                        :checked="form.permissions.includes(String(permission))"
                        @change="
                            toggle(
                                String(permission),
                                ($event.target as HTMLInputElement).checked,
                            )
                        "
                    />
                    <span>
                        <span class="block">{{ label }}</span>
                        <code class="text-xs text-muted-foreground">{{
                            permission
                        }}</code>
                    </span>
                </label>
            </CardContent>
        </Card>
        <InputError :message="form.errors.permissions" />

        <div class="flex gap-2">
            <Button
                v-if="!role?.is_locked"
                type="submit"
                :disabled="form.processing"
            >
                <Spinner v-if="form.processing" />
                {{ role ? 'Save role' : 'Create role' }}
            </Button>
            <Button variant="outline" as-child>
                <Link :href="index()">{{
                    role?.is_locked ? 'Back' : 'Cancel'
                }}</Link>
            </Button>
        </div>
    </form>
</template>
