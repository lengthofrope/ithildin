import { beforeEach, describe, expect, it } from 'vitest';
import { ImportMappingRows } from '../../../resources/ts/imports/ImportMappingRows';

const ENDPOINTS = { MADE: [['Artist', 'Work']], PART_OF: [['Work', 'Collection']], LIKES: [['Person', 'Work']] };

const kinds = (name: string): string => ['', 'Artist', 'Work', 'Person', 'Collection'].map((kind) => `<option value="${kind}">${kind}</option>`).join('');
const relations = (): string => ['', 'MADE', 'PART_OF', 'LIKES'].map((type) => `<option value="${type}">${type}</option>`).join('');

describe('ImportMappingRows', () => {
    let root: HTMLElement;

    const group = (name: string): HTMLElement => root.querySelector(`[data-rows="${name}"]`) as HTMLElement;
    const rows = (name: string): HTMLElement[] => Array.from(group(name).querySelectorAll<HTMLElement>('[data-row]'));
    const select = (row: HTMLElement, attribute: string): HTMLSelectElement => row.querySelector(`[${attribute}]`) as HTMLSelectElement;
    const choose = (element: HTMLSelectElement, value: string): void => {
        element.value = value;
        element.dispatchEvent(new Event('change', { bubbles: true }));
    };
    const visibleRelations = (row: HTMLElement): string[] => Array.from(select(row, 'data-relation').options).filter((option) => !option.hidden).map((option) => option.value);

    beforeEach(() => {
        document.body.innerHTML = `
            <form data-mapping-rows data-endpoints='${JSON.stringify(ENDPOINTS)}'>
                <div data-column-row>
                    <select data-target><option value="">Skip</option><option value="Work.title">Work.title</option><option value="Work.external_ids">Work.external_ids</option></select>
                    <div data-source-field hidden><input name="sources[0]"></div>
                </div>
                <div data-rows="edges">
                    <div data-row data-index="0">
                        <select data-from name="edges[0][from]">${kinds('from')}</select>
                        <select data-relation name="edges[0][type]">${relations()}</select>
                        <select data-to name="edges[0][to]">${kinds('to')}</select>
                        <button type="button" data-remove-row>Remove</button>
                    </div>
                </div>
                <template data-row-template="edges">
                    <div data-row data-index="__INDEX__">
                        <select data-from name="edges[__INDEX__][from]">${kinds('from')}</select>
                        <select data-relation name="edges[__INDEX__][type]">${relations()}</select>
                        <select data-to name="edges[__INDEX__][to]">${kinds('to')}</select>
                        <button type="button" data-remove-row>Remove</button>
                    </div>
                </template>
                <button type="button" data-add-row="edges">Add</button>
                <div data-rows="constants">
                    <div data-row data-index="0">
                        <select data-from name="constants[0][label]">${kinds('from')}</select>
                        <select data-direction name="constants[0][direction]"><option value="out">out</option><option value="in">in</option></select>
                        <select data-relation name="constants[0][type]">${relations()}</select>
                        <select data-to name="constants[0][fixed_label]">${kinds('to')}</select>
                    </div>
                </div>
            </form>`;
        root = document.querySelector<HTMLElement>('[data-mapping-rows]') as HTMLElement;
        new ImportMappingRows(root).bind();
    });

    it('adds a row from the template with the next unique index', () => {
        (root.querySelector('[data-add-row="edges"]') as HTMLElement).click();
        (root.querySelector('[data-add-row="edges"]') as HTMLElement).click();

        expect(rows('edges').map((row) => row.dataset.index)).toEqual(['0', '1', '2']);
        expect(select(rows('edges')[2], 'data-from').name).toBe('edges[2][from]');
    });

    it('never reuses the index of a removed row', () => {
        const add = root.querySelector('[data-add-row="edges"]') as HTMLElement;
        add.click();
        (rows('edges')[1].querySelector('[data-remove-row]') as HTMLElement).click();
        add.click();

        expect(rows('edges').map((row) => row.dataset.index)).toEqual(['0', '2']);
    });

    it('removes a row', () => {
        (rows('edges')[0].querySelector('[data-remove-row]') as HTMLElement).click();

        expect(rows('edges')).toHaveLength(0);
    });

    it('shows the source field only for external id targets', () => {
        const target = root.querySelector('[data-target]') as HTMLSelectElement;
        const field = root.querySelector('[data-source-field]') as HTMLElement;

        choose(target, 'Work.external_ids');
        expect(field.hidden).toBe(false);

        choose(target, 'Work.title');
        expect(field.hidden).toBe(true);
    });

    it('offers only the relations the chosen kinds allow', () => {
        const row = rows('edges')[0];

        choose(select(row, 'data-from'), 'Artist');
        choose(select(row, 'data-to'), 'Work');

        expect(visibleRelations(row)).toEqual(['', 'MADE']);
    });

    it('offers every relation until both kinds are chosen', () => {
        const row = rows('edges')[0];

        choose(select(row, 'data-from'), 'Person');

        expect(visibleRelations(row)).toEqual(['', 'LIKES']);
        choose(select(row, 'data-from'), '');
        expect(visibleRelations(row)).toEqual(['', 'MADE', 'PART_OF', 'LIKES']);
    });

    it('keeps the chosen relation while it stays allowed and clears it when it does not', () => {
        const row = rows('edges')[0];
        choose(select(row, 'data-from'), 'Artist');
        choose(select(row, 'data-relation'), 'MADE');

        choose(select(row, 'data-to'), 'Work');
        expect(select(row, 'data-relation').value).toBe('MADE');

        choose(select(row, 'data-to'), 'Collection');
        expect(select(row, 'data-relation').value).toBe('');
    });

    it('swaps the kinds of a fixed node row that points the other way', () => {
        const row = rows('constants')[0];
        choose(select(row, 'data-from'), 'Collection');
        choose(select(row, 'data-to'), 'Work');
        expect(visibleRelations(row)).toEqual(['']);

        choose(select(row, 'data-direction'), 'in');
        expect(visibleRelations(row)).toEqual(['', 'PART_OF']);
    });

    it('hands every added row to the row callback, so its node picker can be bound', () => {
        const added: HTMLElement[] = [];
        const form = root.cloneNode(true) as HTMLElement;
        root.replaceWith(form);
        root = form;
        new ImportMappingRows(root, (row) => added.push(row)).bind();

        (root.querySelector('[data-add-row="edges"]') as HTMLElement).click();

        expect(added).toEqual([rows('edges')[1]]);
    });
});
