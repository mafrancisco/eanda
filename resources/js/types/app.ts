export type Organization = {
    name: string;
    logo_url: string | null;
    currency: string;
    timezone: string;
};

export type Branding = {
    name: string;
    logo_url: string | null;
};

export type BranchOption = {
    id: number;
    code: string;
    name: string;
};

export type BranchContext = {
    current_id: number | null;
    can_view_all: boolean;
    available: BranchOption[];
};

export type PaginationLink = {
    url: string | null;
    label: string;
    active: boolean;
};

export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
    links: PaginationLink[];
};

export type DayHours = {
    open: boolean;
    from: string | null;
    to: string | null;
};
export type OperatingHours = Record<
    'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat' | 'sun',
    DayHours
>;

export type TemporaryPassword = { username: string; password: string };

export type NotificationItem = {
    id: string;
    kind: string | null;
    title: string;
    body: string;
    url: string | null;
    read: boolean;
    at: string | null;
};

export type NotificationSummary = {
    unread_count: number;
    recent: NotificationItem[];
};
