import { useSyncExternalStore } from 'react';

/** Chrome's offer to install the page; other browsers have only a menu item. */
type InstallOffer = Event & { prompt: () => Promise<unknown> };

let offer: InstallOffer | null = null;
const listeners = new Set<() => void>();

const setOffer = (next: InstallOffer | null): void => {
    offer = next;
    listeners.forEach((listener) => listener());
};

const subscribe = (listener: () => void) => {
    listeners.add(listener);

    return () => listeners.delete(listener);
};

/** At the start of the app: the browser makes its offer once, early. */
export function prepareInstall(): void {
    if (typeof window === 'undefined') {
        return;
    }

    window.addEventListener('beforeinstallprompt', (e) => {
        e.preventDefault();
        setOffer(e as InstallOffer);
    });
    window.addEventListener('appinstalled', () => setOffer(null));

    // Tells the server that page data kept in the browser history can be
    // encrypted here (KeepNothingInBrowser). `Secure`: never sent over http.
    if (window.isSecureContext && window.crypto?.subtle) {
        document.cookie =
            'can_encrypt=1;path=/;max-age=31536000;SameSite=Lax;Secure';
    }
}

/** Shows the browser's own install window; null where it has none. */
export function useInstallOffer(): (() => void) | null {
    const current = useSyncExternalStore(
        subscribe,
        () => offer,
        () => null,
    );

    return current === null
        ? null
        : () => {
              void current.prompt();
              // An offer can be shown only once.
              setOffer(null);
          };
}

export function isInstalled(): boolean {
    return (
        window.matchMedia('(display-mode: standalone)').matches ||
        // Older iPhones
        (navigator as Navigator & { standalone?: boolean }).standalone === true
    );
}

/** The "no connection" page, in the reader's language. Stores nothing. */
export function registerWorker(locale: string): void {
    // Not while developing. Absent over plain http.
    if (!import.meta.env.PROD || !('serviceWorker' in navigator)) {
        return;
    }

    navigator.serviceWorker
        .register(`/service-worker.js?lang=${encodeURIComponent(locale)}`)
        .catch(() => undefined); // Onse works the same without it.
}
