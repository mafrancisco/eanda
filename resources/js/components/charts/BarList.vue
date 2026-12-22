<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
    defineProps<{
        items: { label: string; value: number; hint?: string }[];
        format?: (v: number) => string;
        color?: string;
        empty?: string;
    }>(),
    {
        format: (v: number) => v.toLocaleString(),
        color: 'var(--color-chart-1)',
        empty: 'Nothing to show for this range.',
    },
);

const max = computed(() => Math.max(1, ...props.items.map((i) => i.value)));
</script>

<template>
    <p
        v-if="!items.length"
        class="py-6 text-center text-sm text-muted-foreground"
    >
        {{ empty }}
    </p>
    <ul v-else class="flex flex-col gap-2.5">
        <li v-for="item in items" :key="item.label" class="text-sm">
            <div class="mb-1 flex items-baseline justify-between gap-3">
                <span class="truncate">{{ item.label }}</span>
                <span class="shrink-0 font-medium tabular-nums"
                    >{{ format(item.value)
                    }}<span
                        v-if="item.hint"
                        class="ml-1 text-xs font-normal text-muted-foreground"
                        >{{ item.hint }}</span
                    ></span
                >
            </div>
            <div class="h-2 overflow-hidden rounded-full bg-muted">
                <div
                    class="h-full rounded-full transition-[width] duration-500"
                    :style="{
                        width: `${Math.max(2, (item.value / max) * 100)}%`,
                        background: color,
                    }"
                />
            </div>
        </li>
    </ul>
</template>
