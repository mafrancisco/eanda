<script setup lang="ts">
import { X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Input } from '@/components/ui/input';

const props = defineProps<{ options: { id: number; label: string }[] }>();
const selected = defineModel<number[]>({ required: true });

const search = ref('');

const chosen = computed(() =>
    props.options.filter((o) => selected.value.includes(o.id)),
);

const matches = computed(() => {
    const term = search.value.trim().toLowerCase();

    if (term === '') {
        return [];
    }

    return props.options
        .filter(
            (o) =>
                !selected.value.includes(o.id) &&
                o.label.toLowerCase().includes(term),
        )
        .slice(0, 8);
});

function add(id: number): void {
    selected.value = [...selected.value, id];
    search.value = '';
}

function remove(id: number): void {
    selected.value = selected.value.filter((s) => s !== id);
}
</script>

<template>
    <div class="space-y-2">
        <div v-if="chosen.length" class="flex flex-wrap gap-1.5">
            <span
                v-for="m in chosen"
                :key="m.id"
                class="inline-flex items-center gap-1 rounded-full bg-muted px-2.5 py-1 text-xs"
            >
                {{ m.label }}
                <button
                    type="button"
                    class="rounded-full hover:text-destructive"
                    :aria-label="`Remove ${m.label}`"
                    @click="remove(m.id)"
                >
                    <X class="size-3" />
                </button>
            </span>
        </div>
        <div class="relative">
            <Input v-model="search" placeholder="Search a model to add" />
            <ul
                v-if="matches.length"
                class="absolute z-10 mt-1 w-full overflow-hidden rounded-md border bg-popover text-sm shadow-md"
            >
                <li v-for="m in matches" :key="m.id">
                    <button
                        type="button"
                        class="w-full px-3 py-2 text-left hover:bg-muted"
                        @click="add(m.id)"
                    >
                        {{ m.label }}
                    </button>
                </li>
            </ul>
        </div>
    </div>
</template>
