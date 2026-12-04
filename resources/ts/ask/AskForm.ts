/**
 * Progressive enhancement of an Ask form: shows that a local model is working and ignores a second submit.
 */
export class AskForm {
    private static readonly STATUS_TEXT = 'Searching your notes…';

    private readonly status: HTMLElement;
    private busy = false;

    /**
     * @param form An `.ask__form` element; without this class the form posts as plain HTML.
     */
    constructor(private readonly form: HTMLFormElement) {
        this.status = form.ownerDocument.createElement('p');
        this.status.className = 'ask__status';
        this.status.setAttribute('role', 'status');
    }

    /**
     * Add the status line and listen for submits.
     */
    bind(): void {
        this.form.append(this.status);
        this.form.addEventListener('submit', (event) => this.onSubmit(event));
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

        this.busy = true;
        this.form.setAttribute('aria-busy', 'true');
        this.form.querySelectorAll<HTMLButtonElement>('button[type="submit"]').forEach((button) => {
            button.disabled = true;
        });
        this.status.textContent = AskForm.STATUS_TEXT;
    }
}
