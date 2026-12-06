type Progress = { status: string; processed_rows: number; total_rows: number; proposal_run?: number; suggestion?: string | null };

/**
 * Polls the progress URL of an import batch and shows its processed and total rows until the batch leaves proposing and writing, then reloads the page.
 */
export class ImportProgress {
    private static readonly RUNNING = ['proposing', 'writing'];
    private static readonly SUGGESTING = ['queued', 'running'];
    private static readonly MESSAGE = ':processed of :total rows';

    private readonly initialStatus: string;
    private readonly initialRun: string;
    private readonly awaitingStart: boolean;
    private readonly awaitingSuggestion: boolean;

    /**
     * @param root The element carrying `data-url`, `data-status`, `data-run`, an optional `data-queued`, an optional `data-suggestion-status` while a mapping suggestion is queued or running, and an optional translated `data-message-progress` with `:processed` and `:total`; it holds a `[data-import-progress-text]` element.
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
        this.initialRun = root.dataset.run ?? '';
        this.awaitingStart = root.dataset.queued !== undefined;
        this.awaitingSuggestion = ImportProgress.SUGGESTING.includes(root.dataset.suggestionStatus ?? '');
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

        if (this.isRunning(progress)) {
            this.schedule();
        } else {
            this.win.location.reload();
        }
    }

    /**
     * Whether the page should keep polling: the batch runs, the mapping suggestion is still being made, or its queued job has not started yet, which is when the status and the proposal run are still those of the page.
     */
    private isRunning(progress: Progress): boolean {
        const unchanged = progress.status === this.initialStatus && String(progress.proposal_run ?? this.initialRun) === this.initialRun;

        const suggesting = this.awaitingSuggestion && ImportProgress.SUGGESTING.includes(progress.suggestion ?? '');

        return ImportProgress.RUNNING.includes(progress.status) || suggesting || (this.awaitingStart && unchanged);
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
