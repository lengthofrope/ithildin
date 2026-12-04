import { NoteSync, SyncResult } from './NoteSync';
import { NoteVisibility, OfflineCaptureQueue, QueuedNote } from './OfflineCaptureQueue';

export interface CaptureFormDependencies {
    queue: OfflineCaptureQueue;
    sync: NoteSync;
    storage: Storage;
    window: Window;
    pages: (input: string, init: RequestInit) => Promise<Response>;
    uuid: () => string;
    now: () => number;
}

/**
 * Progressive enhancement of the capture form: notes go through the offline queue and sync, and a draft survives a reload.
 */
export class CaptureForm {
    private static readonly DRAFT_KEY = 'ithildin.capture.draft';

    private readonly userId: number | null;
    private readonly draftKey: string;

    private readonly text: HTMLTextAreaElement;
    private readonly feedback: HTMLElement | null;
    private readonly rejected: HTMLElement | null;
    private readonly rejectedHeading: HTMLElement | null;
    private submitting = false;

    /**
     * @param form The capture form element, carrying the realm id in data-realm-id and the signed-in user in data-user-id.
     * @param deps The queue, sync, storage and environment the form works with.
     */
    constructor(
        private readonly form: HTMLFormElement,
        private readonly deps: CaptureFormDependencies,
    ) {
        this.text = form.querySelector<HTMLTextAreaElement>('[data-capture-text]') as HTMLTextAreaElement;
        this.feedback = form.querySelector<HTMLElement>('[data-capture-feedback]');
        this.rejected = form.querySelector<HTMLElement>('[data-capture-rejected]');
        this.rejectedHeading = form.querySelector<HTMLElement>('[data-capture-rejected-heading]');
        this.userId = form.dataset.userId ? Number(form.dataset.userId) : null;
        this.draftKey = `${CaptureForm.DRAFT_KEY}.${this.userId}`;
    }

    /**
     * Restore the draft, attach the listeners and run a first sync round.
     */
    bind(): void {
        this.restoreDraft();
        this.form.addEventListener('submit', (event) => {
            event.preventDefault();
            void this.submit();
        });
        this.text.addEventListener('input', () => this.saveDraft());
        this.deps.window.addEventListener('online', () => void this.syncAndList());
        void this.syncAndList();
    }

    /**
     * Queue the typed note, sync, and report what happened to it; a second submit while one is running is ignored.
     */
    private async submit(): Promise<void> {
        if (this.submitting) {
            return;
        }

        this.submitting = true;

        try {
            await this.capture();
        } finally {
            this.submitting = false;
        }
    }

    /**
     * Store the typed note on the device and sync it; without a usable device queue the form posts normally.
     */
    private async capture(): Promise<void> {
        const text = this.text.value;

        if (text.trim() === '') {
            return;
        }

        if (this.userId === null) {
            this.form.submit();

            return;
        }

        let note: QueuedNote;

        try {
            note = await this.deps.queue.add({
                clientId: this.deps.uuid(),
                text,
                visibility: this.visibility(),
                realmId: Number(this.form.dataset.realmId),
                authorId: this.userId,
                capturedAt: this.deps.now(),
            });
        } catch {
            this.form.submit();

            return;
        }

        this.text.value = '';
        this.clearDraft();
        const result = await this.deps.sync.sync();
        await this.report(note.clientId);
        await this.listRejected();
        await this.refreshRecent(result);
    }

    /**
     * Run a sync round and refresh the list of refused notes.
     */
    private async syncAndList(): Promise<void> {
        const result = await this.deps.sync.sync();
        await this.listRejected();
        await this.refreshRecent(result);
    }

    /**
     * Replace the "Recent notes" list with the one the server renders now, after a round that saved a note; a failed fetch keeps the list as it was.
     */
    private async refreshRecent(result: SyncResult): Promise<void> {
        const current = this.deps.window.document.querySelector<HTMLElement>('[data-recent-notes]');

        if (result.synced === 0 || current === null) {
            return;
        }

        try {
            const response = await this.deps.pages('/', { headers: { Accept: 'text/html' }, credentials: 'same-origin' });

            if (!response.ok) {
                return;
            }

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const fresh = page.querySelector<HTMLElement>('[data-recent-notes]');

            if (fresh !== null) {
                current.replaceChildren(...Array.from(fresh.childNodes).map((node) => current.ownerDocument.importNode(node, true)));
            }
        } catch {
            return;
        }
    }

