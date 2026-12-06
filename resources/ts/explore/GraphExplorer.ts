import { NodePicker } from '../graph/NodePicker';
import { GraphModel } from './GraphModel';
import type { GraphRenderer, Selection } from './GraphRenderer';
import type { ExploreEdge, ExploreNode, GraphSlice } from './types';
import { displayName } from './types';

/**
 * Drives the graph page: loads slices from the endpoints, draws them through the renderer and keeps the filters, details, list view and search in step.
 */
export class GraphExplorer {
    private readonly model = new GraphModel();

    private selected: string | null = null;

    private ready: Promise<void> = Promise.resolve();

    private loadCount = 0;

    /**
     * @param root The `[data-graph-explorer]` element.
     * @param renderer Draws the graph.
     * @param fetcher The fetch function.
     * @param win The window, for timers.
     * @param history Where `?node=` is written.
     * @param searchDelayMs The wait after the last keystroke before searching.
     */
    constructor(
        private readonly root: HTMLElement,
        private readonly renderer: GraphRenderer,
        private readonly fetcher: typeof fetch,
        private readonly win: Window,
        private readonly history: History,
        private readonly searchDelayMs = 250,
    ) {}

    /**
     * Wire the controls, mount the renderer and draw the start neighbourhood when there is one.
     */
    bind(): void {
        this.renderer.onSelect((selection) => this.onSelect(selection));
        this.part('[data-explore-expand]')?.addEventListener('click', () => void this.expand());
        this.part('[data-explore-overview]')?.addEventListener('click', () => void this.overview());

        const search = this.part('[data-explore-search]');

        if (search !== null) {
            search.dataset.url ??= this.root.dataset.searchUrl;
            search.addEventListener('submit', (event) => event.preventDefault());
            new NodePicker(search, this.fetcher, this.win, this.searchDelayMs, {
                nameSelector: '[data-explore-search-input]',
                resultsSelector: '[data-explore-search-results]',
                onPick: (picked) => void this.restart(picked.id),
            }).bind();
        }

        const canvas = this.part('[data-explore-canvas]');
        const start = this.root.dataset.startNode ?? '';

        this.ready = (canvas === null ? Promise.resolve() : this.renderer.mount(canvas)).catch(() => this.notice('The drawing could not be loaded.'));

        if (start !== '') {
            void this.restart(start, false);
        }
    }

    /**
     * Draw only the neighbourhood of a node and select it.
     */
    private async restart(id: string, remember = true): Promise<void> {
        const slice = await this.load(this.template('neighbourhoodUrl', id));

        if (slice === null) {
            return;
        }

        this.hideNotice();
        const added = this.model.replace(slice);
        await this.renderer.replace(added.nodes, added.edges);
        this.afterChange();

        if (remember) {
            this.history.replaceState(null, '', `?node=${encodeURIComponent(id)}`);
        }

        await this.renderer.select(id);
        this.onSelect({ kind: 'node', id });
        this.notifyCut(slice, 'This node has more neighbours than are shown.');
    }

    /**
     * Add the neighbourhood of the selected node to the drawing.
     */
    private async expand(): Promise<void> {
        if (this.selected === null) {
            return;
        }

        const slice = await this.load(this.template('neighbourhoodUrl', this.selected));

        if (slice === null) {
            return;
        }

        this.hideNotice();
        const added = this.model.add(slice);
        await this.renderer.add(added.nodes, added.edges);
        this.afterChange();
        this.notifyCut(slice, 'This node has more neighbours than are shown.');
    }

    /**
     * Replace the drawing with the overview.
     */
    private async overview(): Promise<void> {
        const slice = await this.load(this.root.dataset.overviewUrl ?? '');

        if (slice === null) {
            return;
        }

        this.hideNotice();
        const added = this.model.replace(slice);
        await this.renderer.replace(added.nodes, added.edges);
        this.selected = null;
        this.afterChange();
        this.onSelect(null);
        this.notifyCut(slice, 'The drawing is limited to the best connected nodes.');
    }

