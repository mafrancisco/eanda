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

/** Formats a decimal string from the server. Display only, never used for arithmetic. */
export function formatMoney(
    amount: string | number | null | undefined,
): string {
    if (amount === null || amount === undefined || amount === '') {
        return '—';
    }

    return new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: usePage().props.organization?.currency ?? 'PHP',
    }).format(Number(amount));
}
