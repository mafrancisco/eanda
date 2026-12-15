<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { Search } from '@lucide/vue';
import EmptyState from '@/components/app/EmptyState.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import WarrantyCard from '@/components/repairs/WarrantyCard.vue';
import type { WarrantyResult } from '@/components/repairs/WarrantyCard.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { index } from '@/routes/warranties';

const props = defineProps<{
    query: string;
    searched: boolean;
    results: WarrantyResult[];
    branches: { value: number; label: string }[];
    currentBranchId: number | null;
    can: { manage: boolean };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Warranties', href: index() }] },
});

const form = useForm({ q: props.query });

function search(): void {
    form.get(index.url(), { preserveState: true, preserveScroll: true });
}
</script>

<template>
    <Head title="Warranty lookup" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Warranty lookup"
            description="Search by job number, IMEI, serial number or customer phone. Every lookup is recorded."
        />

        <form class="flex max-w-xl gap-2" @submit.prevent="search">
            <div class="relative flex-1">
                <Search
                    class="absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="form.q"
                    class="pl-9"
                    placeholder="Job number, IMEI, serial or phone"
                    aria-label="Search term"
                />
            </div>
            <Button type="submit" :disabled="form.processing">Look up</Button>
        </form>
        <p v-if="form.errors.q" class="text-sm text-destructive">
            {{ form.errors.q }}
        </p>

        <p
            v-if="query !== '' && !searched"
            class="text-sm text-muted-foreground"
        >
            Enter at least 3 characters.
        </p>

        <EmptyState
            v-if="searched && results.length === 0"
            title="No warranty found"
            description="Nothing matches this search in your branches. The device may not have had a repair here, or the repair had no warranty."
        />

        <div class="flex max-w-3xl flex-col gap-4">
            <WarrantyCard
                v-for="warranty in results"
                :key="warranty.id"
                :warranty="warranty"
                :branches="branches"
                :current-branch-id="currentBranchId"
                :can-manage="can.manage"
            />
        </div>
    </div>
</template>