    /**
     * Tell the user whether the note was saved, is waiting on the device or was refused.
     */
    private async report(clientId: string): Promise<void> {
        const refused = (await this.deps.queue.rejected()).find((note) => note.clientId === clientId);

        if (refused) {
            this.say(`Not saved: ${refused.rejection}`);
        } else if ((await this.deps.queue.pending()).some((note) => note.clientId === clientId)) {
            this.say('Saved on this device, will sync');
        } else {
            this.say('Saved');
        }
    }

    /**
     * Show the notes of the signed-in user the server refused, with the reason.
     */
    private async listRejected(): Promise<void> {
        if (!this.rejected) {
            return;
        }

        const notes = (await this.deps.queue.rejected()).filter((note) => note.authorId === this.userId);

        this.rejected.replaceChildren(...notes.map((note) => this.rejectedItem(note)));

        if (this.rejectedHeading) {
            this.rejectedHeading.hidden = notes.length === 0;
        }
    }

    /**
     * One list item for a refused note, with buttons to edit or dismiss it.
     */
    private rejectedItem(note: QueuedNote): HTMLLIElement {
        const item = this.deps.window.document.createElement('li');
        const label = this.deps.window.document.createElement('span');

        label.id = `capture-rejected-${note.clientId}`;
        label.textContent = `${note.text} (${note.rejection})`;
        item.append(
            label,
            this.rejectedButton('Edit', label.id, () => this.editRejected(note)),
            this.rejectedButton('Dismiss', label.id, () => this.dismissRejected(note)),
        );

        return item;
    }

    /**
     * A small button inside a refused note's list item, described by the note it acts on; a failing action is reported in the status line.
     */
    private rejectedButton(caption: string, describedBy: string, action: () => Promise<void>): HTMLButtonElement {
        const button = this.deps.window.document.createElement('button');

        button.type = 'button';
        button.className = 'capture__rejected-action';
        button.textContent = caption;
        button.setAttribute('aria-describedby', describedBy);
        button.addEventListener('click', () => void action().catch(() => this.say('Could not change this note on the device')));

        return button;
    }

    /**
     * Take a refused note out of the queue and put it back into the textarea as the draft with its visibility, after any text already typed.
     */
    private async editRejected(note: QueuedNote): Promise<void> {
        await this.deps.queue.remove(note.clientId);

        const typed = this.text.value.trim() === '' ? '' : `${this.text.value}\n\n`;

        this.text.value = `${typed}${note.text}`;
        this.chooseVisibility(note.visibility);
        this.saveDraft();
        await this.listRejected();
        this.text.focus();
    }

    /**
     * Take a refused note out of the queue.
     */
    private async dismissRejected(note: QueuedNote): Promise<void> {
        await this.deps.queue.remove(note.clientId);
        await this.listRejected();
    }

    /**
     * The visibility chosen in the toggle.
     */
    private visibility(): NoteVisibility {
        const chosen = this.form.querySelector<HTMLInputElement>('input[name="visibility"]:checked');

        return chosen?.value === 'private' ? 'private' : 'shared';
    }

    /**
     * Check the visibility toggle that matches the given visibility.
     */
    private chooseVisibility(visibility: NoteVisibility): void {
        const radio = this.form.querySelector<HTMLInputElement>(`input[name="visibility"][value="${visibility}"]`);

        if (radio) {
            radio.checked = true;
        }
    }

    /**
     * Keep the typed text on this device until it is saved.
     */
    private saveDraft(): void {
        this.write(() => this.deps.storage.setItem(this.draftKey, this.text.value));
        this.sayOnce('Draft saved on this device');
    }

    /**
     * Put a stored draft back into the textarea.
     */
    private restoreDraft(): void {
        try {
            this.text.value = this.deps.storage.getItem(this.draftKey) ?? this.text.value;
        } catch {
            return;
        }
    }

    /**
     * Forget the draft after the note went into the queue.
     */
    private clearDraft(): void {
        this.write(() => this.deps.storage.removeItem(this.draftKey));
    }

    /**
     * Run a storage write that may fail in a private window.
     */
    private write(action: () => void): void {
        try {
            action();
        } catch {
            return;
        }
    }

    /**
     * Show a status message unless it is already shown, so the live region does not announce it again.
     */
    private sayOnce(message: string): void {
        if (this.feedback && this.feedback.textContent !== message) {
            this.say(message);
        }
    }

    /**
     * Show a status message.
     */
    private say(message: string): void {
        if (this.feedback) {
            this.feedback.textContent = message;
        }
    }
}
