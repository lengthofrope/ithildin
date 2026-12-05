/**
 * Opens the phone navigation overflow as a modal dialog built from a template when the More link is clicked, and keeps keyboard focus inside it until it closes.
 */
export class MoreSheet {
    private static readonly FOCUSABLE = 'a[href], button:not([disabled])';

    private dialog: HTMLElement | null = null;

    /**
     * @param trigger The More link; its href stays the no-script fallback.
     * @param template The template holding the sheet content.
     * @param doc The document the dialog is appended to.
     */
    constructor(
        private readonly trigger: HTMLElement,
        private readonly template: HTMLTemplateElement,
        private readonly doc: Document,
    ) {}

    /**
     * Listen for clicks on the More link.
     */
    bind(): void {
        this.trigger.addEventListener('click', (event) => {
            event.preventDefault();
            this.open();
        });
    }

    /**
     * Build and show the dialog unless it is already open, then focus its first control.
     */
    private open(): void {
        if (this.dialog !== null) {
            return;
        }

        const dialog = this.doc.createElement('div');
        dialog.className = 'more-sheet';
        dialog.setAttribute('role', 'dialog');
        dialog.setAttribute('aria-modal', 'true');
        dialog.setAttribute('aria-label', this.trigger.textContent?.trim() ?? '');
        dialog.setAttribute('data-more-sheet-dialog', '');

        const panel = this.doc.createElement('div');
        panel.className = 'more-sheet__panel';
        panel.setAttribute('data-more-sheet-panel', '');

        const close = this.doc.createElement('button');
        close.type = 'button';
        close.className = 'more-sheet__close';
        close.setAttribute('data-more-sheet-close', '');
        close.setAttribute('aria-label', this.template.dataset.closeLabel ?? 'Close');
        close.textContent = '×';

        panel.append(close, this.template.content.cloneNode(true));
        dialog.append(panel);

        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) {
                this.close();
            }
        });
        close.addEventListener('click', () => this.close());

        this.doc.addEventListener('keydown', this.onKeydown);
        this.doc.body.append(dialog);
        this.dialog = dialog;
        this.focusable()[0]?.focus();
    }

    /**
     * Remove the dialog and return focus to the More link.
     */
    private close(): void {
        this.dialog?.remove();
        this.dialog = null;
        this.doc.removeEventListener('keydown', this.onKeydown);
        this.trigger.focus();
    }

    /**
     * Close on Escape, wrap Tab and Shift+Tab at the ends of the dialog and pull focus back in when it has left.
     */
    private readonly onKeydown = (event: KeyboardEvent): void => {
        if (event.key === 'Escape') {
            this.close();

            return;
        }

        if (event.key !== 'Tab') {
            return;
        }

        const items = this.focusable();
        const first = items[0];
        const last = items[items.length - 1];

        const outside = !this.dialog?.contains(this.doc.activeElement);

        if (event.shiftKey && (outside || this.doc.activeElement === first)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (outside || this.doc.activeElement === last)) {
            event.preventDefault();
            first.focus();
        }
    };

    /**
     * The focusable controls inside the open dialog.
     */
    private focusable(): HTMLElement[] {
        return Array.from(this.dialog?.querySelectorAll<HTMLElement>(MoreSheet.FOCUSABLE) ?? []);
    }
}
