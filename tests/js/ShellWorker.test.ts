import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ShellWorker } from '../../resources/ts/pwa/ShellWorker';

class FakeCache {
    readonly entries = new Map<string, Response>();

    async put(request: RequestInfo, response: Response): Promise<void> {
        this.entries.set(this.key(request), response);
    }

    async match(request: RequestInfo): Promise<Response | undefined> {
        return this.entries.get(this.key(request))?.clone();
    }

    private key(request: RequestInfo): string {
        const url = typeof request === 'string' ? request : (request as Request).url;

        return new URL(url, 'https://ithildin.test').pathname;
    }
}

class FakeCaches {
    readonly stores = new Map<string, FakeCache>();

    async open(name: string): Promise<FakeCache> {
        if (!this.stores.has(name)) {
            this.stores.set(name, new FakeCache());
        }

        return this.stores.get(name) as FakeCache;
    }

    async match(request: RequestInfo): Promise<Response | undefined> {
        for (const store of this.stores.values()) {
            const found = await store.match(request);

            if (found) {
                return found;
            }
        }

        return undefined;
    }
}

const navigation = (path: string) => ({ mode: 'navigate', url: `https://ithildin.test${path}` }) as Request;

describe('ShellWorker navigations', () => {
    let caches: FakeCaches;
    let fetchHandler: (event: unknown) => void;
    let online: boolean;
    let page: Response;

    const navigate = async (path: string): Promise<Response> => {
        let answer: Promise<Response> | null = null;
        fetchHandler({ request: navigation(path), respondWith: (response: Promise<Response>) => (answer = response) });

        return answer ?? Promise.reject(new Error('not handled'));
    };

    beforeEach(async () => {
        caches = new FakeCaches();
        online = true;
        page = new Response('<html>capture</html>', { status: 200 });
        vi.stubGlobal('fetch', async () => {
            if (!online) {
                throw new TypeError('Failed to fetch');
            }

            return page.clone();
        });

        const scope = {
            BUILD_ID: 'b1',
            caches,
            addEventListener: (type: string, handler: (event: unknown) => void) => {
                if (type === 'fetch') {
                    fetchHandler = handler;
                }
            },
        };
        new ShellWorker(scope as unknown as ServiceWorkerGlobalScope).listen();
        (await caches.open('shell-b1')).put('/offline', new Response('offline page'));
    });

    it('serves the last successful home page when the navigation to / fails', async () => {
        await navigate('/');
        online = false;

        const response = await navigate('/');

        expect(await response.text()).toBe('<html>capture</html>');
    });

    it('falls back to the offline page when no home page was cached yet', async () => {
        online = false;

        expect(await (await navigate('/')).text()).toBe('offline page');
    });

    it('falls back to the offline page for other navigations', async () => {
        await navigate('/');
        online = false;

        expect(await (await navigate('/notes')).text()).toBe('offline page');
    });

    it('does not cache a failed or redirected home response', async () => {
        page = new Response('server error', { status: 500 });
        await navigate('/');
        online = false;

        expect(await (await navigate('/')).text()).toBe('offline page');
    });

    it('keeps the newest successful home page', async () => {
        await navigate('/');
        page = new Response('<html>newer</html>', { status: 200 });
        await navigate('/');
        online = false;

        expect(await (await navigate('/')).text()).toBe('<html>newer</html>');
    });

    it('serves the network home page when caching it fails', async () => {
        (await caches.open('shell-b1')).put = async () => {
            throw new DOMException('Quota exceeded', 'QuotaExceededError');
        };

        const response = await navigate('/');

        expect(await response.text()).toBe('<html>capture</html>');
    });
});
