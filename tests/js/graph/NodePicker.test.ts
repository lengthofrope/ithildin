import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { NodePicker } from '../../../resources/ts/graph/NodePicker';

describe('NodePicker', () => {
    let root: HTMLElement;
    let fetcher: ReturnType<typeof vi.fn>;
    let nodes: Array<{ id: string; label: string; name: string }>;

    const name = (): HTMLInputElement => root.querySelector('[data-picker-name]') as HTMLInputElement;
    const id = (): HTMLInputElement => root.querySelector('[data-picker-id]') as HTMLInputElement;
    const results = (): HTMLElement[] => Array.from(root.querySelectorAll<HTMLElement>('[data-picker-result]'));
    const type = async (value: string): Promise<void> => {
        name().value = value;
        name().dispatchEvent(new Event('input', { bubbles: true }));
        await vi.advanceTimersByTimeAsync(300);
    };

    beforeEach(() => {
        vi.useFakeTimers();
        document.body.innerHTML = `
            <div>
                <select id="kind"><option value="Collection" selected>Collection</option><option value="Person">Person</option></select>
                <div data-node-picker data-url="/graph/nodes" data-label-source="#kind">
                    <input data-picker-name name="fixed_name" type="text">
                    <input data-picker-id name="fixed_id" type="hidden">
                    <ul data-picker-results></ul>
                </div>
            </div>`;
        root = document.querySelector<HTMLElement>('[data-node-picker]') as HTMLElement;
        nodes = [{ id: 'n1', label: 'Collection', name: 'Vinyl collection' }];
        fetcher = vi.fn(async () => ({ ok: true, json: async () => ({ nodes }) }) as Response);
        new NodePicker(root, fetcher as unknown as typeof fetch, window, 250).bind();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('searches the nodes endpoint with the label and the typed text and lists the nodes', async () => {
        await type('vin');

        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(String(fetcher.mock.calls[0][0])).toBe('/graph/nodes?label=Collection&q=vin');
        expect(results().map((result) => result.textContent)).toEqual(['Vinyl collection']);
    });

    it('shows the id of a result without a name', async () => {
        nodes = [{ id: 'n9', label: 'Work', name: '' }];
        await type('vin');

        expect(results().map((result) => result.textContent)).toEqual(['n9']);
    });

    it('searches once for the last text typed within the delay', async () => {
        name().value = 'v';
        name().dispatchEvent(new Event('input', { bubbles: true }));
        await type('vin');

        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    it('fills the hidden id and the name when a node is picked and empties the list', async () => {
        await type('vin');
        results()[0].click();

        expect(id().value).toBe('n1');
        expect(name().value).toBe('Vinyl collection');
        expect(results()).toHaveLength(0);
    });

    it('forgets the picked id as soon as the text changes, so a typed name creates a node', async () => {
        await type('vin');
        results()[0].click();

        await type('Tapes');

        expect(id().value).toBe('');
    });

    it('does not search an empty text and clears the list', async () => {
        await type('vin');
        await type('');

        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(results()).toHaveLength(0);
    });

    it('lists nothing when the request fails', async () => {
        fetcher.mockRejectedValueOnce(new Error('offline'));

        await type('vin');

        expect(results()).toHaveLength(0);
    });

    it('forgets the picked id when the kind changes', async () => {
        await type('vin');
        results()[0].click();

        const kind = document.querySelector('#kind') as HTMLSelectElement;
        kind.value = 'Person';
        kind.dispatchEvent(new Event('change', { bubbles: true }));

        expect(id().value).toBe('');
    });

    it('ignores the answer of an older search that arrives after a newer one', async () => {
        let answerFirst: (value: Response) => void = () => undefined;
        fetcher.mockImplementationOnce(() => new Promise<Response>((resolve) => { answerFirst = resolve; }));
        await type('vi');
        nodes = [{ id: 'n2', label: 'Collection', name: 'Vinyl singles' }];
        await type('vinyl s');

        answerFirst({ ok: true, json: async () => ({ nodes: [{ id: 'n1', label: 'Collection', name: 'Vinyl collection' }] }) } as Response);
        await vi.advanceTimersByTimeAsync(0);

        expect(results().map((result) => result.textContent)).toEqual(['Vinyl singles']);
    });
});

describe('NodePicker with options', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('searches without a label, uses custom selectors and reports the chosen node', async () => {
        vi.useFakeTimers();
        document.body.innerHTML = `
            <form data-explore-search data-url="/explore/search">
                <input type="search" data-explore-search-input>
                <ul data-explore-search-results></ul>
            </form>`;
        const root = document.querySelector<HTMLElement>('[data-explore-search]') as HTMLElement;
        const node = { id: 'n9', label: 'Work', name: 'Abbey Road' };
        const fetcher = vi.fn(async (_url: string) => ({ ok: true, json: async () => ({ nodes: [node] }) }) as Response);
        const onPick = vi.fn((_node: unknown) => undefined);
        new NodePicker(root, fetcher as unknown as typeof fetch, window, 250, {
            onPick,
            nameSelector: '[data-explore-search-input]',
            resultsSelector: '[data-explore-search-results]',
        }).bind();

        const input = root.querySelector<HTMLInputElement>('[data-explore-search-input]') as HTMLInputElement;
        input.value = 'abb';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.advanceTimersByTimeAsync(300);

        expect(String(fetcher.mock.calls[0][0])).toBe('/explore/search?q=abb');
        root.querySelector<HTMLElement>('[data-picker-result]')?.click();

        expect(onPick).toHaveBeenCalledWith(node);
    });
});
