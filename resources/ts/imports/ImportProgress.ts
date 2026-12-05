type Progress = { status: string; processed_rows: number; total_rows: number };

/**
 * Polls the progress URL of an import batch and shows its processed and total rows until the batch leaves proposing and writing, then reloads the page.
 */
export class ImportProgress {
    private static readonly RUNNING = ['proposing', 'writing'];
    private static readonly MESSAGE = ':processed of :total rows';

    private readonly initialStatus: string;
    private readonly awaitingStart: boolean;

    /**
     * @param root The element carrying `data-url`, `data-status`, an optional `data-queued` and an optional translated `data-message-progress` with `:processed` and `:total`; it holds a `[data-import-progress-text]` element.
     * @param fetcher The fetch function.
     * @param win The window, for timers and the reload.
     * @param intervalMs The time between two polls.
     */
    constructor(
        private readonly root: HTMLElement,
        private readonly fetcher: typeof fetch,
        private readonly win: Window,
        private readonly intervalMs = 2000,
    ) {
        this.initialStatus = root.dataset.status ?? '';
        this.awaitingStart = root.dataset.queued !== undefined;
    }

    /**
     * Schedule the first poll.
     */
    bind(): void {
        this.schedule();
    }

    /**
     * Poll once after the interval.
     */
    private schedule(): void {
        this.win.setTimeout(() => void this.poll(), this.intervalMs);
    }

    /**
     * Fetch the progress, show it and either poll again or reload; a failed request is retried, an error answer (an expired session, a batch gone) reloads the page.
     */
    private async poll(): Promise<void> {
        let progress: Progress;

        try {
            const response = await this.fetcher(this.root.dataset.url ?? '', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                this.win.location.reload();

                return;
            }

            progress = (await response.json()) as Progress;
        } catch {
            this.schedule();

            return;
        }

        this.show(progress);

        if (this.isRunning(progress.status)) {
            this.schedule();
        } else {
            this.win.location.reload();
        }
    }

    /**
     * Whether the page should keep polling: the batch runs, or its queued job has not started yet.
     */
    private isRunning(status: string): boolean {
        return ImportProgress.RUNNING.includes(status) || (this.awaitingStart && status === this.initialStatus);
    }

    /**
     * Write the processed and total rows into the text element.
     */
    private show(progress: Progress): void {
        const text = this.root.querySelector('[data-import-progress-text]');

        if (text !== null) {
            text.textContent = (this.root.dataset.messageProgress ?? ImportProgress.MESSAGE)
                .replace(':processed', String(progress.processed_rows))
                .replace(':total', String(progress.total_rows));
        }
    }
}
