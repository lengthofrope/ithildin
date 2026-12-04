import { beforeEach, describe, expect, it } from 'vitest';
import { IDBFactory } from 'fake-indexeddb';
import { OfflineCaptureQueue } from '../../resources/ts/notes/OfflineCaptureQueue';

const note = (clientId: string, capturedAt: number) => ({
    clientId,
    text: `Text ${clientId}`,
    visibility: 'shared' as const,
    realmId: 7,
    authorId: 1,
    capturedAt,
});

describe('OfflineCaptureQueue', () => {
    let factory: IDBFactory;

    beforeEach(() => {
        factory = new IDBFactory();
    });

    it('stores a note and lists it as pending', async () => {
        const queue = new OfflineCaptureQueue(factory);

        await queue.add(note('a', 1));

        expect(await queue.pending()).toEqual([{ ...note('a', 1), status: 'pending', rejection: null }]);
    });

    it('lists pending notes oldest first', async () => {
        const queue = new OfflineCaptureQueue(factory);

        await queue.add(note('late', 30));
        await queue.add(note('early', 10));
        await queue.add(note('middle', 20));

        expect((await queue.pending()).map((entry) => entry.clientId)).toEqual(['early', 'middle', 'late']);
    });

    it('removes a synced note', async () => {
        const queue = new OfflineCaptureQueue(factory);
        await queue.add(note('a', 1));
        await queue.add(note('b', 2));

        await queue.remove('a');

        expect((await queue.pending()).map((entry) => entry.clientId)).toEqual(['b']);
    });

    it('marks a note as rejected and keeps it out of the pending list', async () => {
        const queue = new OfflineCaptureQueue(factory);
        await queue.add(note('a', 1));

        await queue.markRejected('a', 'Choose a realm first.');

        expect(await queue.pending()).toEqual([]);
        expect(await queue.rejected()).toEqual([
            { ...note('a', 1), status: 'rejected', rejection: 'Choose a realm first.' },
        ]);
    });

    it('survives a reopen of the database', async () => {
        await new OfflineCaptureQueue(factory).add(note('a', 1));

        const reopened = new OfflineCaptureQueue(factory);

        expect((await reopened.pending()).map((entry) => entry.clientId)).toEqual(['a']);
    });

    it('ignores removing or rejecting an unknown note', async () => {
        const queue = new OfflineCaptureQueue(factory);

        await queue.remove('missing');
        await queue.markRejected('missing', 'x');

        expect(await queue.pending()).toEqual([]);
        expect(await queue.rejected()).toEqual([]);
    });
});
