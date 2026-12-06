import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ImportProgress } from '../../../resources/ts/imports/ImportProgress';

describe('ImportProgress', () => {
    let root: HTMLElement;
    let reload: ReturnType<typeof vi.fn>;
    let responses: Array<{ status: string; processed_rows: number; total_rows: number; proposal_run?: number; suggestion?: string | null } | Error>;
    let fetcher: ReturnType<typeof vi.fn>;

    const bind = (): void => {
        new ImportProgress(root, fetcher as unknown as typeof fetch, { setTimeout: window.setTimeout.bind(window), location: { reload } } as unknown as Window, 1000).bind();
    };

    const text = (): string => root.querySelector('[data-import-progress-text]')?.textContent ?? '';

    beforeEach(() => {
        vi.useFakeTimers();
        document.body.innerHTML = `
            <section data-import-progress data-url="/imports/7/progress" data-status="proposing">
                <p data-import-progress-text>0 of 4 rows</p>
            </section>`;
        root = document.querySelector<HTMLElement>('[data-import-progress]') as HTMLElement;
        reload = vi.fn();
        responses = [];
        fetcher = vi.fn(async () => {
            const next = responses.shift();
            if (next === undefined || next instanceof Error) {
                throw next ?? new Error('no response');
            }

            return { ok: true, json: async () => next } as Response;
        });
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('polls the progress URL and shows the processed and total rows while the batch runs', async () => {
        responses.push({ status: 'proposing', processed_rows: 2, total_rows: 4 });
        bind();

        await vi.advanceTimersByTimeAsync(1000);

        expect(fetcher).toHaveBeenCalledWith('/imports/7/progress', expect.objectContaining({ headers: expect.objectContaining({ Accept: 'application/json' }) }));
        expect(text()).toBe('2 of 4 rows');
        expect(reload).not.toHaveBeenCalled();
    });

    it('keeps polling while the status is proposing or writing', async () => {
        responses.push({ status: 'proposing', processed_rows: 1, total_rows: 4 }, { status: 'writing', processed_rows: 0, total_rows: 4 }, { status: 'proposing', processed_rows: 3, total_rows: 4 });
        bind();

        await vi.advanceTimersByTimeAsync(3000);

        expect(fetcher).toHaveBeenCalledTimes(3);
        expect(reload).not.toHaveBeenCalled();
    });

    it('reloads the page once the status leaves proposing and writing, and stops polling', async () => {
        responses.push({ status: 'review', processed_rows: 4, total_rows: 4 });
        bind();

        await vi.advanceTimersByTimeAsync(5000);

        expect(reload).toHaveBeenCalledTimes(1);
        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    it('retries after a failed request', async () => {
        responses.push(new Error('offline'), { status: 'proposing', processed_rows: 4, total_rows: 4 });
        bind();

        await vi.advanceTimersByTimeAsync(2000);

        expect(fetcher).toHaveBeenCalledTimes(2);
        expect(text()).toBe('4 of 4 rows');
    });

    it('reloads the page instead of polling on when the server answers with an error, such as an expired session', async () => {
        fetcher = vi.fn(async () => ({ ok: false, json: async () => { throw new SyntaxError('not JSON'); } }) as unknown as Response);
        bind();

        await vi.advanceTimersByTimeAsync(5000);

        expect(reload).toHaveBeenCalledTimes(1);
        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    it('waits for a queued job to start before it may reload', async () => {
        root.dataset.status = 'uploaded';
        root.dataset.queued = '';
        responses.push({ status: 'uploaded', processed_rows: 0, total_rows: 4 }, { status: 'proposing', processed_rows: 1, total_rows: 4 }, { status: 'review', processed_rows: 4, total_rows: 4 });
        bind();

        await vi.advanceTimersByTimeAsync(1000);
        expect(reload).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(2000);
        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('reloads when a queued job already finished a new run with the same status', async () => {
        root.dataset.status = 'review';
        root.dataset.run = '1';
        root.dataset.queued = '';
        responses.push({ status: 'review', processed_rows: 4, total_rows: 4, proposal_run: 2 });
        bind();

        await vi.advanceTimersByTimeAsync(1000);

        expect(reload).toHaveBeenCalledTimes(1);
    });

    it('keeps polling while the status and the run are those of the page', async () => {
        root.dataset.status = 'review';
        root.dataset.run = '1';
        root.dataset.queued = '';
        responses.push({ status: 'review', processed_rows: 0, total_rows: 4, proposal_run: 1 }, { status: 'review', processed_rows: 0, total_rows: 4, proposal_run: 1 });
        bind();

        await vi.advanceTimersByTimeAsync(2000);

        expect(fetcher).toHaveBeenCalledTimes(2);
        expect(reload).not.toHaveBeenCalled();
    });

    it('uses the translated progress message from the root when present', async () => {
        root.dataset.messageProgress = ':processed van :total regels';
        responses.push({ status: 'proposing', processed_rows: 2, total_rows: 4 });
        bind();

        await vi.advanceTimersByTimeAsync(1000);

        expect(text()).toBe('2 van 4 regels');
    });

    it('keeps polling while a mapping suggestion is queued or running and reloads when it is done', async () => {
        root.dataset.status = 'uploaded';
        root.dataset.suggestionStatus = 'queued';
        responses.push({ status: 'uploaded', processed_rows: 0, total_rows: 4, suggestion: 'queued' }, { status: 'uploaded', processed_rows: 0, total_rows: 4, suggestion: 'running' }, { status: 'uploaded', processed_rows: 0, total_rows: 4, suggestion: 'done' });
        bind();

        await vi.advanceTimersByTimeAsync(2000);
        expect(fetcher).toHaveBeenCalledTimes(2);
        expect(reload).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1000);
        expect(reload).toHaveBeenCalledTimes(1);
    });
});
