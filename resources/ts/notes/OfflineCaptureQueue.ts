export type NoteVisibility = 'shared' | 'private';

export interface NewNote {
    clientId: string;
    text: string;
    visibility: NoteVisibility;
    realmId: number;
    authorId: number;
    capturedAt: number;
}

export interface QueuedNote extends NewNote {
    status: 'pending' | 'rejected';
    rejection: string | null;
}

/**
 * Keeps notes captured on this device in IndexedDB until the server has accepted them.
 */
export class OfflineCaptureQueue {
    private static readonly DATABASE = 'ithildin-capture';
    private static readonly STORE = 'notes';

    private database: Promise<IDBDatabase> | null = null;

    /**
     * @param factory The IndexedDB factory to open the queue database with.
     */
    constructor(private readonly factory: IDBFactory) {}

    /**
     * Store a new note as pending.
     */
    async add(note: NewNote): Promise<QueuedNote> {
        const queued: QueuedNote = { ...note, status: 'pending', rejection: null };

        await this.write((store) => store.put(queued));

        return queued;
    }

    /**
     * Pending notes, oldest capture first.
     */
    async pending(): Promise<QueuedNote[]> {
        return this.byStatus('pending');
    }

    /**
     * Notes the server refused, oldest capture first.
     */
    async rejected(): Promise<QueuedNote[]> {
        return this.byStatus('rejected');
    }

    /**
     * Drop a note once the server holds it.
     */
    async remove(clientId: string): Promise<void> {
        await this.write((store) => store.delete(clientId));
    }

    /**
     * Keep a refused note on the device with the reason, so it is never posted again.
     */
    async markRejected(clientId: string, reason: string): Promise<void> {
        const store = await this.open();

        await new Promise<void>((resolve, reject) => {
            const transaction = store.transaction(OfflineCaptureQueue.STORE, 'readwrite');
            const objects = transaction.objectStore(OfflineCaptureQueue.STORE);
            const request = objects.get(clientId);

            request.onsuccess = () => {
                const found = request.result as QueuedNote | undefined;

                if (found) {
                    objects.put({ ...found, status: 'rejected', rejection: reason });
                }
            };
            transaction.oncomplete = () => resolve();
            transaction.onerror = () => reject(transaction.error);
        });
    }

    /**
     * All notes with a status, ordered by capture time.
     */
    private async byStatus(status: QueuedNote['status']): Promise<QueuedNote[]> {
        const database = await this.open();

        const all = await new Promise<QueuedNote[]>((resolve, reject) => {
            const request = database
                .transaction(OfflineCaptureQueue.STORE, 'readonly')
                .objectStore(OfflineCaptureQueue.STORE)
                .getAll();

            request.onsuccess = () => resolve(request.result as QueuedNote[]);
            request.onerror = () => reject(request.error);
        });

        return all.filter((note) => note.status === status).sort((a, b) => a.capturedAt - b.capturedAt);
    }

    /**
     * Run one write against the store and wait for its transaction to finish.
     */
    private async write(action: (store: IDBObjectStore) => IDBRequest): Promise<void> {
        const database = await this.open();

        await new Promise<void>((resolve, reject) => {
            const transaction = database.transaction(OfflineCaptureQueue.STORE, 'readwrite');

            action(transaction.objectStore(OfflineCaptureQueue.STORE));
            transaction.oncomplete = () => resolve();
            transaction.onerror = () => reject(transaction.error);
        });
    }

    /**
     * Open the database once and reuse the connection.
     */
    private open(): Promise<IDBDatabase> {
        this.database ??= new Promise<IDBDatabase>((resolve, reject) => {
            const request = this.factory.open(OfflineCaptureQueue.DATABASE, 1);

            request.onupgradeneeded = () => {
                request.result.createObjectStore(OfflineCaptureQueue.STORE, { keyPath: 'clientId' });
            };
            request.onsuccess = () => resolve(request.result);
            request.onerror = () => reject(request.error);
        });

        return this.database;
    }
}
