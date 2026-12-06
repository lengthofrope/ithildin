import type { ExploreEdge, ExploreNode, GraphSlice } from './types';

/**
 * Holds the nodes and edges that are drawn, by id, and the labels and relationship types the user switched off.
 */
export class GraphModel {
    private readonly nodeMap = new Map<string, ExploreNode>();

    private readonly edgeMap = new Map<string, ExploreEdge>();

    private readonly hiddenLabels = new Set<string>();

    private readonly hiddenTypes = new Set<string>();

    /**
     * Add the nodes and edges that are not drawn yet.
     *
     * @returns Only what was new.
     */
    add(slice: Pick<GraphSlice, 'nodes' | 'edges'>): { nodes: ExploreNode[]; edges: ExploreEdge[] } {
        const nodes = slice.nodes.filter((node) => !this.nodeMap.has(node.id));
        const edges = slice.edges.filter((edge) => !this.edgeMap.has(edge.id));
        nodes.forEach((node) => this.nodeMap.set(node.id, node));
        edges.forEach((edge) => this.edgeMap.set(edge.id, edge));

        return { nodes, edges };
    }

    /**
     * Forget everything drawn before and add the slice.
     */
    replace(slice: Pick<GraphSlice, 'nodes' | 'edges'>): { nodes: ExploreNode[]; edges: ExploreEdge[] } {
        this.nodeMap.clear();
        this.edgeMap.clear();

        return this.add(slice);
    }

    /**
     * Every drawn node.
     */
    nodes(): ExploreNode[] {
        return [...this.nodeMap.values()];
    }

    /**
     * Every drawn edge.
     */
    edges(): ExploreEdge[] {
        return [...this.edgeMap.values()];
    }

    /**
     * A drawn node by id, or null.
     */
    node(id: string): ExploreNode | null {
        return this.nodeMap.get(id) ?? null;
    }

    /**
     * A drawn edge by id, or null.
     */
    edge(id: string): ExploreEdge | null {
        return this.edgeMap.get(id) ?? null;
    }

    /**
     * The labels present in the drawing, sorted.
     */
    labels(): string[] {
        return [...new Set(this.nodes().map((node) => node.label))].sort();
    }

    /**
     * The relationship types present in the drawing, sorted.
     */
    types(): string[] {
        return [...new Set(this.edges().map((edge) => edge.type))].sort();
    }

    /**
     * Hide or show the nodes of a label.
     */
    setLabelHidden(label: string, hidden: boolean): void {
        this.toggle(this.hiddenLabels, label, hidden);
    }

    /**
     * Hide or show the edges of a type.
     */
    setTypeHidden(type: string, hidden: boolean): void {
        this.toggle(this.hiddenTypes, type, hidden);
    }

    /**
     * Whether the label is switched off.
     */
    isLabelHidden(label: string): boolean {
        return this.hiddenLabels.has(label);
    }

    /**
     * Whether the type is switched off.
     */
    isTypeHidden(type: string): boolean {
        return this.hiddenTypes.has(type);
    }

    /**
     * The nodes whose label is not switched off.
     */
    visibleNodes(): ExploreNode[] {
        return this.nodes().filter((node) => !this.hiddenLabels.has(node.label));
    }

    /**
     * The edges whose type is not switched off and whose ends are both visible.
     */
    visibleEdges(): ExploreEdge[] {
        return this.edges().filter((edge) => !this.isEdgeHidden(edge));
    }

    /**
     * The ids of the nodes that are hidden.
     */
    hiddenNodeIds(): string[] {
        return this.nodes().filter((node) => this.hiddenLabels.has(node.label)).map((node) => node.id);
    }

    /**
     * The ids of the edges that are hidden.
     */
    hiddenEdgeIds(): string[] {
        return this.edges().filter((edge) => this.isEdgeHidden(edge)).map((edge) => edge.id);
    }

    /**
     * Whether the edge's type or one of its ends is hidden.
     */
    private isEdgeHidden(edge: ExploreEdge): boolean {
        const from = this.nodeMap.get(edge.from);
        const to = this.nodeMap.get(edge.to);

        return this.hiddenTypes.has(edge.type)
            || (from !== undefined && this.hiddenLabels.has(from.label))
            || (to !== undefined && this.hiddenLabels.has(to.label));
    }

    /**
     * Add or remove a value from a set.
     */
    private toggle(set: Set<string>, value: string, hidden: boolean): void {
        if (hidden) {
            set.add(value);
        } else {
            set.delete(value);
        }
    }
}
