import { formatMoney } from '@/lib/format';

export type ReportColumn = {
    key: string;
    label: string;
    type: 'text' | 'money' | 'int' | 'decimal' | 'date' | 'datetime';
    total: boolean;
};

/** Display only. The server has already rounded every figure. */
export function formatCell(column: ReportColumn, value: unknown): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    switch (column.type) {
        case 'money':
            return formatMoney(value as string);
        case 'int':
            return Number(value).toLocaleString();
        case 'decimal':
            return Number(value).toLocaleString(undefined, {
                minimumFractionDigits: 1,
                maximumFractionDigits: 1,
            });
        default:
            // Text columns arrive as strings or numbers from the server.
            return typeof value === 'string' || typeof value === 'number'
                ? String(value)
                : JSON.stringify(value);
    }
}

export const isNumeric = (column: ReportColumn): boolean =>
    ['money', 'int', 'decimal'].includes(column.type);
