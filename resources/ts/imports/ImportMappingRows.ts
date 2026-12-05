type Endpoints = Record<string, Array<[string, string]>>;

/**
 * Makes the import mapping form dynamic: adds and removes edge and fixed node rows from templates, shows the external id source only for
 * external id targets, and offers only the relations the ontology allows between the chosen kinds.
 */
export class ImportMappingRows {
    private static readonly EXTERNAL_IDS = '.external_ids';
    private static readonly INDEX = '__INDEX__';

    private readonly endpoints: Endpoints;

    /**
     * @param root The form element carrying `data-endpoints`, a JSON object of relationship type to its allowed `[from, to]` kind pairs.
     * @param onRowAdded Called with every row added from a template, to bind the behaviour its elements need such as node pickers.
     */
    constructor(
        private readonly root: HTMLElement,
        private readonly onRowAdded: (row: HTMLElement) => void = () => undefined,
    ) {
        this.endpoints = JSON.parse(root.dataset.endpoints ?? '{}') as Endpoints;
    }

    /**
     * Listen for clicks and changes inside the form and filter the relations of the rows it already holds.
     */
    bind(): void {
        this.root.addEventListener('click', (event) => this.onClick(event));
        this.root.addEventListener('change', (event) => this.onChange(event));
        this.root.querySelectorAll<HTMLElement>('[data-row]').forEach((row) => this.filterRelations(row));
    }

    /**
     * Add a row from the template of a group or remove the row of a remove button.
     */
    private onClick(event: Event): void {
        const target = event.target instanceof Element ? event.target : null;
        const add = target?.closest<HTMLElement>('[data-add-row]');
        const remove = target?.closest<HTMLElement>('[data-remove-row]');

        if (add !== null && add !== undefined) {
            this.addRow(add.dataset.addRow ?? '');
        } else if (remove !== null && remove !== undefined) {
            remove.closest('[data-row]')?.remove();
        }
    }

    /**
     * React to a changed column target or a changed kind or direction of a row.
     */
    private onChange(event: Event): void {
        const target = event.target instanceof Element ? event.target : null;

        if (target?.matches('[data-target]')) {
            this.toggleSource(target as HTMLSelectElement);
        }

        const row = target?.closest<HTMLElement>('[data-row]');

        if (row !== null && row !== undefined && target?.matches('[data-from], [data-to], [data-direction]')) {
            this.filterRelations(row);
        }
    }

    /**
     * Append a row of the group's template, numbered one above the highest index the group ever used.
     */
    private addRow(name: string): void {
        const group = this.root.querySelector<HTMLElement>(`[data-rows="${name}"]`);
        const template = this.root.querySelector<HTMLTemplateElement>(`template[data-row-template="${name}"]`);

        if (group === null || template === null) {
            return;
        }

        const next = Math.max(Number(group.dataset.nextIndex ?? 0), ...Array.from(group.querySelectorAll<HTMLElement>('[data-row]')).map((row) => Number(row.dataset.index) + 1));
        group.dataset.nextIndex = String(next + 1);
        const holder = document.createElement('div');
        holder.innerHTML = template.innerHTML.split(ImportMappingRows.INDEX).join(String(next));
        const row = holder.firstElementChild as HTMLElement;
        group.appendChild(row);
        this.filterRelations(row);
        this.onRowAdded(row);
    }

    /**
     * Show the source field of a column row only when its target is an external id.
     */
    private toggleSource(select: HTMLSelectElement): void {
        const field = select.closest('[data-column-row]')?.querySelector<HTMLElement>('[data-source-field]');

        if (field !== null && field !== undefined) {
            field.hidden = !select.value.endsWith(ImportMappingRows.EXTERNAL_IDS);
        }
    }

    /**
     * Hide the relation options the ontology does not allow between the row's kinds, and clear a chosen relation that is no longer allowed.
     */
    private filterRelations(row: HTMLElement): void {
        const relation = row.querySelector<HTMLSelectElement>('[data-relation]');

        if (relation === null) {
            return;
        }

        let from = row.querySelector<HTMLSelectElement>('[data-from]')?.value ?? '';
        let to = row.querySelector<HTMLSelectElement>('[data-to]')?.value ?? '';

        if (row.querySelector<HTMLSelectElement>('[data-direction]')?.value === 'in') {
            [from, to] = [to, from];
        }

        Array.from(relation.options).forEach((option) => {
            const allowed = option.value === '' || this.allows(option.value, from, to);
            option.hidden = !allowed;
            option.disabled = !allowed;
        });

        if (relation.selectedOptions[0]?.hidden) {
            relation.value = '';
        }
    }

    /**
     * Whether the type allows the kinds; a kind that is not chosen yet allows anything.
     */
    private allows(type: string, from: string, to: string): boolean {
        return (this.endpoints[type] ?? []).some(([allowedFrom, allowedTo]) => (from === '' || from === allowedFrom) && (to === '' || to === allowedTo));
    }
}
