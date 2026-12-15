<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Input } from '@/components/ui/input';
import type { OperatingHours } from '@/types';

const model = defineModel<OperatingHours>({ required: true });
defineProps<{ errors?: Record<string, string>; prefix: string }>();

const days: { key: keyof OperatingHours; label: string }[] = [
    { key: 'mon', label: 'Monday' },
    { key: 'tue', label: 'Tuesday' },
    { key: 'wed', label: 'Wednesday' },
    { key: 'thu', label: 'Thursday' },
    { key: 'fri', label: 'Friday' },
    { key: 'sat', label: 'Saturday' },
    { key: 'sun', label: 'Sunday' },
];
</script>

<template>
    <div class="divide-y rounded-lg border">
        <div
            v-for="day in days"
            :key="day.key"
            class="grid grid-cols-[7rem_1fr] items-center gap-3 px-3 py-2 sm:grid-cols-[8rem_6rem_1fr]"
        >
            <span class="text-sm font-medium">{{ day.label }}</span>
            <label class="flex items-center gap-2 text-sm">
                <input
                    v-model="model[day.key].open"
                    type="checkbox"
                    class="size-4 accent-primary"
                />
                {{ model[day.key].open ? 'Open' : 'Closed' }}
            </label>
            <div
                v-if="model[day.key].open"
                class="col-span-2 flex items-center gap-2 sm:col-span-1"
            >
                <Input
                    v-model="model[day.key].from"
                    type="time"
                    class="w-32"
                    :aria-label="`${day.label} opening time`"
                />
                <span class="text-muted-foreground">to</span>
                <Input
                    v-model="model[day.key].to"
                    type="time"
                    class="w-32"
                    :aria-label="`${day.label} closing time`"
                />
                <InputError
                    :message="
                        errors?.[`${prefix}.${day.key}.to`] ??
                        errors?.[`${prefix}.${day.key}.from`]
                    "
                />
            </div>
        </div>
    </div>
</template>
