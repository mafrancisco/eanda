<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { edit, update } from '@/routes/notification-preferences';

const props = defineProps<{
    types: { value: string; label: string }[];
    branches: { value: string; label: string }[];
    matrix: Record<string, Record<string, boolean>>;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Notification settings', href: edit() }],
    },
});

const form = useForm({
    matrix: JSON.parse(JSON.stringify(props.matrix)) as Record<
        string,
        Record<string, boolean>
    >,
});

function submit(): void {
    form.transform((data) => ({
        preferences: Object.entries(data.matrix).flatMap(([type, scopes]) =>
            Object.entries(scopes).map(([scope, enabled]) => ({
                type,
                branch_id: scope === 'all' ? null : Number(scope),
                enabled,
            })),
        ),
    })).put(update.url(), { preserveScroll: true });
}
</script>

<template>
    <Head title="Notification settings" />

    <h1 class="sr-only">Notification settings</h1>

    <div class="space-y-6">
        <Heading
            variant="small"
            title="In-app notifications"
            description="Choose what appears in your notification bell. A branch setting overrides the all-branches setting. Email and SMS are not available yet."
        />

        <form class="space-y-4" @submit.prevent="submit">
            <div class="overflow-x-auto rounded-xl border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3 font-medium">Tell me when</th>
                            <th class="px-4 py-3 text-center font-medium">
                                All branches
                            </th>
                            <th
                                v-for="branch in branches"
                                :key="branch.value"
                                class="px-4 py-3 text-center font-medium"
                            >
                                {{ branch.label }}
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="type in types" :key="type.value">
                            <td class="px-4 py-3">{{ type.label }}</td>
                            <td class="px-4 py-3 text-center">
                                <input
                                    v-model="form.matrix[type.value].all"
                                    type="checkbox"
                                    class="size-4"
                                    :aria-label="`${type.label}, all branches`"
                                />
                            </td>
                            <td
                                v-for="branch in branches"
                                :key="branch.value"
                                class="px-4 py-3 text-center"
                            >
                                <input
                                    v-model="
                                        form.matrix[type.value][branch.value]
                                    "
                                    type="checkbox"
                                    class="size-4"
                                    :aria-label="`${type.label}, ${branch.label}`"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Button type="submit" :disabled="form.processing">
                <Spinner v-if="form.processing" />
                Save
            </Button>
        </form>
    </div>
</template>
