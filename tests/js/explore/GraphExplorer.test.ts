import { beforeEach, describe, expect, it, vi } from 'vitest';
import { GraphExplorer } from '../../../resources/ts/explore/GraphExplorer';
import type { GraphRenderer, Selection } from '../../../resources/ts/explore/GraphRenderer';
import type { ExploreEdge, ExploreNode, GraphSlice } from '../../../resources/ts/explore/types';

const node = (id: string, label = 'Person', details: Record<string, unknown> = {}): ExploreNode => ({ id, label, name: `Name ${id}`, details });
const edge = (id: string, from: string, to: string, extra: Partial<ExploreEdge> = {}): ExploreEdge => ({
    id, type: 'OWNS', from, to, origin: 'user', valid_from: '2024-01-01T00:00:00Z', valid_to: null, source_note_id: null, ...extra,
});
const slice = (nodes: ExploreNode[], edges: ExploreEdge[], cut = false): GraphSlice => ({ node: nodes[0] ?? null, nodes, edges, cut });

class FakeRenderer implements GraphRenderer {
    mounted = false;
    added: Array<{ nodes: string[]; edges: string[] }> = [];
    replaced: Array<{ nodes: string[]; edges: string[] }> = [];
    hidden: { nodes: string[]; edges: string[] } = { nodes: [], edges: [] };
    selectedId: string | null = null;
    callback: (selection: Selection) => void = () => undefined;
    async mount(): Promise<void> { this.mounted = true; }
    async add(nodes: ExploreNode[], edges: ExploreEdge[]): Promise<void> { this.added.push({ nodes: nodes.map((n) => n.id), edges: edges.map((e) => e.id) }); }
    async replace(nodes: ExploreNode[], edges: ExploreEdge[]): Promise<void> { this.replaced.push({ nodes: nodes.map((n) => n.id), edges: edges.map((e) => e.id) }); }
    async setHidden(nodes: string[], edges: string[]): Promise<void> { this.hidden = { nodes, edges }; }
    onSelect(callback: (selection: Selection) => void): void { this.callback = callback; }
    async select(id: string): Promise<void> { this.selectedId = id; }
}

const html = (start: string) => `
<section data-graph-explorer
  data-neighbourhood-url="/explore/neighbourhood/__ID__"
  data-overview-url="/explore/overview"
  data-search-url="/explore/search"
  data-node-page-url="/graph/people/__ID__"
  data-explore-url="/explore?node=__ID__"
  data-note-url="/notes/__ID__"
  data-start-node="${start}">
  <form data-explore-search><input type="search" data-explore-search-input><ul data-explore-search-results></ul></form>
  <button type="button" data-explore-overview>Whole graph</button>
  <button type="button" data-explore-expand disabled>Show neighbours</button>
  <p data-explore-notice hidden></p>
  <fieldset data-explore-labels><legend>Kinds</legend></fieldset>
  <fieldset data-explore-types><legend>Relationships</legend></fieldset>
  <div data-explore-canvas></div>
  <aside data-explore-details hidden></aside>
  <details data-explore-list><ul data-explore-list-nodes></ul><ul data-explore-list-edges></ul></details>
</section>`;

const flush = async (): Promise<void> => {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
};

