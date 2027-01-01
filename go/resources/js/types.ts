export interface User {
    id: number;
    email: string;
    name: string | null;
    avatarUrl: string | null;
    /** Whether the Monday digest mail is on. */
    weeklyDigest: boolean;
}

/** Props every page receives from HandleInertiaRequests::share. */
export interface SharedProps {
    [key: string]: unknown;
    name: string;
    auth: { user: User | null };
    /** Whether the server has Google OAuth credentials. */
    googleLogin: boolean;
}
