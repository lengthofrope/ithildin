import { beforeEach, describe, expect, it, vi } from 'vitest';
import { CytoscapeRenderer } from '../../../resources/ts/explore/CytoscapeRenderer';

type Handler = (event: { target: unknown }) => void;

const makeFake = () => {
    const handlers: Record<string, Handler> = {};
    const added: Array<{ group: string; data: Record<string, string> }> = [];
    const classes = new Map<string, Set<string>>();
    const cy: Record<string, unknown> = {};
    const element = (id: string) => ({
        addClass: (name: string) => { (classes.get(id) ?? classes.set(id, new Set()).get(id))?.add(name); },
        select: vi.fn(),
    });
    Object.assign(cy, {
        on: (_event: string, handler: Handler) => { handlers.tap = handler; },
        add: (elements: typeof added) => { added.push(...elements); },
        layout: vi.fn(() => ({ run: vi.fn() })),
        elements: () => ({ remove: vi.fn(() => { added.length = 0; }), removeClass: () => classes.clear(), unselect: vi.fn() }),
        getElementById: (id: string) => element(id),
    });
    const factory = vi.fn(() => cy);

    return { cy, factory, handlers, added, classes };
};

describe('CytoscapeRenderer', () => {
    let container: HTMLElement;

    beforeEach(() => {
        document.body.innerHTML = '<div id="canvas"></div>';
        container = document.getElementById('canvas') as HTMLElement;
        container.style.setProperty('--explore-label-person', '#112233');
        container.style.setProperty('--explore-label-default', '#999999');
    });

    it('loads cytoscape through the loader and colours nodes from the label property with a default fallback', async () => {
        const fake = makeFake();
        const renderer = new CytoscapeRenderer(async () => fake.factory as never);
        await renderer.mount(container);

        await renderer.add(
            [
                { id: 'a', label: 'Person', name: 'Ann', details: {} },
                { id: 'b', label: 'Unknown', name: 'Bob', details: {} },
            ],
            [{ id: 'e1', type: 'KNOWS', from: 'a', to: 'b', origin: 'user', valid_from: null, valid_to: null, source_note_id: null }],
        );

        expect(fake.factory).toHaveBeenCalledTimes(1);
        expect(fake.added.find((e) => e.data.id === 'a')?.data.color).toBe('#112233');
        expect(fake.added.find((e) => e.data.id === 'b')?.data.color).toBe('#999999');
        expect(fake.added.find((e) => e.data.id === 'e1')?.data).toMatchObject({ source: 'a', target: 'b' });
    });

    it('reports taps on nodes, edges and the empty canvas through onSelect', async () => {
        const fake = makeFake();
        const renderer = new CytoscapeRenderer(async () => fake.factory as never);
        const selected = vi.fn((_selection: unknown) => undefined);
        renderer.onSelect(selected);
        await renderer.mount(container);

        fake.handlers.tap({ target: { isNode: () => true, id: () => 'a' } });
        fake.handlers.tap({ target: { isNode: () => false, id: () => 'e1' } });
        fake.handlers.tap({ target: fake.cy });

        expect(selected.mock.calls.map((call) => call[0])).toEqual([{ kind: 'node', id: 'a' }, { kind: 'edge', id: 'e1' }, null]);
    });

    it('marks hidden elements with a class and clears it for the others', async () => {
        const fake = makeFake();
        const renderer = new CytoscapeRenderer(async () => fake.factory as never);
        await renderer.mount(container);

        await renderer.setHidden(['a'], ['e1']);

        expect([...fake.classes.keys()].sort()).toEqual(['a', 'e1']);

        await renderer.setHidden([], []);

        expect(fake.classes.size).toBe(0);
    });
});
