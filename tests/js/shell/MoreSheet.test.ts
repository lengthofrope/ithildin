import { beforeEach, describe, expect, it } from 'vitest';
import { MoreSheet } from '../../../resources/ts/shell/MoreSheet';

describe('MoreSheet', () => {
    let trigger: HTMLAnchorElement;

    const sheet = (): HTMLElement | null => document.querySelector<HTMLElement>('[data-more-sheet-dialog]');

    beforeEach(() => {
        document.body.innerHTML = `
            <a href="/menu" data-more-trigger>More</a>
            <template data-more-sheet>
                <a href="/notes">Notes</a>
                <a href="/admin">Admin</a>
            </template>`;
        trigger = document.querySelector<HTMLAnchorElement>('[data-more-trigger]') as HTMLAnchorElement;
        new MoreSheet(trigger, document.querySelector<HTMLTemplateElement>('template[data-more-sheet]') as HTMLTemplateElement, document).bind();
    });

    it('opens a modal dialog with the template content and prevents navigation', () => {
        const event = new MouseEvent('click', { bubbles: true, cancelable: true });
        trigger.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(sheet()?.getAttribute('role')).toBe('dialog');
        expect(sheet()?.getAttribute('aria-modal')).toBe('true');
        expect(sheet()?.querySelectorAll('a[href]').length).toBe(2);
    });

    it('does not open a second dialog on a repeated click', () => {
        trigger.click();
        trigger.click();

        expect(document.querySelectorAll('[data-more-sheet-dialog]').length).toBe(1);
    });

    it('closes on Escape and returns focus to More', () => {
        trigger.click();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

        expect(sheet()).toBeNull();
        expect(document.activeElement).toBe(trigger);
    });

    it('closes with the close button and returns focus to More', () => {
        trigger.click();
        document.querySelector<HTMLButtonElement>('[data-more-sheet-close]')?.click();

        expect(sheet()).toBeNull();
        expect(document.activeElement).toBe(trigger);
    });

    it('closes on a backdrop click but not on a click inside the panel', () => {
        trigger.click();
        document.querySelector<HTMLElement>('[data-more-sheet-panel]')?.click();
        expect(sheet()).not.toBeNull();

        sheet()?.click();
        expect(sheet()).toBeNull();
        expect(document.activeElement).toBe(trigger);
    });

    it('moves focus into the dialog and traps Tab at both ends', () => {
        trigger.click();
        const focusable = Array.from(document.querySelectorAll<HTMLElement>('[data-more-sheet-dialog] a[href], [data-more-sheet-dialog] button'));
        const first = focusable[0];
        const last = focusable[focusable.length - 1];

        expect(document.activeElement).toBe(first);

        last.focus();
        const forward = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
        document.dispatchEvent(forward);
        expect(forward.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(first);

        const backward = new KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true });
        document.dispatchEvent(backward);
        expect(backward.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(last);
    });

    it('pulls focus back into the dialog when Tab is pressed while focus sits outside it', () => {
        trigger.click();
        (document.activeElement as HTMLElement).blur();

        const forward = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
        document.dispatchEvent(forward);

        expect(forward.defaultPrevented).toBe(true);
        expect(sheet()?.contains(document.activeElement)).toBe(true);
    });
});
