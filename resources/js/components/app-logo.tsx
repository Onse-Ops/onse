import { usePage } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';

export default function AppLogo() {
    const { name } = usePage().props;

    return (
        <>
            <div className="flex aspect-square size-8 items-center justify-center text-primary">
                <AppLogoIcon className="size-6 fill-current" />
            </div>
            <div className="ms-1 grid flex-1 text-start text-sm">
                <span className="truncate text-[15px] leading-tight font-medium tracking-tight">
                    {name}
                </span>
            </div>
        </>
    );
}
