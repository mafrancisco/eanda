<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { Building2, UserCheck, UserX } from '@lucide/vue';
import { computed } from 'vue';
import EmptyState from '@/components/app/EmptyState.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { usePermissions } from '@/composables/usePermissions';
import { formatDateTime } from '@/lib/format';
import { dashboard } from '@/routes';
import { index as branchesIndex } from '@/routes/admin/branches';
import type { BranchOption } from '@/types';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Dashboard', href: dashboard() }] },
});

const props = defineProps<{
    role: string | null;
    currentBranch: BranchOption | null;
    stats: {
        active_branches: number;
        active_staff: number;
        inactive_staff: number;
    } | null;
    branches: (BranchOption & {
        manager: string | null;
        active_staff_count: number;
    })[];
    lastLoginAt: string | null;
}>();

const page = usePage();
const { can } = usePermissions();
const firstName = computed(() => page.props.auth.user.name.split(' ')[0] ?? '');
const scope = computed(() => props.currentBranch?.name ?? 'All branches');
</script>

<template>
    <Head title="Dashboard" />

    <div class="flex flex-1 flex-col gap-6 p-4 md:p-6">
        <PageHeader
            :title="`Welcome, ${firstName}`"
            :description="`${role ?? 'No role'} · ${scope} · Signed in ${formatDateTime(lastLoginAt)}`"
        />

        <div v-if="stats" class="grid gap-4 sm:grid-cols-3">
            <Card>
                <CardHeader
                    class="flex flex-row items-center justify-between pb-2"
                >
                    <CardTitle class="text-sm font-medium text-muted-foreground"
                        >Active branches</CardTitle
                    >
                    <Building2 class="size-4 text-muted-foreground" />
                </CardHeader>
                <CardContent class="text-3xl font-semibold">{{
                    stats.active_branches
                }}</CardContent>
            </Card>
            <Card>
                <CardHeader
                    class="flex flex-row items-center justify-between pb-2"
                >
                    <CardTitle class="text-sm font-medium text-muted-foreground"
                        >Active staff ({{ scope }})</CardTitle
                    >
                    <UserCheck class="size-4 text-muted-foreground" />
                </CardHeader>
                <CardContent class="text-3xl font-semibold">{{
                    stats.active_staff
                }}</CardContent>
            </Card>
            <Card>
                <CardHeader
                    class="flex flex-row items-center justify-between pb-2"
                >
                    <CardTitle class="text-sm font-medium text-muted-foreground"
                        >Inactive accounts</CardTitle
                    >
                    <UserX class="size-4 text-muted-foreground" />
                </CardHeader>
                <CardContent class="text-3xl font-semibold">{{
                    stats.inactive_staff
                }}</CardContent>
            </Card>
        </div>

        <Card>
            <CardHeader class="flex flex-row items-center justify-between">
                <CardTitle class="text-base">Your branches</CardTitle>
                <Link
                    v-if="can('branches.view')"
                    :href="branchesIndex()"
                    class="text-sm text-primary hover:underline"
                    >Manage branches</Link
                >
            </CardHeader>
            <CardContent class="p-0">
                <ul v-if="branches.length" class="divide-y">
                    <li
                        v-for="branch in branches"
                        :key="branch.id"
                        class="flex items-center justify-between gap-4 px-6 py-3"
                    >
                        <div>
                            <p class="font-medium">
                                {{ branch.name }}
                                <span
                                    class="ml-1 text-xs text-muted-foreground"
                                    >{{ branch.code }}</span
                                >
                            </p>
                            <p class="text-sm text-muted-foreground">
                                Manager: {{ branch.manager ?? 'Not assigned' }}
                            </p>
                        </div>
                        <span class="text-sm text-muted-foreground"
                            >{{ branch.active_staff_count }} active staff</span
                        >
                    </li>
                </ul>
                <EmptyState
                    v-else
                    title="No active branches"
                    description="You are not assigned to an active branch."
                />
            </CardContent>
        </Card>
    </div>
</template>
