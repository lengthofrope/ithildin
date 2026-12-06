import type { ExploreEdge, ExploreNode } from './types';

export type Selection = { kind: 'node' | 'edge'; id: string } | null;

/**
 * What the explorer draws through; the Cytoscape implementation loads its library on first use, so every method answers asynchronously.
 */
export interface GraphRenderer {
    /**
     * Prepare the drawing inside the container.
     */
    mount(container: HTMLElement): Promise<void>;

    /**
     * Draw nodes and edges next to what is drawn.
     */
    add(nodes: ExploreNode[], edges: ExploreEdge[]): Promise<void>;

    /**
     * Remove everything drawn and draw the nodes and edges.
     */
    replace(nodes: ExploreNode[], edges: ExploreEdge[]): Promise<void>;

    /**
     * Hide exactly these nodes and edges and show the others.
     */
    setHidden(nodeIds: string[], edgeIds: string[]): Promise<void>;

    /**
     * Report a tap on a node or edge, or on the empty canvas (null).
     */
    onSelect(callback: (selection: Selection) => void): void;

    /**
     * Mark a node as selected.
     */
    select(id: string): Promise<void>;
}
