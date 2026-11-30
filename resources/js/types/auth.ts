export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    locale: string;
    is_active: boolean;
    email_verified_at: string | null;
    last_login_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

/**
 * Permission flags: true when held globally or in at least one entity.
 * Navigation only — the server authorises every request itself.
 */
export type Can = Partial<Record<string, boolean>> & { owner?: boolean };

export type Auth = {
    user: User;
    ssoLinked: boolean;
    can: Can;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
