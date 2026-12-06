import type cytoscape from 'cytoscape';
import type { GraphRenderer, Selection } from './GraphRenderer';
import type { ExploreEdge, ExploreNode } from './types';
import { displayName } from './types';

type CytoscapeFactory = typeof cytoscape;

/**
 * Draws the graph with Cytoscape.js, which is loaded through a dynamic import so it lives in its own chunk.
 */
export class CytoscapeRenderer implements GraphRenderer {
    private cy: cytoscape.Core | null = null;

    private container: HTMLElement | null = null;

    private callback: (selection: Selection) => void = () => undefined;

    /**
     * @param loader Loads the Cytoscape factory; tests pass a fake module.
     */
    constructor(private readonly loader: () => Promise<CytoscapeFactory> = () => import('cytoscape').then((module) => module.default)) {}

    /**
     * Load Cytoscape and create the drawing in the container.
     */
    async mount(container: HTMLElement): Promise<void> {
        const factory = await this.loader();
        this.container = container;
        const cy = factory({
            container,
            elements: [],
            style: [
                { selector: 'node', style: { 'background-color': 'data(color)', label: 'data(name)', color: this.cssVar('--text-primary'), 'font-size': 10 } },
                { selector: 'edge', style: { width: 1, 'line-color': this.cssVar('--border-strong'), 'target-arrow-color': this.cssVar('--border-strong'), 'target-arrow-shape': 'triangle', 'curve-style': 'bezier' } },
                { selector: ':selected', style: { 'border-width': 2, 'border-color': this.cssVar('--focus-ring') } },
                { selector: '.hidden', style: { display: 'none' } },
            ],
        });
        cy.on('tap', (event) => {
            const target = event.target;

            if (target === cy) {
                this.callback(null);

                return;
            }

            this.callback({ kind: target.isNode() ? 'node' : 'edge', id: String(target.id()) });
        });
        this.cy = cy;
    }

    /**
     * Add elements and lay the drawing out again.
     */
    async add(nodes: ExploreNode[], edges: ExploreEdge[]): Promise<void> {
        const cy = this.cy;

        if (cy === null) {
            return;
        }

        cy.add([
            ...nodes.map((node) => ({ group: 'nodes' as const, data: { id: node.id, name: displayName(node), color: this.colour(node.label) } })),
            ...edges.map((edge) => ({ group: 'edges' as const, data: { id: edge.id, source: edge.from, target: edge.to } })),
        ]);
        cy.layout({ name: 'cose', animate: false }).run();
    }

    /**
     * Remove everything and add the elements.
     */
    async replace(nodes: ExploreNode[], edges: ExploreEdge[]): Promise<void> {
        this.cy?.elements().remove();
        await this.add(nodes, edges);
    }

    /**
     * Hide the given elements and show the rest.
     */
    async setHidden(nodeIds: string[], edgeIds: string[]): Promise<void> {
        const cy = this.cy;

        if (cy === null) {
            return;
        }

        cy.elements().removeClass('hidden');
        [...nodeIds, ...edgeIds].forEach((id) => cy.getElementById(id).addClass('hidden'));
    }

    /**
     * Register the callback for taps.
     */
    onSelect(callback: (selection: Selection) => void): void {
        this.callback = callback;
    }

    /**
     * Select a node in the drawing.
     */
    async select(id: string): Promise<void> {
        const cy = this.cy;

        if (cy === null) {
            return;
        }

        cy.elements().unselect();
        cy.getElementById(id).select();
    }

    /**
     * The colour of a label from `--explore-label-{label}`, else `--explore-label-default`.
     */
    private colour(label: string): string {
        return this.cssVar(`--explore-label-${label.toLowerCase()}`) || this.cssVar('--explore-label-default');
    }

    /**
     * The computed value of a custom property on the container.
     */
    private cssVar(name: string): string {
        return this.container === null ? '' : getComputedStyle(this.container).getPropertyValue(name).trim();
    }
}
