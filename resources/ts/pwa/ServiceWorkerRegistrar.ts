/**
 * Registers the root-scope service worker once the page has loaded.
 */
export class ServiceWorkerRegistrar {
    /**
     * @param navigator The navigator that exposes the service worker container.
     */
    constructor(private readonly navigator: Navigator) {}

    /**
     * Register /sw.js after the load event so it never competes with first paint.
     */
    register(target: Window): void {
        if (!('serviceWorker' in this.navigator)) {
            return;
        }

        target.addEventListener('load', () => {
            this.navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => undefined);
        });
    }
}
