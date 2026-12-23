<script setup lang="ts">
import { RotateCcw } from '@lucide/vue';
import NativeSelect from '@/components/app/NativeSelect.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useFilters } from '@/composables/useFilters';

type Option = { value: string | number; label: string };

const props = defineProps<{
    url: string;
    /** Which filters to show, from: dates, branch, type, method, staff, status. */
    use: string[];
    applied: Record<string, string | undefined>;
    options: {
        branches: Option[];
        types?: Option[];
        methods?: Option[];
        staff?: Option[];
        statuses?: Option[];
    };
}>();

const { filters } = useFilters(props.url, {
    from: props.applied.from ?? null,
    to: props.applied.to ?? null,
    branch: props.applied.branch ?? null,
    type: props.applied.type ?? null,
    method: props.applied.method ?? null,
    staff: props.applied.staff ?? null,
    status: props.applied.status ?? null,
});

function clear(): void {
    filters.branch = null;
    filters.type = null;
    filters.method = null;
    filters.staff = null;
    filters.status = null;
}

const has = (key: string): boolean => props.use.includes(key);
</script>

<template>
    <div
        class="grid grid-cols-2 gap-2 rounded-xl border bg-card p-3 lg:flex lg:flex-row lg:flex-wrap lg:items-center"
    >
        <template v-if="has('dates')">
            <label
                class="col-span-2 flex min-w-0 items-center gap-2 text-sm sm:col-span-1"
            >
                <span class="text-muted-foreground">From</span>
                <Input
                    v-model="filters.from"
                    type="date"
                    class="w-full min-w-0 lg:w-40"
                    aria-label="From date"
                />
            </label>
            <label
                class="col-span-2 flex min-w-0 items-center gap-2 text-sm sm:col-span-1"
            >
                <span class="text-muted-foreground">to</span>
                <Input
                    v-model="filters.to"
                    type="date"
                    class="w-full min-w-0 lg:w-40"
                    aria-label="To date"
                />
            </label>
        </template>
        <NativeSelect
            v-if="has('branch') && options.branches.length > 1"
            v-model="filters.branch"
            class="lg:w-48"
            placeholder="All my branches"
            :options="options.branches"
            aria-label="Branch"
        />
        <NativeSelect
            v-if="has('type') && options.types?.length"
            v-model="filters.type"
            class="lg:w-44"
            placeholder="Any type"
            :options="options.types"
            aria-label="Transaction type"
        />
        <NativeSelect
            v-if="has('method') && options.methods?.length"
            v-model="filters.method"
            class="lg:w-44"
            placeholder="Any method"
            :options="options.methods"
            aria-label="Payment method"
        />
        <NativeSelect
            v-if="has('staff') && options.staff?.length"
            v-model="filters.staff"
            class="lg:w-48"
            placeholder="Any staff"
            :options="options.staff"
            aria-label="Staff"
        />
        <NativeSelect
            v-if="has('status') && options.statuses?.length"
            v-model="filters.status"
            class="lg:w-52"
            placeholder="Any status"
            :options="options.statuses"
            aria-label="Repair status"
        />
        <Button
            variant="ghost"
            size="sm"
            class="col-span-2 lg:ml-auto"
            @click="clear"
            ><RotateCcw /> Clear filters</Button
        >
    </div>
</template>
