export type User = {
    id: number;
    name: string;
    username: string;
    email: string | null;
    phone: string | null;
    avatar?: string;
    two_factor_enabled?: boolean;
    role: string | null;
    permissions: string[];
};

export type Auth = {
    user: User;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