    /**
     * Fetch a slice once the renderer is mounted; a failed request shows an error notice and gives null, and the answer of a load that a newer one replaced is dropped as null.
     */
    private async load(url: string): Promise<GraphSlice | null> {
        const current = ++this.loadCount;
        await this.ready;

        try {
            const response = await this.fetcher(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const slice = response.ok ? ((await response.json()) as GraphSlice) : null;

            if (current !== this.loadCount) {
                return null;
            }

            if (slice === null) {
                this.notice('The graph could not be loaded.');
            }

            return slice;
        } catch {
            if (current === this.loadCount) {
                this.notice('The graph could not be loaded.');
            }

            return null;
        }
    }

    /**
     * Show a cut notice when the slice was cut.
     */
    private notifyCut(slice: GraphSlice, message: string): void {
        if (slice.cut) {
            this.notice(message);
        }
    }

    /**
     * Rebuild the filters and the list, and hide what the filters switched off.
     */
    private afterChange(): void {
        this.renderFilters();
        this.applyFilters();
    }

    /**
     * Tell the renderer what is hidden and redraw the list.
     */
    private applyFilters(): void {
        void this.renderer.setHidden(this.model.hiddenNodeIds(), this.model.hiddenEdgeIds());
        this.renderList();
    }

    /**
     * Build a checkbox per label and relationship type present.
     */
    private renderFilters(): void {
        this.renderFilterGroup('[data-explore-labels]', this.model.labels(), (value) => this.model.isLabelHidden(value), (value, hidden) => this.model.setLabelHidden(value, hidden));
        this.renderFilterGroup('[data-explore-types]', this.model.types(), (value) => this.model.isTypeHidden(value), (value, hidden) => this.model.setTypeHidden(value, hidden));
    }

    /**
     * Rebuild one fieldset of checkboxes, keeping its legend.
     */
    private renderFilterGroup(selector: string, values: string[], isHidden: (value: string) => boolean, setHidden: (value: string, hidden: boolean) => void): void {
        const group = this.part(selector);

        if (group === null) {
            return;
        }

        group.querySelectorAll('label').forEach((label) => label.remove());

        values.forEach((value) => {
            const label = document.createElement('label');
            const box = document.createElement('input');
            box.type = 'checkbox';
            box.value = value;
            box.checked = !isHidden(value);
            box.addEventListener('change', () => {
                setHidden(value, !box.checked);
                this.applyFilters();
            });
            label.append(box, ` ${value}`);
            group.appendChild(label);
        });
    }

    /**
     * Rebuild the list view from the visible nodes and edges.
     */
    private renderList(): void {
        this.part('[data-explore-list-nodes]')?.replaceChildren(...this.model.visibleNodes().map((node) => this.nodeItem(node)));
        this.part('[data-explore-list-edges]')?.replaceChildren(...this.model.visibleEdges().map((edge) => this.edgeItem(edge)));
    }

    /**
     * A list item for a node: its label and a link to its page.
     */
    private nodeItem(node: ExploreNode): HTMLElement {
        const item = document.createElement('li');
        item.dataset.nodeId = node.id;
        const link = document.createElement('a');
        link.className = 'graph__link';
        link.href = this.pageUrl(node);
        link.textContent = displayName(node);
        const label = document.createElement('span');
        label.className = 'graph__meta';
        label.textContent = node.label;
        item.append(link, ' ', label);

        return item;
    }

    /**
     * A list item for an edge: "{from name} {TYPE} {to name}".
     */
    private edgeItem(edge: ExploreEdge): HTMLElement {
        const item = document.createElement('li');
        item.dataset.edgeId = edge.id;
        item.textContent = `${this.endName(edge.from)} ${edge.type} ${this.endName(edge.to)}`;

        return item;
    }

    /**
     * The display name of an edge end, or its id when the node is not loaded.
     */
    private endName(id: string): string {
        const node = this.model.node(id);

        return node === null ? id : displayName(node);
    }

    /**
     * React to a tap: enable expanding for a node and show the details of a node or edge; null clears both.
     */
    private onSelect(selection: Selection): void {
        const details = this.part('[data-explore-details]');
        const expand = this.part<HTMLButtonElement>('[data-explore-expand]');
        this.selected = selection?.kind === 'node' ? selection.id : null;

        if (expand !== null) {
            expand.disabled = this.selected === null;
        }

        if (details === null) {
            return;
        }

        const node = selection?.kind === 'node' ? this.model.node(selection.id) : null;
        const edge = selection?.kind === 'edge' ? this.model.edge(selection.id) : null;

        if (node !== null) {
            this.fill(details, this.nodeDetails(node));
        } else if (edge !== null) {
            this.fill(details, this.edgeDetails(edge));
        } else {
            details.replaceChildren();
            details.hidden = true;
        }
    }

    /**
     * Put rows into the details panel and show it.
     */
    private fill(details: HTMLElement, rows: HTMLElement[]): void {
        details.replaceChildren(...rows);
        details.hidden = false;
    }

    /**
     * The detail rows of a node: label, name, non-empty properties and the page link.
     */
    private nodeDetails(node: ExploreNode): HTMLElement[] {
        const rows = [this.row('Kind', node.label), this.row('Name', displayName(node))];

        Object.entries(node.details).forEach(([key, value]) => {
            if (value !== null && value !== '') {
                rows.push(this.row(key, String(value)));
            }
        });
        rows.push(this.link('Open page', this.pageUrl(node)));

        return rows;
    }

    /**
     * The detail rows of an edge: type, valid from, valid to when set, origin and the source note link when present.
     */
    private edgeDetails(edge: ExploreEdge): HTMLElement[] {
        const rows = [this.row('Relationship', edge.type)];

        if (edge.valid_from !== null) {
            rows.push(this.row('Valid from', edge.valid_from));
        }

        if (edge.valid_to !== null) {
            rows.push(this.row('Valid to', edge.valid_to));
        }

        rows.push(this.row('Origin', edge.origin));

        if (edge.source_note_id !== null) {
            rows.push(this.link('Source note', this.template('noteUrl', edge.source_note_id)));
        }

        return rows;
    }

    /**
     * A paragraph "{name}: {value}".
     */
    private row(name: string, value: string): HTMLElement {
        const row = document.createElement('p');
        row.textContent = `${name}: ${value}`;

        return row;
    }

    /**
     * A paragraph holding a link.
     */
    private link(text: string, href: string): HTMLElement {
        const row = document.createElement('p');
        const link = document.createElement('a');
        link.href = href;
        link.textContent = text;
        row.appendChild(link);

        return row;
    }

    /**
     * The page of a node: the person page for a Person, the graph page at that node for every other kind.
     */
    private pageUrl(node: ExploreNode): string {
        return this.template(node.label === 'Person' ? 'nodePageUrl' : 'exploreUrl', node.id);
    }

    /**
     * Fill the `__ID__` placeholder of a URL template data attribute with an encoded id.
     */
    private template(key: 'neighbourhoodUrl' | 'nodePageUrl' | 'exploreUrl' | 'noteUrl', id: string): string {
        return (this.root.dataset[key] ?? '').replace('__ID__', encodeURIComponent(id));
    }

    /**
     * Show a message in the notice element.
     */
    private notice(message: string): void {
        const notice = this.part('[data-explore-notice]');

        if (notice !== null) {
            notice.textContent = message;
            notice.hidden = false;
        }
    }

    /**
     * Hide the notice element.
     */
    private hideNotice(): void {
        const notice = this.part('[data-explore-notice]');

        if (notice !== null) {
            notice.textContent = '';
            notice.hidden = true;
        }
    }

    /**
     * An element of the page by selector.
     */
    private part<T extends HTMLElement = HTMLElement>(selector: string): T | null {
        return this.root.querySelector<T>(selector);
    }
}
