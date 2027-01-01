import type { Auth } from '@/types/auth';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            auth: Auth;
            locale: string;
            locales: Record<string, string>;
            translations: Record<string, string>;
            sidebarOpen: boolean;
            demo: boolean;
            /** Module key => on; see App\Modules\Module. */
            modules: Record<string, boolean>;
            [key: string]: unknown;
        };
    }
}
