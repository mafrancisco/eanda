<script setup lang="ts">
import { computed } from 'vue';

const props = defineProps<{
    items: { label: string; value: number; color: string }[];
}>();

/** The repair status colors, as solid fills. */
const fill: Record<string, string> = {
    slate: '#64748b',
    blue: '#3b82f6',
    amber: '#f59e0b',
    indigo: '#6366f1',
    orange: '#f97316',
    violet: '#8b5cf6',
    emerald: '#10b981',
    green: '#22c55e',
    red: '#ef4444',
};
const total = computed(() => props.items.reduce((s, i) => s + i.value, 0));
</script>

<template>
    <p v-if="!total" class="py-6 text-center text-sm text-muted-foreground">
        No jobs received in this range.
    </p>
    <div v-else class="flex flex-col gap-4">
        <div class="flex h-3 overflow-hidden rounded-full bg-muted">
            <div
                v-for="i in items"
                :key="i.label"
                :style="{
                    width: `${(i.value / total) * 100}%`,
                    background: fill[i.color] ?? '#94a3b8',
                }"
                :title="`${i.label}: ${i.value}`"
            />
        </div>
        <ul class="grid gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
            <li
                v-for="i in items"
                :key="i.label"
                class="flex items-center justify-between gap-3"
            >
                <span class="flex items-center gap-2"
                    ><span
                        class="size-2.5 rounded-full"
                        :style="{ background: fill[i.color] ?? '#94a3b8' }"
                    />
                    {{ i.label }}</span
                >
                <span class="font-medium tabular-nums"
                    >{{ i.value }}
                    <span class="text-xs font-normal text-muted-foreground"
                        >{{ Math.round((i.value / total) * 100) }}%</span
                    ></span
                >
            </li>
        </ul>
    </div>
</template>
