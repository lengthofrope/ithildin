import { OfflineCaptureQueue, QueuedNote } from './OfflineCaptureQueue';

export interface SyncResult {
    synced: number;
    rejected: number;
    stopped: boolean;
}

type Fetcher = (input: string, init: RequestInit) => Promise<Response>;

/**
 * Posts the notes waiting in the offline queue to the server, one round at a time.
 */
export class NoteSync {
    private static readonly ENDPOINT = '/notes';
    private static readonly REFUSED = [403, 422];

    private running: Promise<SyncResult> | null = null;

    /**
     * @param queue The queue holding the notes captured on this device.
     * @param fetcher The fetch function used to reach the server.
     * @param csrfToken The CSRF token of the current page.
     * @param userId The signed-in user; only this user's entries are posted, and without one nothing syncs.
     */
    constructor(
        private readonly queue: OfflineCaptureQueue,
        private readonly fetcher: Fetcher,
        private readonly csrfToken: string,
        private readonly userId: number | null,
    ) {}

    /**
     * Run a sync round; a call during a running round joins it instead of posting the same notes again.
     */
    sync(): Promise<SyncResult> {
        this.running ??= this.round().finally(() => {
            this.running = null;
        });

        return this.running;
    }

    /**
     * Post every pending note oldest first, including notes queued during the round, until one needs a retry later.
     */
    private async round(): Promise<SyncResult> {
        const result: SyncResult = { synced: 0, rejected: 0, stopped: false };
        const attempted = new Set<string>();
        let batch = await this.unattempted(attempted);

        while (batch.length > 0) {
            for (const note of batch) {
                attempted.add(note.clientId);
                const response = await this.post(note);

                if (response === null || !(await this.settle(note, response, result))) {
                    result.stopped = true;

                    return result;
                }
            }

            batch = await this.unattempted(attempted);
        }

        return result;
    }

    /**
     * The pending notes of the signed-in user this round has not posted yet.
     */
    private async unattempted(attempted: Set<string>): Promise<QueuedNote[]> {
        if (this.userId === null) {
            return [];
        }

        return (await this.queue.pending()).filter(
            (note) => note.authorId === this.userId && !attempted.has(note.clientId),
        );
    }

    /**
     * Apply the server's answer to the queue; false means the note stays and the round ends.
     */
    private async settle(note: QueuedNote, response: Response, result: SyncResult): Promise<boolean> {
        if (response.status === 200 || response.status === 201) {
            await this.queue.remove(note.clientId);
            result.synced++;

            return true;
        }

        if (NoteSync.REFUSED.includes(response.status)) {
            await this.queue.markRejected(note.clientId, await this.reason(response));
            result.rejected++;

            return true;
        }

        return false;
    }

    /**
     * Send one note; null when the server could not be reached.
     */
    private async post(note: QueuedNote): Promise<Response | null> {
        try {
            return await this.fetcher(NoteSync.ENDPOINT, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': this.csrfToken,
                },
                body: JSON.stringify({
                    client_id: note.clientId,
                    text: note.text,
                    visibility: note.visibility,
                    realm_id: note.realmId,
                }),
            });
        } catch {
            return null;
        }
    }

    /**
     * The message the server gave for a refusal.
     */
    private async reason(response: Response): Promise<string> {
        try {
            const body = (await response.json()) as { message?: string };

            return body.message ?? `Refused (${response.status})`;
        } catch {
            return `Refused (${response.status})`;
        }
    }
}
