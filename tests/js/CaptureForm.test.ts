import { beforeEach, describe, expect, it, Mock, vi } from 'vitest';
import { IDBFactory } from 'fake-indexeddb';
import { CaptureForm } from '../../resources/ts/notes/CaptureForm';
import { NoteSync } from '../../resources/ts/notes/NoteSync';
import { OfflineCaptureQueue } from '../../resources/ts/notes/OfflineCaptureQueue';

const reply = (status: number, body: object = {}) =>
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

const flush = async () => {
    for (let i = 0; i < 20; i++) {
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
};

describe('CaptureForm', () => {
    let form: HTMLFormElement;
    let text: HTMLTextAreaElement;
    let feedback: HTMLElement;
    let rejected: HTMLElement;
    let queue: OfflineCaptureQueue;
    let fetcher: Mock<(input: string, init: RequestInit) => Promise<Response>>;
    let pages: Mock<(input: string, init: RequestInit) => Promise<Response>>;
    let recent: HTMLElement;
    let storage: Storage;
    let ids: number;

    const build = (): CaptureForm =>
        new CaptureForm(form, {
            queue,
            sync: new NoteSync(queue, fetcher, 'token', 1),
            storage,
            window,
            pages,
            uuid: () => `id-${++ids}`,
            now: () => 1000 + ids,
        });

    const submit = async () => {
        form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        await flush();
    };

    beforeEach(() => {
        document.body.innerHTML = `
            <form data-capture-form data-realm-id="7" data-user-id="1">
                <textarea name="text" data-capture-text></textarea>
                <input type="radio" name="visibility" value="shared" checked>
                <input type="radio" name="visibility" value="private">
                <p data-capture-feedback></p>
                <h3 data-capture-rejected-heading hidden>Not saved</h3>
                <ul data-capture-rejected></ul>
            </form>
            <div data-recent-notes><p>Old list</p></div>`;
        form = document.querySelector('form') as HTMLFormElement;
        text = form.querySelector('textarea') as HTMLTextAreaElement;
        feedback = form.querySelector('[data-capture-feedback]') as HTMLElement;
        rejected = form.querySelector('[data-capture-rejected]') as HTMLElement;
        recent = document.querySelector('[data-recent-notes]') as HTMLElement;
        pages = vi
            .fn<(input: string, init: RequestInit) => Promise<Response>>()
            .mockResolvedValue(
                new Response('<html><body><div data-recent-notes><p>New list</p></div></body></html>', { status: 200 }),
            );
        queue = new OfflineCaptureQueue(new IDBFactory());
        fetcher = vi.fn<(input: string, init: RequestInit) => Promise<Response>>().mockResolvedValue(reply(201));
        storage = window.localStorage;
        storage.clear();
        ids = 0;
    });

    it('queues the note, syncs it and says Saved', async () => {
        build().bind();
        text.value = 'Met Mara in 2003';
        (form.querySelector('[value="private"]') as HTMLInputElement).checked = true;

        await submit();

        const body = JSON.parse(fetcher.mock.calls[0][1].body as string);
        expect(body).toEqual({ client_id: 'id-1', text: 'Met Mara in 2003', visibility: 'private', realm_id: 7 });
        expect(feedback.textContent).toBe('Saved');
        expect(text.value).toBe('');
        expect(await queue.pending()).toEqual([]);
    });

    it('prevents the normal form post when JavaScript handles the submit', async () => {
        build().bind();
        text.value = 'x';
        const event = new Event('submit', { cancelable: true, bubbles: true });

        form.dispatchEvent(event);
        await flush();

        expect(event.defaultPrevented).toBe(true);
    });

    it('says the note waits on the device when the server cannot be reached', async () => {
        fetcher.mockRejectedValue(new TypeError('Failed to fetch'));
        build().bind();
        text.value = 'Offline thought';

        await submit();

        expect(feedback.textContent).toBe('Saved on this device, will sync');
        expect(await queue.pending()).toHaveLength(1);
        expect(text.value).toBe('');
    });

    it('shows the rejection when the server refuses the note', async () => {
        fetcher.mockResolvedValue(reply(422, { message: 'The text field is required.' }));
        build().bind();
        text.value = 'Bad';

        await submit();

        expect(feedback.textContent).toBe('Not saved: The text field is required.');
        expect(rejected.textContent).toContain('Bad');
        expect(rejected.textContent).toContain('The text field is required.');
    });

    it('ignores a blank submit', async () => {
        build().bind();
        text.value = '   ';

        await submit();

        expect(fetcher).not.toHaveBeenCalled();
        expect(await queue.pending()).toEqual([]);
    });

    it('keeps a draft in localStorage until the note is saved', async () => {
        build().bind();

        text.value = 'Half a thought';
        text.dispatchEvent(new Event('input', { bubbles: true }));

        expect(feedback.textContent).toBe('Draft saved on this device');
        expect(storage.getItem('ithildin.capture.draft.1')).toBe('Half a thought');

        await submit();

        expect(storage.getItem('ithildin.capture.draft.1')).toBeNull();
    });

    it('rewrites the status text once while typing, so a screen reader does not announce every keystroke', () => {
        build().bind();

        const writes: string[] = [];
        const descriptor = Object.getOwnPropertyDescriptor(Node.prototype, 'textContent') as PropertyDescriptor;
        Object.defineProperty(feedback, 'textContent', {
            get: () => descriptor.get?.call(feedback),
            set: (value: string) => {
                writes.push(value);
                descriptor.set?.call(feedback, value);
            },
        });

        for (let i = 0; i < 10; i++) {
            text.value = `Typing ${i}`;
            text.dispatchEvent(new Event('input', { bubbles: true }));
        }

        expect(writes).toEqual(['Draft saved on this device']);
    });

    it('restores a draft on load', () => {
        storage.setItem('ithildin.capture.draft.1', 'Left over');

        build().bind();

        expect(text.value).toBe('Left over');
    });

    it('syncs pending notes on page load and when the browser comes online', async () => {
        await queue.add({ clientId: 'old', text: 'Earlier', visibility: 'shared', realmId: 7, authorId: 1, capturedAt: 1 });
        build().bind();
        await flush();

        expect(fetcher).toHaveBeenCalledTimes(1);
        expect(await queue.pending()).toEqual([]);

        await queue.add({ clientId: 'later', text: 'Later', visibility: 'shared', realmId: 7, authorId: 1, capturedAt: 2 });
        window.dispatchEvent(new Event('online'));
        await flush();

        expect(fetcher).toHaveBeenCalledTimes(2);
        expect(await queue.pending()).toEqual([]);
    });

    it('lists notes rejected earlier on load', async () => {
        await queue.add({ clientId: 'r', text: 'Rejected before', visibility: 'shared', realmId: 7, authorId: 1, capturedAt: 1 });
        await queue.markRejected('r', 'No access.');

        build().bind();
        await flush();

        expect(rejected.textContent).toContain('Rejected before');
        expect(rejected.textContent).toContain('No access.');
    });

    const refuse = async (clientId: string, noteText: string) => {
        await queue.add({ clientId, text: noteText, visibility: 'shared', realmId: 7, authorId: 1, capturedAt: 1 });
        await queue.markRejected(clientId, 'No access.');
    };

    const press = async (label: string) => {
        const button = Array.from(rejected.querySelectorAll('button')).find((b) => b.textContent === label) as HTMLButtonElement;
        button.click();
        await flush();
    };

    it('shows the "Not saved" heading only while refused notes are listed', async () => {
        const heading = form.querySelector('[data-capture-rejected-heading]') as HTMLElement;
        await refuse('r', 'Refused');

        build().bind();
        await flush();
        expect(heading.hidden).toBe(false);

        await press('Dismiss');
        expect(heading.hidden).toBe(true);
    });

    it('dismisses a refused note from the queue and the list', async () => {
        await refuse('r', 'Refused');
        await refuse('s', 'Other');

        build().bind();
        await flush();
        await press('Dismiss');

        expect((await queue.rejected()).length).toBe(1);
        expect(rejected.querySelectorAll('li').length).toBe(1);
    });

    it('puts a refused note back into the textarea as the draft and removes it from the queue', async () => {
        await refuse('r', 'Refused text');

        build().bind();
        await flush();
        await press('Edit');

        expect(text.value).toBe('Refused text');
        expect(storage.getItem('ithildin.capture.draft.1')).toBe('Refused text');
        expect(await queue.rejected()).toEqual([]);
        expect(rejected.querySelectorAll('li').length).toBe(0);
    });

    it('restores the visibility of a refused private note when it is edited', async () => {
        await queue.add({ clientId: 'p', text: 'Secret', visibility: 'private', realmId: 7, authorId: 1, capturedAt: 1 });
        await queue.markRejected('p', 'No access.');

        build().bind();
        await flush();
        await press('Edit');

        expect((form.querySelector('[value="private"]') as HTMLInputElement).checked).toBe(true);
    });

    it('keeps text already typed when a refused note is edited', async () => {
        await refuse('r', 'Refused text');

        build().bind();
        await flush();
        text.value = 'Half typed';
        await press('Edit');

        expect(text.value).toBe('Half typed\n\nRefused text');
        expect(storage.getItem('ithildin.capture.draft.1')).toBe('Half typed\n\nRefused text');
    });

    it('leaves the textarea alone when the refused note cannot be taken out of the queue', async () => {
        await refuse('r', 'Refused text');

        build().bind();
        await flush();
        vi.spyOn(queue, 'remove').mockRejectedValue(new Error('IDB closed'));
        await press('Edit');

        expect(feedback.textContent).toBe('Could not change this note on the device');
        expect(text.value).toBe('');
        expect(rejected.querySelectorAll('li').length).toBe(1);
    });

    it('names the refused note in the description of its buttons and focuses the textarea after Edit', async () => {
        await refuse('r', 'Refused text');

        build().bind();
        await flush();
        const button = rejected.querySelector('button') as HTMLButtonElement;
        const description = document.getElementById(button.getAttribute('aria-describedby') as string);

        expect(description?.textContent).toContain('Refused text');

        await press('Edit');

        expect(document.activeElement).toBe(text);
    });

    it('never lists notes another user had rejected on this device', async () => {
        await queue.add({ clientId: 'o', text: 'Someone else', visibility: 'private', realmId: 7, authorId: 2, capturedAt: 1 });
        await queue.markRejected('o', 'No access.');

        build().bind();
        await flush();

        expect(rejected.textContent).not.toContain('Someone else');
    });

    it('falls back to the normal form post when the device queue cannot store the note', async () => {
        vi.spyOn(queue, 'add').mockRejectedValue(new DOMException('No IndexedDB', 'InvalidStateError'));
        const post = vi.spyOn(form, 'submit').mockImplementation(() => undefined);
        build().bind();
        text.value = 'Private window thought';

        await submit();

        expect(post).toHaveBeenCalledTimes(1);
        expect(text.value).toBe('Private window thought');
    });

    it('stores a note once when the form is submitted twice quickly', async () => {
        build().bind();
        await flush();
        text.value = 'Double click';

        form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
        await flush();

        expect(fetcher).toHaveBeenCalledTimes(1);
    });

    it('stores the signed-in user as author of the queued note', async () => {
        fetcher.mockRejectedValue(new TypeError('Failed to fetch'));
        build().bind();
        text.value = 'Mine';

        await submit();

        expect((await queue.pending())[0].authorId).toBe(1);
    });

    it('keeps drafts apart per user', () => {
        storage.setItem('ithildin.capture.draft.2', 'Other user draft');

        build().bind();

        expect(text.value).toBe('');
    });

    it('posts the form normally when the page carries no user id', async () => {
        form.removeAttribute('data-user-id');
        const post = vi.spyOn(form, 'submit').mockImplementation(() => undefined);
        build().bind();
        text.value = 'Anonymous';

        await submit();

        expect(post).toHaveBeenCalledTimes(1);
        expect(await queue.pending()).toEqual([]);
    });

    it('replaces the recent notes with the freshly fetched list after a note was saved', async () => {
        build().bind();
        await flush();
        text.value = 'Fresh';

        await submit();

        expect(pages).toHaveBeenCalledWith('/', expect.objectContaining({ headers: expect.objectContaining({ Accept: 'text/html' }) }));
        expect(recent.innerHTML).toBe('<p>New list</p>');
    });

    it('does not fetch the recent notes when the note only waits on the device', async () => {
        fetcher.mockRejectedValue(new TypeError('Failed to fetch'));
        build().bind();
        text.value = 'Offline';

        await submit();

        expect(pages).not.toHaveBeenCalled();
        expect(recent.innerHTML).toBe('<p>Old list</p>');
    });

    it('does not fetch the recent notes when a round synced nothing', async () => {
        build().bind();
        await flush();

        expect(pages).not.toHaveBeenCalled();
    });

    it('keeps the old recent notes when the refresh fails', async () => {
        pages.mockRejectedValue(new TypeError('Failed to fetch'));
        build().bind();
        await flush();
        text.value = 'Fresh';

        await submit();

        expect(recent.innerHTML).toBe('<p>Old list</p>');
    });

    it('keeps the old recent notes when the refresh answers with an error status', async () => {
        pages.mockResolvedValue(new Response('<div data-recent-notes><p>Error page</p></div>', { status: 500 }));
        build().bind();
        await flush();
        text.value = 'Fresh';

        await submit();

        expect(recent.innerHTML).toBe('<p>Old list</p>');
    });
});
