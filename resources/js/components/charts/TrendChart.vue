<script setup lang="ts">
import { computed, ref } from 'vue';

type Series = { name: string; color: string; values: number[] };

const props = withDefaults(
    defineProps<{
        labels: string[];
        series: Series[];
        height?: number;
        /** Formats a value for the axis and the tooltip. */
        format?: (v: number) => string;
        /** Show every nth label on the x axis. Picked from the width when not given. */
        labelEvery?: number;
    }>(),
    {
        height: 220,
        format: (v: number) => v.toLocaleString(),
        labelEvery: undefined,
    },
);

const width = 720;
const pad = { top: 12, right: 12, bottom: 26, left: 64 };
const hover = ref<number | null>(null);

const max = computed(() => {
    const top = Math.max(0, ...props.series.flatMap((s) => s.values));
    // With nothing to show, a round scale reads better than ticks rounded to 1.
    if (top <= 0) return 1000;
    // Round the top of the axis up to a friendly number.
    const step = 10 ** Math.floor(Math.log10(top));
    return Math.ceil(top / step) * step;
});
const innerW = width - pad.left - pad.right;
const innerH = computed(() => props.height - pad.top - pad.bottom);
const x = (i: number) =>
    pad.left +
    (props.labels.length <= 1
        ? innerW / 2
        : (i / (props.labels.length - 1)) * innerW);
const y = (v: number) =>
    pad.top + innerH.value - (v / max.value) * innerH.value;

const paths = computed(() =>
    props.series.map((s) => {
        const pts = s.values.map(
            (v, i) => `${x(i).toFixed(1)},${y(v).toFixed(1)}`,
        );
        const line = pts.length ? `M${pts.join(' L')}` : '';
        const area = pts.length
            ? `${line} L${x(s.values.length - 1).toFixed(1)},${y(0)} L${x(0).toFixed(1)},${y(0)} Z`
            : '';
        return { ...s, line, area };
    }),
);
const ticks = computed(() =>
    [0, 0.25, 0.5, 0.75, 1].map((t) => ({
        value: max.value * t,
        y: y(max.value * t),
    })),
);
const every = computed(
    () => props.labelEvery ?? Math.max(1, Math.ceil(props.labels.length / 8)),
);

function onMove(event: MouseEvent): void {
    const svg = event.currentTarget as SVGSVGElement;
    const rect = svg.getBoundingClientRect();
    const px = ((event.clientX - rect.left) / rect.width) * width;
    if (props.labels.length === 0) return;
    const i = Math.round(
        ((px - pad.left) / innerW) * (props.labels.length - 1),
    );
    hover.value = Math.min(props.labels.length - 1, Math.max(0, i));
}
</script>

<template>
    <div class="relative">
        <svg
            :viewBox="`0 0 ${width} ${height}`"
            class="w-full"
            role="img"
            :aria-label="series.map((s) => s.name).join(' and ')"
            @mousemove="onMove"
            @mouseleave="hover = null"
        >
            <g v-for="t in ticks" :key="t.value">
                <line
                    :x1="pad.left"
                    :x2="width - pad.right"
                    :y1="t.y"
                    :y2="t.y"
                    class="stroke-border"
                    stroke-dasharray="3 4"
                />
                <text
                    :x="pad.left - 8"
                    :y="t.y + 4"
                    text-anchor="end"
                    class="fill-muted-foreground text-[11px]"
                >
                    {{ format(t.value) }}
                </text>
            </g>
            <g v-for="(l, i) in labels" :key="i">
                <text
                    v-if="i % every === 0 || i === labels.length - 1"
                    :x="x(i)"
                    :y="height - 6"
                    text-anchor="middle"
                    class="fill-muted-foreground text-[11px]"
                >
                    {{ l }}
                </text>
            </g>
            <g v-for="p in paths" :key="p.name">
                <path :d="p.area" :fill="p.color" fill-opacity="0.08" />
                <path
                    :d="p.line"
                    :stroke="p.color"
                    stroke-width="2.25"
                    fill="none"
                    stroke-linejoin="round"
                    stroke-linecap="round"
                />
            </g>
            <g v-if="hover !== null">
                <line
                    :x1="x(hover)"
                    :x2="x(hover)"
                    :y1="pad.top"
                    :y2="pad.top + innerH"
                    class="stroke-foreground/30"
                />
                <circle
                    v-for="p in paths"
                    :key="p.name"
                    :cx="x(hover)"
                    :cy="y(p.values[hover] ?? 0)"
                    r="3.5"
                    :fill="p.color"
                    class="stroke-background"
                    stroke-width="2"
                />
            </g>
        </svg>
        <div
            v-if="hover !== null"
            class="pointer-events-none absolute top-1 right-2 rounded-lg border bg-popover px-3 py-2 text-xs shadow-md"
        >
            <p class="mb-1 font-medium">{{ labels[hover] }}</p>
            <p
                v-for="s in series"
                :key="s.name"
                class="flex items-center gap-2"
            >
                <span
                    class="size-2 rounded-full"
                    :style="{ background: s.color }"
                />
                {{ s.name }}:
                <span class="font-medium tabular-nums">{{
                    format(s.values[hover] ?? 0)
                }}</span>
            </p>
        </div>
        <div class="mt-1 flex flex-wrap gap-4 text-xs text-muted-foreground">
            <span
                v-for="s in series"
                :key="s.name"
                class="flex items-center gap-1.5"
                ><span
                    class="h-0.5 w-4 rounded"
                    :style="{ background: s.color }"
                />
                {{ s.name }}</span
            >
        </div>
    </div>
</template>
