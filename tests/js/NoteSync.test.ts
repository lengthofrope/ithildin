import { beforeEach, describe, expect, it, vi } from 'vitest';
import { IDBFactory } from 'fake-indexeddb';
import { NoteSync } from '../../resources/ts/notes/NoteSync';
import { OfflineCaptureQueue } from '../../resources/ts/notes/OfflineCaptureQueue';

const note = (clientId: string, capturedAt: number) => ({
    clientId,
    text: `Text ${clientId}`,
    visibility: 'private' as const,
    realmId: 7,
    authorId: 1,
    capturedAt,
});

const reply = (status: number, body: object = {}) =>
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

describe('NoteSync', () => {
    let queue: OfflineCaptureQueue;

    beforeEach(() => {
        queue = new OfflineCaptureQueue(new IDBFactory());
    });

    it('posts a pending note as JSON with the CSRF token', async () => {
        await queue.add(note('a', 1));
        const fetcher = vi.fn().mockResolvedValue(reply(201, { id: 'x' }));

        await new NoteSync(queue, fetcher, 'token-1', 1).sync();

        expect(fetcher).toHaveBeenCalledTimes(1);
        const [url, init] = fetcher.mock.calls[0];
        expect(url).toBe('/notes');
        expect(init.method).toBe('POST');
        expect(init.headers['X-CSRF-TOKEN']).toBe('token-1');
        expect(init.headers['Accept']).toBe('application/json');
        expect(JSON.parse(init.body)).toEqual({ client_id: 'a', text: 'Text a', visibility: 'private', realm_id: 7 });
    });

    it('removes a note after 201 and after 200', async () => {
        await queue.add(note('new', 1));
        await queue.add(note('replay', 2));
        const fetcher = vi.fn().mockResolvedValueOnce(reply(201)).mockResolvedValueOnce(reply(200));

        const result = await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(await queue.pending()).toEqual([]);
        expect(result).toEqual({ synced: 2, rejected: 0, stopped: false });
    });

    it('keeps the note and stops the round on a network error', async () => {
        await queue.add(note('a', 1));
        await queue.add(note('b', 2));
        const fetcher = vi.fn().mockRejectedValue(new TypeError('Failed to fetch'));

        const result = await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(fetcher).toHaveBeenCalledTimes(1);
        expect((await queue.pending()).map((entry) => entry.clientId)).toEqual(['a', 'b']);
        expect(result.stopped).toBe(true);
    });

    it('keeps the note and stops the round on 419', async () => {
        await queue.add(note('a', 1));
        await queue.add(note('b', 2));
        const fetcher = vi.fn().mockResolvedValue(reply(419));

        const result = await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(await queue.pending()).toHaveLength(2);
        expect(result.stopped).toBe(true);
    });

    it('keeps the note and stops the round on a server error', async () => {
        await queue.add(note('a', 1));
        const fetcher = vi.fn().mockResolvedValue(reply(500));

        const result = await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(await queue.pending()).toHaveLength(1);
        expect(result.stopped).toBe(true);
    });

    it('marks a note rejected on 403 and 422 and goes on with the next one', async () => {
        await queue.add(note('forbidden', 1));
        await queue.add(note('invalid', 2));
        await queue.add(note('fine', 3));
        const fetcher = vi
            .fn()
            .mockResolvedValueOnce(reply(403, { message: 'No access.' }))
            .mockResolvedValueOnce(reply(422, { message: 'The text field is required.' }))
            .mockResolvedValueOnce(reply(201));

        const result = await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(result).toEqual({ synced: 1, rejected: 2, stopped: false });
        expect(await queue.pending()).toEqual([]);
        expect((await queue.rejected()).map((entry) => [entry.clientId, entry.rejection])).toEqual([
            ['forbidden', 'No access.'],
            ['invalid', 'The text field is required.'],
        ]);
    });

    it('never posts a rejected note again', async () => {
        await queue.add(note('a', 1));
        await queue.markRejected('a', 'No.');
        const fetcher = vi.fn();

        await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(fetcher).not.toHaveBeenCalled();
    });

    it('does not post a note twice when two rounds run at the same time', async () => {
        await queue.add(note('a', 1));
        const fetcher = vi.fn().mockImplementation(async () => {
            await new Promise((resolve) => setTimeout(resolve, 10));

            return reply(201);
        });
        const sync = new NoteSync(queue, fetcher, 't', 1);

        const [first, second] = await Promise.all([sync.sync(), sync.sync()]);

        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(second).toEqual(first);
    });

    it('allows a new round after the previous one finished', async () => {
        const fetcher = vi.fn().mockResolvedValue(reply(201));
        const sync = new NoteSync(queue, fetcher, 't', 1);
        await sync.sync();
        await queue.add(note('a', 1));

        await sync.sync();

        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    it('posts a note queued while a round is running in that same round', async () => {
        await queue.add(note('a', 1));
        const fetcher = vi.fn().mockImplementation(async (_url: string, init: RequestInit) => {
            if (JSON.parse(init.body as string).client_id === 'a') {
                await queue.add(note('b', 2));
            }

            return reply(201);
        });

        const result = await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(fetcher).toHaveBeenCalledTimes(2);
        expect(result).toEqual({ synced: 2, rejected: 0, stopped: false });
        expect(await queue.pending()).toEqual([]);
    });

    it('posts only the entries of the signed-in user', async () => {
        await queue.add(note('mine', 1));
        await queue.add({ ...note('theirs', 2), authorId: 2 });
        const fetcher = vi.fn().mockResolvedValue(reply(201));

        await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(JSON.parse(fetcher.mock.calls[0][1].body).client_id).toBe('mine');
        expect((await queue.pending()).map((entry) => entry.clientId)).toEqual(['theirs']);
    });

    it('never posts an entry without an author', async () => {
        const { authorId, ...legacy } = note('legacy', 1);
        await queue.add(legacy as never);
        const fetcher = vi.fn().mockResolvedValue(reply(201));

        await new NoteSync(queue, fetcher, 't', 1).sync();

        expect(fetcher).not.toHaveBeenCalled();
        expect(await queue.pending()).toHaveLength(1);
    });

    it('does not sync without a user id', async () => {
        await queue.add(note('a', 1));
        const fetcher = vi.fn().mockResolvedValue(reply(201));

        const result = await new NoteSync(queue, fetcher, 't', null).sync();

        expect(fetcher).not.toHaveBeenCalled();
        expect(result).toEqual({ synced: 0, rejected: 0, stopped: false });
    });
});
