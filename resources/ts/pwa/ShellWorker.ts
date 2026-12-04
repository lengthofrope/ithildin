declare global {
    interface ServiceWorkerGlobalScope {
        BUILD_ID: string;
    }
}

interface ViteManifestEntry {
    file: string;
    css?: string[];
    assets?: string[];
}

/**
 * Precaches the app shell and answers navigations with the offline page when the network is gone.
 */
export class ShellWorker {
    private static readonly OFFLINE_URL = '/offline';
    private static readonly WORKER_FILE = 'sw.js';

    /**
     * @param scope The service worker global scope.
     */
    constructor(private readonly scope: ServiceWorkerGlobalScope) {}

    /**
     * Attach the install, activate and fetch handlers.
     */
    listen(): void {
        this.scope.addEventListener('install', (event) => event.waitUntil(this.precache()));
        this.scope.addEventListener('activate', (event) => event.waitUntil(this.dropOldCaches()));
        this.scope.addEventListener('fetch', (event) => {
            if (event.request.mode === 'navigate') {
                event.respondWith(this.navigate(event.request));
            } else if (new URL(event.request.url).pathname.startsWith('/build/')) {
                event.respondWith(this.cachedAsset(event.request));
            }
        });
    }

    /**
     * Name of the cache that belongs to this build.
     */
    private cacheName(): string {
        return `shell-${this.scope.BUILD_ID}`;
    }

    /**
     * Cache the offline page and every built asset listed in the Vite manifest.
     */
    private async precache(): Promise<void> {
        const cache = await this.scope.caches.open(this.cacheName());
        const response = await fetch('/build/manifest.json', { cache: 'no-store' });
        const manifest = (await response.json()) as Record<string, ViteManifestEntry>;
        const assets = Object.values(manifest)
            .filter((entry) => entry.file !== ShellWorker.WORKER_FILE)
            .flatMap((entry) => [entry.file, ...(entry.css ?? []), ...(entry.assets ?? [])])
            .map((file) => `/build/${file}`);

        await cache.addAll([ShellWorker.OFFLINE_URL, ...new Set(assets)]);
        await this.scope.skipWaiting();
    }

    /**
     * Delete caches of earlier builds and take control of open pages.
     */
    private async dropOldCaches(): Promise<void> {
        const names = await this.scope.caches.keys();

        await Promise.all(names.filter((name) => name !== this.cacheName()).map((name) => this.scope.caches.delete(name)));
        await this.scope.clients.claim();
    }

    /**
     * Try the network first and fall back to the cached offline page.
     */
    private async navigate(request: Request): Promise<Response> {
        try {
            return await fetch(request);
        } catch {
            const offline = await this.scope.caches.match(ShellWorker.OFFLINE_URL);

            return offline ?? Response.error();
        }
    }

    /**
     * Serve built assets from the cache and fall back to the network.
     */
    private async cachedAsset(request: Request): Promise<Response> {
        return (await this.scope.caches.match(request)) ?? fetch(request);
    }
}
