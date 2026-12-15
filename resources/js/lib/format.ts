import { usePage } from '@inertiajs/vue3';

function timezone(): string {
    return usePage().props.organization?.timezone ?? 'Asia/Manila';
}

export function formatDateTime(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }

    return new Intl.DateTimeFormat('en-PH', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: timezone(),
    }).format(new Date(iso));
}

export function formatDate(iso: string | null | undefined): string {
    if (!iso) {
        return '—';
    }

    return new Intl.DateTimeFormat('en-PH', {
        dateStyle: 'medium',
        timeZone: timezone(),
    }).format(new Date(iso));
}
