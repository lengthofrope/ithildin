import { beforeEach, describe, expect, it, vi } from 'vitest';
import { IDBFactory } from 'fake-indexeddb';
import { OfflineCaptureQueue } from '../../resources/ts/notes/OfflineCaptureQueue';
import { ShellWorker } from '../../resources/ts/pwa/ShellWorker';

class FakeCache {
    readonly entries = new Map<string, Response>();

    async put(request: RequestInfo, response: Response): Promise<void> {
        this.entries.set(this.key(request), response);
    }

    async match(request: RequestInfo): Promise<Response | undefined> {
        return this.entries.get(this.key(request))?.clone();
    }

    async delete(request: RequestInfo): Promise<boolean> {
        return this.entries.delete(this.key(request));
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

const navigation = (path: string, method = 'GET') => ({ mode: 'navigate', method, url: `https://ithildin.test${path}` }) as Request;

const redirectedPage = (): Response => {
    const response = new Response('<html>sign in</html>', { status: 200 });
    Object.defineProperty(response, 'redirected', { value: true });

    return response;
};

describe('ShellWorker navigations', () => {
    let caches: FakeCaches;
    let fetchHandler: (event: unknown) => void;
    let online: boolean;
    let page: Response;

    const navigate = async (path: string, method = 'GET'): Promise<Response> => {
        let answer: Promise<Response> | null = null;
        fetchHandler({ request: navigation(path, method), respondWith: (response: Promise<Response>) => (answer = response) });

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

    it('drops the cached home page when a POST navigation to /logout starts, before the request goes out', async () => {
        await navigate('/');
        let cachedWhenSent: Response | undefined;
        vi.stubGlobal('fetch', async () => {
            cachedWhenSent = await caches.match('/');

            return new Response('', { status: 200 });
        });

        await navigate('/logout', 'POST');

        expect(cachedWhenSent).toBeUndefined();
    });

    it('serves the offline page for / after logout', async () => {
        await navigate('/');
        await navigate('/logout', 'POST');
        online = false;

        expect(await (await navigate('/')).text()).toBe('offline page');
    });

    it('keeps the cached home page for a GET navigation to /logout', async () => {
        await navigate('/');
        await navigate('/logout');
        online = false;

        expect(await (await navigate('/')).text()).toBe('<html>capture</html>');
    });

    it('drops the cached home page when an online / comes back redirected', async () => {
        await navigate('/');
        vi.stubGlobal('fetch', async () => redirectedPage());
        await navigate('/');
        vi.stubGlobal('fetch', async () => {
            throw new TypeError('Failed to fetch');
        });

        expect(await (await navigate('/')).text()).toBe('offline page');
    });

    it('leaves the offline capture queue untouched on logout', async () => {
        const queue = new OfflineCaptureQueue(new IDBFactory());
        await queue.add({ clientId: 'a', text: 'Unsynced', visibility: 'shared', realmId: 7, authorId: 1, capturedAt: 1 });

        await navigate('/logout', 'POST');

        expect((await queue.pending()).map((entry) => entry.clientId)).toEqual(['a']);
    });
});
