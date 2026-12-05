type PickerNode = { id: string; label: string; name: string };

/**
 * Searches the visible nodes of a kind while the user types and lets them pick one: the picked id goes into a hidden input, the name into the text input;
 * typing again forgets the id, so the typed name stands for a new node.
 */
export class NodePicker {
    private timer: number | null = null;

    private searchCount = 0;

    /**
     * @param root The element carrying `data-url` and either `data-label` or `data-label-source` (a selector of the element holding the label); it holds
     * `[data-picker-name]`, `[data-picker-id]` and `[data-picker-results]`.
     * @param fetcher The fetch function.
     * @param win The window, for timers.
     * @param delayMs The time to wait after the last keystroke before searching.
     */
    constructor(
        private readonly root: HTMLElement,
        private readonly fetcher: typeof fetch,
        private readonly win: Window,
        private readonly delayMs = 250,
    ) {}

    /**
     * Listen to the typing, to the choice from the list and to a change of the kind, which makes a picked node of the old kind meaningless.
     */
    bind(): void {
        this.input('name')?.addEventListener('input', () => this.onInput());
        this.list()?.addEventListener('click', (event) => this.onPick(event));
        this.labelSource()?.addEventListener('change', () => this.forgetPick());
    }

    /**
     * Forget the picked node and its results.
     */
    private forgetPick(): void {
        const id = this.input('id');

        if (id !== null) {
            id.value = '';
        }

        this.show([]);
    }

    /**
     * Forget the picked node and search again once the user stops typing.
     */
    private onInput(): void {
        const id = this.input('id');

        if (id !== null) {
            id.value = '';
        }

        if (this.timer !== null) {
            this.win.clearTimeout(this.timer);
        }

        this.timer = this.win.setTimeout(() => void this.search(), this.delayMs);
    }

    /**
     * Fetch the nodes matching the typed text; an empty text or a failed request leaves the list empty, and the answer of a search that a newer one replaced is dropped.
     */
    private async search(): Promise<void> {
        const text = (this.input('name')?.value ?? '').trim();
        const current = ++this.searchCount;
        this.show([]);

        if (text === '') {
            return;
        }

        const query = new URLSearchParams({ label: this.label(), q: text });

        try {
            const response = await this.fetcher(`${this.root.dataset.url ?? ''}?${query.toString()}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                return;
            }

            const nodes = ((await response.json()) as { nodes: PickerNode[] }).nodes;

            if (current === this.searchCount) {
                this.show(nodes);
            }
        } catch {
            if (current === this.searchCount) {
                this.show([]);
            }
        }
    }

    /**
     * The kind to search: the fixed label, or the current value of the element the label source selector points to.
     */
    private label(): string {
        const source = this.labelSource();

        return source !== null ? source.value : (this.root.dataset.label ?? '');
    }

    /**
     * The element the label source selector points to, or null when the picker has a fixed label.
     */
    private labelSource(): HTMLSelectElement | null {
        const source = this.root.dataset.labelSource;

        return source !== undefined ? document.querySelector<HTMLSelectElement>(source) : null;
    }

    /**
     * Fill the id and name inputs from the clicked result and empty the list.
     */
    private onPick(event: Event): void {
        const result = event.target instanceof Element ? event.target.closest<HTMLElement>('[data-picker-result]') : null;

        if (result === null) {
            return;
        }

        const id = this.input('id');
        const name = this.input('name');

        if (id !== null && name !== null) {
            id.value = result.dataset.id ?? '';
            name.value = result.textContent ?? '';
        }

        this.show([]);
    }

    /**
     * Replace the list with a button per node.
     */
    private show(nodes: PickerNode[]): void {
        const list = this.list();

        if (list === null) {
            return;
        }

        list.replaceChildren(
            ...nodes.map((node) => {
                const item = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.pickerResult = '';
                button.dataset.id = node.id;
                button.textContent = node.name;
                item.appendChild(button);

                return item;
            }),
        );
    }

    /**
     * The name or id input of the picker.
     */
    private input(kind: 'name' | 'id'): HTMLInputElement | null {
        return this.root.querySelector<HTMLInputElement>(`[data-picker-${kind}]`);
    }

    /**
     * The element the results are listed in.
     */
    private list(): HTMLElement | null {
        return this.root.querySelector<HTMLElement>('[data-picker-results]');
    }
}
