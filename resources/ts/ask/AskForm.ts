/**
 * Progressive enhancement of an Ask form: shows that a local model is working, ignores a second submit and scrolls the newest answer of the history into view.
 */
export class AskForm {
    private static readonly STATUS_TEXT = 'Searching your notes…';

    private readonly status: HTMLElement;
    private busy = false;

    /**
     * @param form An `.ask__form` element, optionally carrying a translated busy message in `data-message-busy`; without this class the form posts as plain HTML.
     */
    constructor(private readonly form: HTMLFormElement) {
        this.status = form.ownerDocument.createElement('p');
        this.status.className = 'ask__status';
        this.status.setAttribute('role', 'status');
    }

    /**
     * Add the status line, listen for submits and return to idle when the page comes back from the back-forward cache.
     */
    bind(): void {
        this.form.append(this.status);
        this.scrollToNewestAnswer();
        this.form.addEventListener('submit', (event) => this.onSubmit(event));
        this.form.ownerDocument.defaultView?.addEventListener('pageshow', (event) => {
            if (event.persisted) {
                this.setBusy(false);
            }
        });
    }

    /**
     * Bring the newest answer of the history list into view.
     */
    private scrollToNewestAnswer(): void {
        const turns = this.form.ownerDocument.querySelectorAll<HTMLElement>('.ask__turn');
        turns[turns.length - 1]?.scrollIntoView({ block: 'start' });
    }

    /**
     * Enter the busy state on the first valid submit and block any later one; native validation runs before this event fires.
     *
     * @param event The submit event.
     */
    private onSubmit(event: Event): void {
        if (this.busy) {
            event.preventDefault();

            return;
        }

        this.setBusy(true);
    }

    /**
     * Switch the button, `aria-busy` and the status line between the busy and the idle state.
     *
     * @param busy Whether the form is waiting for an answer.
     */
    private setBusy(busy: boolean): void {
        this.busy = busy;
        if (busy) {
            this.form.setAttribute('aria-busy', 'true');
        } else {
            this.form.removeAttribute('aria-busy');
        }

        this.form.querySelectorAll<HTMLButtonElement>('button[type="submit"]').forEach((button) => {
            button.disabled = busy;
        });
        this.status.textContent = busy ? (this.form.dataset.messageBusy ?? AskForm.STATUS_TEXT) : '';
    }
}
