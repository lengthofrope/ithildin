import { SecurityKeyCeremony, type WebAuthnJsonResponse } from './SecurityKeyCeremony';

/**
 * Runs the WebAuthn registration ceremony of the forced factor setup against the standard JSON endpoints and
 * follows the redirect the server answers with once the admin is signed in.
 */
export class SecurityKeySetup extends SecurityKeyCeremony {
    /**
     * Start the ceremony when the register button is pressed.
     */
    bind(): void {
        this.root.querySelector<HTMLButtonElement>('[data-security-key-register]')?.addEventListener('click', () => {
            void this.run();
        });
    }

    /**
     * Fetch the creation options, ask the authenticator for a new credential and post it with the chosen name,
     * reporting any failure in the status line.
     */
    private async run(): Promise<void> {
        if (!this.isSupported()) {
            this.report(this.message('unsupported', 'This browser cannot use security keys.'));

            return;
        }

        this.report(this.message('waiting', 'Waiting for your security key...'));

        try {
            const options = await this.post(this.root.dataset.optionsUrl ?? '', {});

            if (options.status !== 200) {
                this.finish(options);

                return;
            }

            const credential = await this.win.navigator.credentials.create({
                publicKey: this.credentialApi()!.parseCreationOptionsFromJSON(options.body),
            });

            if (credential === null) {
                this.report(this.message('failed', 'The security key could not be registered.'));

                return;
            }

            this.finish(await this.post(this.root.dataset.registerUrl ?? '', {
                name: this.keyName(),
                credential: (credential as PublicKeyCredential & { toJSON(): unknown }).toJSON(),
            }));
        } catch {
            this.report(this.message('cancelled', 'The security key was cancelled or timed out.'));
        }
    }

    /**
     * Reload the Account › Security list after a stored key, follow the redirect of a successful or expired forced setup, or show the first validation error.
     */
    private finish(result: { status: number; body: WebAuthnJsonResponse & { id?: unknown } }): void {
        if (result.body.id !== undefined && this.root.hasAttribute('data-reload-on-success')) {
            this.win.location.reload();

            return;
        }

        if (result.body.redirect !== undefined) {
            this.win.location.assign(result.body.redirect);

            return;
        }

        this.report(result.body.errors?.credential?.[0] ?? result.body.errors?.name?.[0] ?? this.message('failed', 'The security key could not be registered.'));
    }

    /**
     * The name typed next to the register button.
     */
    private keyName(): string {
        const input = this.win.document.getElementById(this.root.dataset.nameInput ?? '');

        return input instanceof HTMLInputElement ? input.value.trim() : '';
    }
}
