/**
 * Removes a registered security key from the Account › Security list: sends the DELETE request with the CSRF token,
 * drops the row on success (reloading once the list is empty) and reports the first validation error (for instance the last-factor rule) otherwise.
 */
export class SecurityKeyRemoval {
    /**
     * @param root the element holding the key list, the status line and the messages as data attributes
     * @param csrfToken the CSRF token sent with every request
     * @param win the window used for fetch and reloading
     */
    constructor(
        private readonly root: HTMLElement,
        private readonly csrfToken: string,
        private readonly win: Window,
    ) {}

    /**
     * Listen for presses on the remove buttons of the list.
     */
    bind(): void {
        this.root.querySelectorAll<HTMLButtonElement>('[data-security-key-remove]').forEach((button) => {
            button.addEventListener('click', () => {
                void this.remove(button);
            });
        });
    }

    /**
     * Delete the key behind the button and update the list or the status line with the outcome.
     */
    private async remove(button: HTMLButtonElement): Promise<void> {
        button.disabled = true;
        this.report(this.root.dataset.messageRemoving ?? 'Removing...');

        try {
            const response = await this.win.fetch(button.dataset.removeUrl ?? '', {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': this.csrfToken },
            });

            if (response.status === 204) {
                button.closest('[data-security-key-item]')?.remove();
                this.report('');

                if (this.root.querySelector('[data-security-key-item]') === null) {
                    this.win.location.reload();
                }

                return;
            }

            const body = (await response.json()) as { errors?: Record<string, string[]> };
            this.fail(button, body.errors?.credential?.[0]);
        } catch {
            this.fail(button);
        }
    }

    /**
     * Re-enable the button and show why the key stays.
     */
    private fail(button: HTMLButtonElement, reason?: string): void {
        button.disabled = false;
        this.report(reason ?? this.root.dataset.messageRemoveFailed ?? 'The security key could not be removed.');
    }

    /**
     * Write a message into the status line.
     */
    private report(message: string): void {
        const status = this.root.querySelector<HTMLElement>('[data-security-key-manager-status]');

        if (status !== null) {
            status.textContent = message;
        }
    }
}
