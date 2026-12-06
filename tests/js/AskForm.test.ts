import { beforeEach, describe, expect, it } from 'vitest';
import { AskForm } from '../../resources/ts/ask/AskForm';

describe('AskForm', () => {
    let form: HTMLFormElement;
    let question: HTMLTextAreaElement;
    let button: HTMLButtonElement;
    let preventedBeforeUs: boolean[];

    beforeEach(() => {
        document.body.innerHTML = `
            <form class="ask__form" method="POST" action="/ask">
                <textarea name="question" required></textarea>
                <button type="submit">Ask</button>
            </form>`;
        form = document.querySelector<HTMLFormElement>('.ask__form') as HTMLFormElement;
        question = form.querySelector('textarea') as HTMLTextAreaElement;
        button = form.querySelector('button') as HTMLButtonElement;
        preventedBeforeUs = [];
        new AskForm(form).bind();
        form.addEventListener('submit', (event) => {
            preventedBeforeUs.push(event.defaultPrevented);
            event.preventDefault();
        });
    });

    const status = (): HTMLElement | null => form.querySelector<HTMLElement>('[role="status"]');

    it('shows the busy state when a question is submitted', () => {
        question.value = 'Who wrote the notes on graphs?';
        form.requestSubmit();

        expect(button.disabled).toBe(true);
        expect(form.getAttribute('aria-busy')).toBe('true');
        expect(status()?.textContent).toBe('Searching your notes…');
    });

    it('lets the first submit go to the server', () => {
        question.value = 'Who wrote the notes on graphs?';
        form.requestSubmit();

        expect(preventedBeforeUs).toEqual([false]);
    });

    it('stays idle when the question fails native validation', () => {
        question.value = '';
        form.requestSubmit();

        expect(preventedBeforeUs).toEqual([]);
        expect(button.disabled).toBe(false);
        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(status()?.textContent ?? '').toBe('');
    });

    it('ignores a second submit while busy', () => {
        question.value = 'Who wrote the notes on graphs?';
        form.requestSubmit();
        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(preventedBeforeUs).toEqual([false, true]);
    });

    it('uses the translated busy message from the form when present', () => {
        form.dataset.messageBusy = 'Notities doorzoeken…';
        question.value = 'Who wrote the notes on graphs?';
        form.requestSubmit();

        expect(status()?.textContent).toBe('Notities doorzoeken…');
    });

    it('returns to idle when the page is restored from the back-forward cache', () => {
        question.value = 'Who wrote the notes on graphs?';
        form.requestSubmit();
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));

        expect(button.disabled).toBe(false);
        expect(form.hasAttribute('aria-busy')).toBe(false);
        expect(status()?.textContent).toBe('');

        form.requestSubmit();

        expect(preventedBeforeUs).toEqual([false, false]);
    });

    describe('with a history list', () => {
        it('scrolls the newest answer, the first of the list, into view when the page loads', () => {
            document.body.innerHTML += `<ol><li class="ask__turn" id="first"></li><li class="ask__turn" id="last"></li></ol>`;
            const scrolled: string[] = [];
            document.querySelectorAll<HTMLElement>('.ask__turn').forEach((turn) => {
                turn.scrollIntoView = () => {
                    scrolled.push(turn.id);
                };
            });
            const fresh = document.querySelector<HTMLFormElement>('.ask__form') as HTMLFormElement;

            new AskForm(fresh).bind();

            expect(scrolled).toEqual(['first']);
        });

        it('does nothing without a history', () => {
            expect(() => new AskForm(form).bind()).not.toThrow();
        });
    });
});