describe('GraphExplorer', () => {
    let renderer: FakeRenderer;
    let answers: Record<string, GraphSlice | number>;
    let fetcher: ReturnType<typeof vi.fn>;
    let root: HTMLElement;

    const q = <T extends Element = HTMLElement>(selector: string): T => root.querySelector<T>(selector) as T;
    const start = async (startNode: string): Promise<void> => {
        document.body.innerHTML = html(startNode);
        root = document.querySelector<HTMLElement>('[data-graph-explorer]') as HTMLElement;
        const history = { replaceState: vi.fn() };
        new GraphExplorer(root, renderer, fetcher as unknown as typeof fetch, window, history as unknown as History).bind();
        await flush();
    };

    beforeEach(() => {
        renderer = new FakeRenderer();
        answers = {
            '/explore/neighbourhood/a': slice([node('a'), node('b', 'Work')], [edge('e1', 'a', 'b')]),
            '/explore/neighbourhood/b': slice([node('b', 'Work'), node('c')], [edge('e2', 'b', 'c', { type: 'KNOWS', source_note_id: '42' })], true),
            '/explore/overview': slice([node('x'), node('y')], [edge('e9', 'x', 'y')], true),
        };
        fetcher = vi.fn(async (url: string) => {
            const answer = answers[url];

            if (typeof answer === 'number' || answer === undefined) {
                return { ok: false, status: 500, json: async () => ({}) } as Response;
            }

            return { ok: true, status: 200, json: async () => answer } as Response;
        });
    });

    it('loads and draws the start neighbourhood', async () => {
        await start('a');

        expect(renderer.mounted).toBe(true);
        expect(fetcher).toHaveBeenCalledWith('/explore/neighbourhood/a', expect.anything());
        expect(renderer.replaced).toEqual([{ nodes: ['a', 'b'], edges: ['e1'] }]);
    });

    it('draws nothing and fetches nothing without a start node', async () => {
        await start('');

        expect(fetcher).not.toHaveBeenCalled();
        expect(renderer.replaced).toEqual([]);
    });

    it('enables Show neighbours on a selected node and adds only what is new, showing the cut notice', async () => {
        await start('');
        expect(q<HTMLButtonElement>('[data-explore-expand]').disabled).toBe(true);
        await start('a');
        renderer.callback(null);
        expect(q<HTMLButtonElement>('[data-explore-expand]').disabled).toBe(true);

        renderer.callback({ kind: 'node', id: 'b' });
        expect(q<HTMLButtonElement>('[data-explore-expand]').disabled).toBe(false);

        q('[data-explore-expand]').click();
        await flush();

        expect(renderer.added).toEqual([{ nodes: ['c'], edges: ['e2'] }]);
        expect(q('[data-explore-notice]').hidden).toBe(false);
        expect(q('[data-explore-notice]').textContent).toContain('more');
    });

    it('shows an error notice and keeps the drawing when a request fails', async () => {
        await start('a');
        renderer.callback({ kind: 'node', id: 'zz' });
        q('[data-explore-expand]').click();
        await flush();

        expect(q('[data-explore-notice]').hidden).toBe(false);
        expect(renderer.added).toEqual([]);
        expect(q('[data-explore-list-nodes]').children).toHaveLength(2);
    });

    it('replaces the drawing with the overview and says it is limited when cut', async () => {
        await start('a');

        q('[data-explore-overview]').click();
        await flush();

        expect(renderer.replaced.at(-1)).toEqual({ nodes: ['x', 'y'], edges: ['e9'] });
        expect(q('[data-explore-notice]').textContent).toContain('best connected');
    });

    it('lists the labels and types and hides and shows them in the renderer and the list', async () => {
        await start('a');
        const boxes = Array.from(root.querySelectorAll<HTMLInputElement>('[data-explore-labels] input'));
        expect(boxes.map((b) => b.value)).toEqual(['Person', 'Work']);
        expect(root.querySelectorAll('[data-explore-types] input')).toHaveLength(1);

        const work = boxes[1];
        work.checked = false;
        work.dispatchEvent(new Event('change', { bubbles: true }));
        await flush();

        expect(renderer.hidden).toEqual({ nodes: ['b'], edges: ['e1'] });
        expect(Array.from(root.querySelectorAll('[data-explore-list-nodes] li')).map((li) => (li as HTMLElement).dataset.nodeId)).toEqual(['a']);
        expect(root.querySelectorAll('[data-explore-list-edges] li')).toHaveLength(0);

        const again = root.querySelectorAll<HTMLInputElement>('[data-explore-labels] input')[1];
        again.checked = true;
        again.dispatchEvent(new Event('change', { bubbles: true }));
        await flush();

        expect(renderer.hidden).toEqual({ nodes: [], edges: [] });
        expect(root.querySelectorAll('[data-explore-list-edges] li')).toHaveLength(1);
    });

    it('shows node details with a page link and escapes names', async () => {
        answers['/explore/neighbourhood/a'] = slice([{ ...node('a', 'Person', { birth_year: 1980 }), name: '<b>x</b>' }], []);
        await start('a');

        renderer.callback({ kind: 'node', id: 'a' });

        const details = q('[data-explore-details]');
        expect(details.hidden).toBe(false);
        expect(details.textContent).toContain('Person');
        expect(details.textContent).toContain('<b>x</b>');
        expect(details.textContent).toContain('1980');
        expect(details.querySelector('b')).toBeNull();
        expect(details.querySelector('a')?.getAttribute('href')).toBe('/graph/people/a');
    });

    it('links a node that is not a person to the graph page in the details and the list', async () => {
        await start('a');

        renderer.callback({ kind: 'node', id: 'b' });

        expect(q('[data-explore-details] a').getAttribute('href')).toBe('/explore?node=b');
        expect(q('[data-node-id="b"] a').getAttribute('href')).toBe('/explore?node=b');
        expect(q('[data-node-id="a"] a').getAttribute('href')).toBe('/graph/people/a');
    });

    it('renders list rows with the same link and label markup as the server', async () => {
        await start('a');

        expect(q('[data-node-id="b"] a').className).toBe('graph__link');
        expect(q('[data-node-id="b"] span.graph__meta').textContent).toBe('Work');
    });

    it('falls back to the id for a node without a name in the list, the edges and the details', async () => {
        answers['/explore/neighbourhood/a'] = slice([{ ...node('a'), name: null }, node('b')], [edge('e1', 'a', 'b')]);
        await start('a');

        expect(q('[data-explore-list-nodes] li a').textContent).toBe('a');
        expect(q('[data-explore-list-edges] li').textContent).toContain('a OWNS Name b');

        renderer.callback({ kind: 'node', id: 'a' });

        expect(q('[data-explore-details]').textContent).toContain('Name: a');
    });

    it('shows edge details with valid to only when set and a note link when present', async () => {
        await start('a');
        renderer.callback({ kind: 'node', id: 'b' });
        q('[data-explore-expand]').click();
        await flush();

        renderer.callback({ kind: 'edge', id: 'e1' });
        expect(q('[data-explore-details]').textContent).toContain('OWNS');
        expect(q('[data-explore-details]').textContent).not.toContain('Valid to');
        expect(q('[data-explore-details] a')).toBeNull();

        renderer.callback({ kind: 'edge', id: 'e2' });
        expect(q('[data-explore-details] a').getAttribute('href')).toBe('/notes/42');
    });

    it('hides the details when the canvas is tapped', async () => {
        await start('a');
        renderer.callback({ kind: 'node', id: 'a' });
        renderer.callback(null);

        expect(q('[data-explore-details]').hidden).toBe(true);
        expect(q<HTMLButtonElement>('[data-explore-expand]').disabled).toBe(true);
    });

    it('lists the drawn nodes and edges and follows additions', async () => {
        await start('a');
        expect(q('[data-explore-list-edges]').textContent).toContain('Name a OWNS Name b');
        expect(q('[data-explore-list-nodes] a').getAttribute('href')).toBe('/graph/people/a');

        renderer.callback({ kind: 'node', id: 'b' });
        q('[data-explore-expand]').click();
        await flush();

        expect(q('[data-explore-list-nodes]').children).toHaveLength(3);
        expect(q('[data-explore-list-edges]').children).toHaveLength(2);
    });

    it('restarts the drawing at a chosen search result and sets the node in the address', async () => {
        vi.useFakeTimers();
        answers['/explore/search?q=nam'] = { nodes: [{ id: 'a', label: 'Person', name: 'Name a' }] } as unknown as GraphSlice;
        document.body.innerHTML = html('');
        root = document.querySelector<HTMLElement>('[data-graph-explorer]') as HTMLElement;
        const history = { replaceState: vi.fn() };
        new GraphExplorer(root, renderer, fetcher as unknown as typeof fetch, window, history as unknown as History, 10).bind();

        const input = q<HTMLInputElement>('[data-explore-search-input]');
        input.value = 'nam';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        await vi.advanceTimersByTimeAsync(20);
        vi.useRealTimers();
        q('[data-picker-result]').click();
        await flush();

        expect(renderer.replaced.at(-1)).toEqual({ nodes: ['a', 'b'], edges: ['e1'] });
        expect(history.replaceState).toHaveBeenCalledWith(null, '', '?node=a');
        expect(renderer.selectedId).toBe('a');
    });
    it('does not submit the search form on Enter', async () => {
        await start('');
        const submit = new Event('submit', { bubbles: true, cancelable: true });
        q('[data-explore-search]').dispatchEvent(submit);

        expect(submit.defaultPrevented).toBe(true);
    });

    it('drops the answer of a load that a newer one replaced', async () => {
        await start('a');
        let release: (value: Response) => void = () => undefined;
        fetcher.mockImplementationOnce(() => new Promise<Response>((resolve) => { release = resolve; }));
        renderer.callback({ kind: 'node', id: 'b' });
        q('[data-explore-expand]').click();
        await flush();
        q('[data-explore-overview]').click();
        await flush();

        release({ ok: true, status: 200, json: async () => answers['/explore/neighbourhood/b'] } as Response);
        await flush();

        expect(renderer.added).toEqual([]);
        expect(renderer.replaced.at(-1)).toEqual({ nodes: ['x', 'y'], edges: ['e9'] });
    });

    it('waits for the renderer to mount before drawing', async () => {
        let mounted: () => void = () => undefined;
        renderer.mount = () => new Promise<void>((resolve) => { mounted = () => { renderer.mounted = true; resolve(); }; });
        renderer.replace = async (nodes: ExploreNode[], edges: ExploreEdge[]) => {
            expect(renderer.mounted).toBe(true);
            renderer.replaced.push({ nodes: nodes.map((n) => n.id), edges: edges.map((e) => e.id) });
        };
        await start('');
        q('[data-explore-overview]').click();
        await flush();
        expect(renderer.replaced).toEqual([]);

        mounted();
        await flush();

        expect(renderer.replaced).toEqual([{ nodes: ['x', 'y'], edges: ['e9'] }]);
    });

    it('shows a notice when the renderer cannot be loaded', async () => {
        renderer.mount = async () => { throw new Error('chunk failed'); };
        await start('');

        expect(q('[data-explore-notice]').hidden).toBe(false);
    });
});
