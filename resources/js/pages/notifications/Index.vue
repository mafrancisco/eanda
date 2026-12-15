<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { CheckCheck } from '@lucide/vue';
import EmptyState from '@/components/app/EmptyState.vue';
import PageHeader from '@/components/app/PageHeader.vue';
import Pagination from '@/components/app/Pagination.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format';
import { index, read, readAll } from '@/routes/notifications';
import { edit as preferences } from '@/routes/notification-preferences';
import type { NotificationItem, Paginated } from '@/types';

const props = defineProps<{
    items: Paginated<NotificationItem>;
    filters: { unread?: string | null };
    unread_count: number;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Notifications', href: index() }] },
});

function open(id: string): void {
    router.patch(read.url(id));
}

function markAll(): void {
    router.patch(readAll.url(), {}, { preserveScroll: true });
}

function toggleUnread(): void {
    router.get(index.url(), props.filters.unread ? {} : { unread: 1 }, {
        preserveState: true,
        replace: true,
    });
}
</script>

<template>
    <Head title="Notifications" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <PageHeader
            title="Notifications"
            :description="`${unread_count} unread`"
        >
            <template #actions>
                <Button variant="outline" @click="toggleUnread">{{
                    filters.unread ? 'Show all' : 'Unread only'
                }}</Button>
                <Button
                    variant="outline"
                    :disabled="unread_count === 0"
                    @click="markAll"
                    ><CheckCheck /> Mark all read</Button
                >
                <Button variant="ghost" as-child>
                    <Link :href="preferences()">Settings</Link>
                </Button>
            </template>
        </PageHeader>

        <div class="overflow-hidden rounded-xl border bg-card">
            <ul v-if="items.data.length" class="divide-y">
                <li v-for="item in items.data" :key="item.id">
                    <button
                        type="button"
                        class="flex w-full flex-col gap-1 px-4 py-3 text-left text-sm hover:bg-muted/50"
                        @click="open(item.id)"
                    >
                        <span class="flex items-center gap-2">
                            <span
                                v-if="!item.read"
                                class="size-2 shrink-0 rounded-full bg-primary"
                                aria-label="Unread"
                            />
                            <span
                                :class="
                                    item.read
                                        ? 'text-muted-foreground'
                                        : 'font-medium'
                                "
                                >{{ item.title }}</span
                            >
                        </span>
                        <span class="text-muted-foreground">{{
                            item.body
                        }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            formatDateTime(item.at)
                        }}</span>
                    </button>
                </li>
            </ul>
            <EmptyState
                v-else
                title="No notifications"
                description="You will be told when a repair is assigned to you, changes status or is ready for pickup."
            />
            <Pagination
                v-if="items.data.length"
                :links="items.links"
                :from="items.from"
                :to="items.to"
                :total="items.total"
            />
        </div>
    </div>
</template>
