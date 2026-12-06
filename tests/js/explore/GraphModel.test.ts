import { describe, expect, it } from 'vitest';
import { GraphModel } from '../../../resources/ts/explore/GraphModel';
import type { ExploreEdge, ExploreNode, GraphSlice } from '../../../resources/ts/explore/types';

const node = (id: string, label = 'Person'): ExploreNode => ({ id, label, name: id, details: {} });
const edge = (id: string, from: string, to: string, type = 'OWNS'): ExploreEdge => ({
    id, type, from, to, origin: 'user', valid_from: null, valid_to: null, source_note_id: null,
});
const slice = (nodes: ExploreNode[], edges: ExploreEdge[]): GraphSlice => ({ node: null, nodes, edges, cut: false });

describe('GraphModel', () => {
    it('adds nodes and edges once by id and returns only the new ones', () => {
        const model = new GraphModel();
        model.add(slice([node('a'), node('b')], [edge('e1', 'a', 'b')]));

        const added = model.add(slice([node('b'), node('c')], [edge('e1', 'a', 'b'), edge('e2', 'b', 'c')]));

        expect(added.nodes.map((n) => n.id)).toEqual(['c']);
        expect(added.edges.map((e) => e.id)).toEqual(['e2']);
        expect(model.nodes().map((n) => n.id)).toEqual(['a', 'b', 'c']);
        expect(model.edges()).toHaveLength(2);
    });

    it('drops what was drawn before on replace', () => {
        const model = new GraphModel();
        model.add(slice([node('a')], []));

        const added = model.replace(slice([node('x')], []));

        expect(added.nodes.map((n) => n.id)).toEqual(['x']);
        expect(model.nodes().map((n) => n.id)).toEqual(['x']);
    });

    it('lists the labels and types present, sorted', () => {
        const model = new GraphModel();
        model.add(slice([node('a', 'Work'), node('b', 'Person')], [edge('e1', 'a', 'b', 'OWNS'), edge('e2', 'b', 'a', 'CREATED')]));

        expect(model.labels()).toEqual(['Person', 'Work']);
        expect(model.types()).toEqual(['CREATED', 'OWNS']);
    });

    it('hides an edge when its type or either end label is hidden', () => {
        const model = new GraphModel();
        model.add(slice([node('a', 'Work'), node('b', 'Person'), node('c', 'Person')], [edge('e1', 'a', 'b'), edge('e2', 'b', 'c', 'KNOWS')]));

        model.setLabelHidden('Work', true);
        expect(model.visibleNodes().map((n) => n.id)).toEqual(['b', 'c']);
        expect(model.visibleEdges().map((e) => e.id)).toEqual(['e2']);

        model.setLabelHidden('Work', false);
        model.setTypeHidden('KNOWS', true);
        expect(model.visibleEdges().map((e) => e.id)).toEqual(['e1']);
        expect(model.hiddenEdgeIds()).toEqual(['e2']);

        model.setTypeHidden('KNOWS', false);
        expect(model.visibleEdges()).toHaveLength(2);
        expect(model.isLabelHidden('Work')).toBe(false);
    });

    it('finds a node and an edge by id', () => {
        const model = new GraphModel();
        model.add(slice([node('a')], [edge('e1', 'a', 'a')]));

        expect(model.node('a')?.id).toBe('a');
        expect(model.edge('e1')?.id).toBe('e1');
        expect(model.node('zz')).toBeNull();
    });
});
