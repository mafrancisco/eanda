<script setup lang="ts" generic="T extends Record<string, unknown>">
import EmptyState from '@/components/app/EmptyState.vue';
import Pagination from '@/components/app/Pagination.vue';
import type { Paginated } from '@/types';

export type Column = {
    key: string;
    label: string;
    class?: string;
    /** Hide on small screens. */
    hideOnMobile?: boolean;
};

const props = defineProps<{
    columns: Column[];
    /** Either a paginated payload or a plain array. */
    rows: Paginated<T> | T[];
    rowKey?: string;
    emptyTitle?: string;
    emptyDescription?: string;
}>();

const items = (): T[] =>
    Array.isArray(props.rows) ? props.rows : props.rows.data;
const paginated = (): Paginated<T> | null =>
    Array.isArray(props.rows) ? null : props.rows;
</script>

<template>
    <div class="overflow-hidden rounded-xl border bg-card">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left text-muted-foreground">
                    <tr>
                        <th
                            v-for="col in columns"
                            :key="col.key"
                            class="px-4 py-3 font-medium whitespace-nowrap"
                            :class="[
                                col.class,
                                { 'hidden md:table-cell': col.hideOnMobile },
                            ]"
                        >
                            {{ col.label }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="(row, index) in items()"
                        :key="String(row[rowKey ?? 'id'] ?? index)"
                        class="hover:bg-muted/30"
                    >
                        <td
                            v-for="col in columns"
                            :key="col.key"
                            class="px-4 py-3 align-top"
                            :class="[
                                col.class,
                                { 'hidden md:table-cell': col.hideOnMobile },
                            ]"
                        >
                            <slot :name="`cell-${col.key}`" :row="row">
                                {{ row[col.key] ?? '—' }}
                            </slot>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <EmptyState
            v-if="items().length === 0"
            :title="emptyTitle ?? 'No records found'"
            :description="
                emptyDescription ?? 'Try changing the filters or search.'
            "
        />
        <Pagination
            v-if="paginated()"
            :links="paginated()!.links"
            :from="paginated()!.from"
            :to="paginated()!.to"
            :total="paginated()!.total"
        />
    </div>
</template>
